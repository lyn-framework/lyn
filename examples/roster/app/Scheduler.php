<?php

declare(strict_types=1);

namespace Roster\App;

use DateInterval;
use DateTimeImmutable;
use Lyn\Auth;
use Lyn\Db\Db;
use Lyn\Queue\Job;

/**
 * Core domain engine for ShiftGrid:
 *  - Week calendar math & shift duration calculation (including overnight wrap-around)
 *  - Conflict detection (overlapping shifts, approved time-off, clopening rest-gap < 10h)
 *  - Labor budget & 1.5x overtime cost calculation
 *  - Constraint-aware greedy Auto-Scheduler (runs inside Lyn Queue with live job progress)
 *  - Weekly Payroll CSV exporter (runs inside Lyn Queue with live job progress)
 *  - Idempotent demo database seeder
 */
final class Scheduler
{
    public const MIN_REST_HOURS = 10.0;
    public const OVERTIME_MULTIPLIER = 1.5;

    /** Monday of the week containing $date (or current week if empty/invalid). */
    public static function mondayOf(?string $date = null): string
    {
        try {
            $dt = ($date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date))
                ? new DateTimeImmutable($date)
                : new DateTimeImmutable('today');
        } catch (\Throwable) {
            $dt = new DateTimeImmutable('today');
        }
        $dow = (int) $dt->format('N'); // 1 (Mon) .. 7 (Sun)
        if ($dow > 1) {
            $dt = $dt->sub(new DateInterval('P' . ($dow - 1) . 'D'));
        }
        return $dt->format('Y-m-d');
    }

    public static function shiftWeek(string $monday, int $deltaWeeks): string
    {
        $dt = new DateTimeImmutable(self::mondayOf($monday));
        $days = abs($deltaWeeks) * 7;
        $dt = $deltaWeeks >= 0
            ? $dt->add(new DateInterval("P{$days}D"))
            : $dt->sub(new DateInterval("P{$days}D"));
        return $dt->format('Y-m-d');
    }

    /** @return list<array{date: string, dow: string, dayNum: string, month: string, label: string, isWeekend: bool, isToday: bool}> */
    public static function weekDays(string $monday): array
    {
        $start = new DateTimeImmutable(self::mondayOf($monday));
        $today = (new DateTimeImmutable('today'))->format('Y-m-d');
        $out = [];
        for ($i = 0; $i < 7; $i++) {
            $d = $start->add(new DateInterval("P{$i}D"));
            $iso = $d->format('Y-m-d');
            $n = (int) $d->format('N');
            $out[] = [
                'date' => $iso,
                'dow' => $d->format('D'),
                'dayNum' => $d->format('j'),
                'month' => $d->format('M'),
                'label' => $d->format('D, M j'),
                'isWeekend' => $n >= 6,
                'isToday' => $iso === $today,
            ];
        }
        return $out;
    }

    public static function weekRangeLabel(string $monday): string
    {
        $start = new DateTimeImmutable(self::mondayOf($monday));
        $end = $start->add(new DateInterval('P6D'));
        if ($start->format('M Y') === $end->format('M Y')) {
            return $start->format('M j') . ' – ' . $end->format('j, Y');
        }
        return $start->format('M j') . ' – ' . $end->format('M j, Y');
    }

    /** Returns absolute UTC-like minute interval [startEpochMin, endEpochMin] for overlap & rest checks. */
    public static function shiftInterval(string $workDate, string $startTime, string $endTime): array
    {
        $base = (int) (new DateTimeImmutable($workDate . ' 00:00:00'))->getTimestamp();
        $baseMin = intdiv($base, 60);
        $sMin = self::timeToMins($startTime);
        $eMin = self::timeToMins($endTime);
        if ($eMin <= $sMin) {
            $eMin += 1440; // overnight shift wraps past midnight
        }
        return [$baseMin + $sMin, $baseMin + $eMin];
    }

    public static function timeToMins(string $hhmm): int
    {
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', trim($hhmm), $m)) {
            return 0;
        }
        return min(23, (int) $m[1]) * 60 + min(59, (int) $m[2]);
    }

    /** Paid shift hours (duration minus unpaid break). */
    public static function paidHours(string $startTime, string $endTime, int $breakMins = 0): float
    {
        $s = self::timeToMins($startTime);
        $e = self::timeToMins($endTime);
        if ($e <= $s) {
            $e += 1440;
        }
        $worked = max(0, ($e - $s) - max(0, $breakMins));
        return round($worked / 60.0, 2);
    }

    /**
     * Evaluates hard conflicts (overlap, approved time-off) and soft compliance warnings
     * (clopening rest < 10h, overtime > max_hours_week) for assigning a shift to an employee.
     *
     * @return array{hard: list<string>, warnings: list<string>}
     */
    public static function checkConflicts(
        int $employeeId,
        string $workDate,
        string $startTime,
        string $endTime,
        int $breakMins = 30,
        ?int $ignoreShiftId = null,
    ): array {
        $hard = [];
        $warnings = [];

        $emp = Db::table('employees')->where('id', $employeeId)->first();
        if ($emp === null) {
            return ['hard' => ['Employee not found.'], 'warnings' => []];
        }
        if ((int) $emp['active'] !== 1) {
            $hard[] = "{$emp['name']} is marked inactive.";
        }

        // 1. Approved time-off check
        $off = Db::table('time_off')
            ->where('employee_id', $employeeId)
            ->where('status', 'approved')
            ->where('start_date', '<=', $workDate)
            ->where('end_date', '>=', $workDate)
            ->first();
        if ($off !== null) {
            $typeLabel = strtoupper((string) $off['type']);
            $hard[] = "{$emp['name']} has approved {$typeLabel} ({$off['start_date']} to {$off['end_date']}).";
        }

        // 2. Overlap + rest gap check across adjacent days [workDate - 1, workDate + 1]
        $dt = new DateTimeImmutable($workDate);
        $prevDate = $dt->sub(new DateInterval('P1D'))->format('Y-m-d');
        $nextDate = $dt->add(new DateInterval('P1D'))->format('Y-m-d');
        [$newStart, $newEnd] = self::shiftInterval($workDate, $startTime, $endTime);

        $nearby = Db::table('shifts')
            ->where('employee_id', $employeeId)
            ->where('work_date', '>=', $prevDate)
            ->where('work_date', '<=', $nextDate)
            ->get();

        foreach ($nearby as $s) {
            if ($ignoreShiftId !== null && (int) $s['id'] === $ignoreShiftId) {
                continue;
            }
            [$sStart, $sEnd] = self::shiftInterval((string) $s['work_date'], (string) $s['start_time'], (string) $s['end_time']);
            if ($newStart < $sEnd && $sStart < $newEnd) {
                $hard[] = "Overlaps existing shift on {$s['work_date']} ({$s['start_time']}–{$s['end_time']}).";
                continue;
            }
            $gapMins = $newStart >= $sEnd ? ($newStart - $sEnd) : ($sStart - $newEnd);
            $gapHours = round($gapMins / 60.0, 1);
            if ($gapHours < self::MIN_REST_HOURS) {
                $warnings[] = "Short turnaround ({$gapHours}h rest vs " . self::MIN_REST_HOURS . "h policy) near {$s['work_date']} {$s['start_time']}–{$s['end_time']}.";
            }
        }

        // 3. Weekly overtime check
        $monday = self::mondayOf($workDate);
        $sunday = (new DateTimeImmutable($monday))->add(new DateInterval('P6D'))->format('Y-m-d');
        $weekShifts = Db::table('shifts')
            ->where('employee_id', $employeeId)
            ->where('work_date', '>=', $monday)
            ->where('work_date', '<=', $sunday)
            ->get();
        $weekHours = self::paidHours($startTime, $endTime, $breakMins);
        foreach ($weekShifts as $ws) {
            if ($ignoreShiftId !== null && (int) $ws['id'] === $ignoreShiftId) {
                continue;
            }
            $weekHours += self::paidHours((string) $ws['start_time'], (string) $ws['end_time'], (int) $ws['break_mins']);
        }
        $cap = (int) $emp['max_hours_week'];
        if ($weekHours > $cap) {
            $over = round($weekHours - $cap, 1);
            $warnings[] = "Exceeds {$emp['name']}'s {$cap}h weekly cap by {$over}h (1.5× overtime applies).";
        }

        return ['hard' => $hard, 'warnings' => $warnings];
    }

    /** Logs an audit trail entry. */
    public static function audit(string $actor, string $action, string $summary): void
    {
        Db::table('audit_logs')->insert([
            'actor_name' => $actor,
            'action' => $action,
            'summary' => $summary,
            'created_at' => time(),
        ]);
    }

    /**
     * Durable Queue handler: constraint-aware Auto-Fill for open shifts in a target week.
     * Reports live progress to `_lyn_job_progress` & `Live` channel `job:{id}`.
     */
    public static function runAutoScheduleJob(array $payload, Job $job): void
    {
        $monday = self::mondayOf((string) ($payload['week'] ?? ''));
        $sunday = (new DateTimeImmutable($monday))->add(new DateInterval('P6D'))->format('Y-m-d');
        $actor = (string) ($payload['actor'] ?? 'Auto-Scheduler');

        $job->progress(10, "Scanning open shifts for week of {$monday}...");

        $openShifts = Db::table('shifts')
            ->where('work_date', '>=', $monday)
            ->where('work_date', '<=', $sunday)
            ->whereNull('employee_id')
            ->orderBy('work_date', 'asc')
            ->orderBy('start_time', 'asc')
            ->get();

        $total = count($openShifts);
        if ($total === 0) {
            $job->progress(100, 'All shifts in this week are already staffed!', [
                'week' => $monday,
                'assigned' => 0,
                'unfilled' => 0,
                'details' => [],
            ]);
            return;
        }

        $employees = Db::table('employees')->where('active', 1)->orderBy('id', 'asc')->get();
        $assigned = 0;
        $unfilled = 0;
        $details = [];

        foreach ($openShifts as $idx => $shift) {
            $deptId = (int) $shift['department_id'];
            $hours = self::paidHours((string) $shift['start_time'], (string) $shift['end_time'], (int) $shift['break_mins']);

            // Score eligible candidates: prefer same department, lowest weekly hours, zero warnings
            $best = null;
            $bestScore = PHP_FLOAT_MAX;

            foreach ($employees as $emp) {
                $empId = (int) $emp['id'];
                $check = self::checkConflicts(
                    $empId,
                    (string) $shift['work_date'],
                    (string) $shift['start_time'],
                    (string) $shift['end_time'],
                    (int) $shift['break_mins'],
                );
                if ($check['hard'] !== []) {
                    continue;
                }
                // Compute current weekly hours for fairness balancing
                $empShifts = Db::table('shifts')
                    ->where('employee_id', $empId)
                    ->where('work_date', '>=', $monday)
                    ->where('work_date', '<=', $sunday)
                    ->get();
                $curHours = 0.0;
                foreach ($empShifts as $es) {
                    $curHours += self::paidHours((string) $es['start_time'], (string) $es['end_time'], (int) $es['break_mins']);
                }
                $sameDeptPenalty = ((int) $emp['department_id'] === $deptId) ? 0.0 : 40.0;
                $warningPenalty = count($check['warnings']) * 25.0;
                $overtimePenalty = ($curHours + $hours > (int) $emp['max_hours_week']) ? 50.0 : 0.0;
                $score = $curHours + $sameDeptPenalty + $warningPenalty + $overtimePenalty;
                if ($score < $bestScore) {
                    $bestScore = $score;
                    $best = $emp;
                }
            }

            if ($best !== null) {
                Db::table('shifts')->where('id', (int) $shift['id'])->update([
                    'employee_id' => (int) $best['id'],
                    'status' => 'draft',
                    'notes' => trim(((string) $shift['notes']) . ' [Auto-filled]'),
                ]);
                $assigned++;
                $details[] = "{$shift['work_date']} {$shift['start_time']}–{$shift['end_time']} → {$best['name']}";
            } else {
                $unfilled++;
                $details[] = "{$shift['work_date']} {$shift['start_time']}–{$shift['end_time']} → No conflict-free candidate";
            }

            $pct = (int) min(95, 15 + round((($idx + 1) / $total) * 80));
            $job->progress($pct, "Evaluated " . ($idx + 1) . " / {$total} open shifts ({$assigned} assigned)");
        }

        self::audit($actor, 'auto_schedule', "Auto-filled {$assigned}/{$total} open shifts for week of {$monday}");
        $job->progress(100, "Done: {$assigned} shift(s) assigned, {$unfilled} left open.", [
            'week' => $monday,
            'assigned' => $assigned,
            'unfilled' => $unfilled,
            'details' => $details,
        ]);
    }

    /**
     * Durable Queue handler: generates weekly payroll breakdown CSV (regular + 1.5x overtime)
     * and saves it to `data/exports/payroll-{jobId}.csv` for download.
     */
    public static function runPayrollExportJob(array $payload, Job $job): void
    {
        $monday = self::mondayOf((string) ($payload['week'] ?? ''));
        $sunday = (new DateTimeImmutable($monday))->add(new DateInterval('P6D'))->format('Y-m-d');
        $actor = (string) ($payload['actor'] ?? 'Payroll');

        $job->progress(15, "Loading shifts & rates for week of {$monday}...");

        $depts = [];
        foreach (Db::table('departments')->get() as $d) {
            $depts[(int) $d['id']] = $d;
        }
        $employees = Db::table('employees')->where('active', 1)->orderBy('department_id', 'asc')->orderBy('name', 'asc')->get();
        $shifts = Db::table('shifts')
            ->where('work_date', '>=', $monday)
            ->where('work_date', '<=', $sunday)
            ->get();

        $hoursByEmp = [];
        $countByEmp = [];
        foreach ($shifts as $s) {
            if ($s['employee_id'] === null) {
                continue;
            }
            $eid = (int) $s['employee_id'];
            $hoursByEmp[$eid] = ($hoursByEmp[$eid] ?? 0.0) + self::paidHours((string) $s['start_time'], (string) $s['end_time'], (int) $s['break_mins']);
            $countByEmp[$eid] = ($countByEmp[$eid] ?? 0) + 1;
        }

        $lines = ["Employee,Department,Role,Shifts,Regular Hours,Overtime Hours,Hourly Rate,Regular Pay,Overtime Pay,Total Pay"];
        $grandTotal = 0.0;
        $totalOt = 0.0;
        $empCount = max(1, count($employees));

        foreach ($employees as $i => $emp) {
            $eid = (int) $emp['id'];
            $hrs = round($hoursByEmp[$eid] ?? 0.0, 2);
            $cap = (float) $emp['max_hours_week'];
            $regHrs = min($hrs, $cap);
            $otHrs = max(0.0, round($hrs - $cap, 2));
            $rate = (float) $emp['hourly_rate'];
            $regPay = round($regHrs * $rate, 2);
            $otPay = round($otHrs * $rate * self::OVERTIME_MULTIPLIER, 2);
            $totPay = round($regPay + $otPay, 2);
            $grandTotal += $totPay;
            $totalOt += $otHrs;

            $deptName = (string) ($depts[(int) $emp['department_id']]['name'] ?? 'General');
            $esc = static fn (string $v): string => '"' . str_replace('"', '""', $v) . '"';
            $lines[] = implode(',', [
                $esc((string) $emp['name']),
                $esc($deptName),
                $esc((string) $emp['title']),
                (string) ($countByEmp[$eid] ?? 0),
                number_format($regHrs, 2, '.', ''),
                number_format($otHrs, 2, '.', ''),
                number_format($rate, 2, '.', ''),
                number_format($regPay, 2, '.', ''),
                number_format($otPay, 2, '.', ''),
                number_format($totPay, 2, '.', ''),
            ]);

            $pct = (int) min(90, 20 + round((($i + 1) / $empCount) * 70));
            $job->progress($pct, "Calculated payroll for {$emp['name']} (" . ($i + 1) . "/{$empCount})");
        }

        $exportDir = self::exportDir();
        @mkdir($exportDir, 0777, true);
        $file = $exportDir . '/payroll-' . $job->id . '.csv';
        file_put_contents($file, implode("\n", $lines) . "\n");

        self::audit($actor, 'payroll_export', "Exported weekly payroll CSV for {$monday} ($" . number_format($grandTotal, 2) . ")");
        $job->progress(100, 'Payroll CSV ready for download.', [
            'week' => $monday,
            'rows' => count($employees),
            'overtimeHours' => round($totalOt, 2),
            'totalCost' => round($grandTotal, 2),
            'downloadUrl' => '/api/payroll/' . $job->id . '/download',
        ]);
    }

    public static function exportDir(): string
    {
        $base = getenv('ROSTER_DATA_DIR');
        if (!is_string($base) || $base === '') {
            $base = dirname(__DIR__) . '/data';
        }
        return rtrim($base, '/\\') . '/exports';
    }

    /** Built-in holiday reference for instant local /api/holidays endpoint (works offline too). */
    public static function holidaysFor(int $year, string $country = 'US'): array
    {
        $c = strtoupper(trim($country));
        $byCountry = [
            'US' => [
                ['date' => "{$year}-01-01", 'localName' => "New Year's Day", 'name' => "New Year's Day"],
                ['date' => "{$year}-05-25", 'localName' => 'Memorial Day', 'name' => 'Memorial Day'],
                ['date' => "{$year}-06-19", 'localName' => 'Juneteenth', 'name' => 'Juneteenth'],
                ['date' => "{$year}-07-04", 'localName' => 'Independence Day', 'name' => 'Independence Day'],
                ['date' => "{$year}-09-07", 'localName' => 'Labor Day', 'name' => 'Labor Day'],
                ['date' => "{$year}-11-11", 'localName' => 'Veterans Day', 'name' => 'Veterans Day'],
                ['date' => "{$year}-11-26", 'localName' => 'Thanksgiving Day', 'name' => 'Thanksgiving Day'],
                ['date' => "{$year}-12-25", 'localName' => 'Christmas Day', 'name' => 'Christmas Day'],
            ],
            'PH' => [
                ['date' => "{$year}-01-01", 'localName' => "New Year's Day", 'name' => "New Year's Day"],
                ['date' => "{$year}-04-09", 'localName' => 'Araw ng Kagitingan', 'name' => 'Day of Valor'],
                ['date' => "{$year}-05-01", 'localName' => 'Labor Day', 'name' => 'Labor Day'],
                ['date' => "{$year}-06-12", 'localName' => 'Independence Day', 'name' => 'Independence Day'],
                ['date' => "{$year}-11-30", 'localName' => 'Bonifacio Day', 'name' => 'Bonifacio Day'],
                ['date' => "{$year}-12-25", 'localName' => 'Christmas Day', 'name' => 'Christmas Day'],
                ['date' => "{$year}-12-30", 'localName' => 'Rizal Day', 'name' => 'Rizal Day'],
            ],
            'GB' => [
                ['date' => "{$year}-01-01", 'localName' => "New Year's Day", 'name' => "New Year's Day"],
                ['date' => "{$year}-05-04", 'localName' => 'Early May Bank Holiday', 'name' => 'Early May Bank Holiday'],
                ['date' => "{$year}-08-31", 'localName' => 'Summer Bank Holiday', 'name' => 'Summer Bank Holiday'],
                ['date' => "{$year}-12-25", 'localName' => 'Christmas Day', 'name' => 'Christmas Day'],
                ['date' => "{$year}-12-26", 'localName' => 'Boxing Day', 'name' => 'Boxing Day'],
            ],
        ];
        // Also ensure current week's Wednesday shows a realistic Regional Operations Holiday if no federal holiday falls in current week, so users immediately see the badge
        $list = $byCountry[$c] ?? $byCountry['US'];
        $curWed = (new DateTimeImmutable(self::mondayOf()))->add(new DateInterval('P2D'))->format('Y-m-d');
        $hasCurrentWeek = false;
        $curMon = self::mondayOf();
        $curSun = (new DateTimeImmutable($curMon))->add(new DateInterval('P6D'))->format('Y-m-d');
        foreach ($list as $h) {
            if ($h['date'] >= $curMon && $h['date'] <= $curSun) {
                $hasCurrentWeek = true;
                break;
            }
        }
        if (!$hasCurrentWeek && str_starts_with($curWed, (string) $year)) {
            $list[] = ['date' => $curWed, 'localName' => 'Facility Safety Day (1.5×)', 'name' => 'Facility Safety Day'];
        }
        return $list;
    }

    /** Seeds realistic departments, staff, 2-week shifts, open shifts, swaps, and time-off on first boot. */
    public static function seedIfEmpty(): void
    {
        if (Db::table('departments')->count() > 0) {
            return;
        }

        $demoHash = Auth::hash('demo1234');
        $monday = self::mondayOf();
        $day = static fn (int $offset): string => (new DateTimeImmutable($monday))
            ->add(new DateInterval('P' . $offset . 'D'))
            ->format('Y-m-d');

        $depts = [
            ['code' => 'ER', 'name' => 'Emergency Care', 'color' => '#ef4444', 'min_daily_staff' => 3, 'weekly_budget' => 6200.0],
            ['code' => 'ICU', 'name' => 'Intensive Care', 'color' => '#6366f1', 'min_daily_staff' => 2, 'weekly_budget' => 5400.0],
            ['code' => 'DESK', 'name' => 'Front Desk & Intake', 'color' => '#0ea5e9', 'min_daily_staff' => 2, 'weekly_budget' => 3200.0],
            ['code' => 'PHARM', 'name' => 'Pharmacy', 'color' => '#10b981', 'min_daily_staff' => 2, 'weekly_budget' => 4400.0],
            ['code' => 'OPS', 'name' => 'Logistics & Dispatch', 'color' => '#f59e0b', 'min_daily_staff' => 1, 'weekly_budget' => 2800.0],
        ];
        $deptIds = [];
        foreach ($depts as $d) {
            $deptIds[$d['code']] = (int) Db::table('departments')->insertGetId($d);
        }

        $staff = [
            ['dept' => 'ER', 'name' => 'Elena Vance', 'email' => 'elena@shiftgrid.io', 'role' => 'manager', 'title' => 'Operations Manager', 'rate' => 48.0, 'max' => 40, 'skills' => 'ACLS,Triage,Scheduling'],
            ['dept' => 'ER', 'name' => 'Marcus Reyes', 'email' => 'marcus@shiftgrid.io', 'role' => 'lead', 'title' => 'Charge Nurse', 'rate' => 42.0, 'max' => 40, 'skills' => 'ACLS,Trauma,PALS'],
            ['dept' => 'ER', 'name' => 'Priya Nair', 'email' => 'priya@shiftgrid.io', 'role' => 'staff', 'title' => 'ER RN', 'rate' => 36.0, 'max' => 36, 'skills' => 'ACLS,Triage'],
            ['dept' => 'ER', 'name' => 'Devon Brooks', 'email' => 'devon@shiftgrid.io', 'role' => 'staff', 'title' => 'ER Paramedic', 'rate' => 31.0, 'max' => 40, 'skills' => 'BLS,Trauma'],
            ['dept' => 'ICU', 'name' => 'Hannah Lind', 'email' => 'hannah@shiftgrid.io', 'role' => 'lead', 'title' => 'ICU Lead RN', 'rate' => 44.0, 'max' => 40, 'skills' => 'CCRN,Ventilator,ACLS'],
            ['dept' => 'ICU', 'name' => 'Kenji Sato', 'email' => 'kenji@shiftgrid.io', 'role' => 'staff', 'title' => 'Critical Care RN', 'rate' => 39.0, 'max' => 36, 'skills' => 'CCRN,ACLS'],
            ['dept' => 'ICU', 'name' => 'Sofia Morales', 'email' => 'sofia@shiftgrid.io', 'role' => 'staff', 'title' => 'Respiratory Therapist', 'rate' => 35.0, 'max' => 40, 'skills' => 'Ventilator,BLS'],
            ['dept' => 'DESK', 'name' => 'Liam O’Connor', 'email' => 'liam@shiftgrid.io', 'role' => 'staff', 'title' => 'Intake Coordinator', 'rate' => 24.0, 'max' => 40, 'skills' => 'Bilingual,EHR'],
            ['dept' => 'DESK', 'name' => 'Amara Okafor', 'email' => 'amara@shiftgrid.io', 'role' => 'staff', 'title' => 'Patient Access Lead', 'rate' => 27.0, 'max' => 40, 'skills' => 'EHR,Insurance'],
            ['dept' => 'PHARM', 'name' => 'Claire Chen', 'email' => 'claire@shiftgrid.io', 'role' => 'lead', 'title' => 'Clinical Pharmacist', 'rate' => 56.0, 'max' => 40, 'skills' => 'PharmD,Compounding'],
            ['dept' => 'PHARM', 'name' => 'Mateo Silva', 'email' => 'mateo@shiftgrid.io', 'role' => 'staff', 'title' => 'Pharmacy Tech', 'rate' => 26.0, 'max' => 40, 'skills' => 'CPhT,Inventory'],
            ['dept' => 'OPS', 'name' => 'Noah Keller', 'email' => 'noah@shiftgrid.io', 'role' => 'staff', 'title' => 'Supply Dispatcher', 'rate' => 25.0, 'max' => 40, 'skills' => 'ColdChain,Forklift'],
        ];
        $empIds = [];
        foreach ($staff as $s) {
            $empIds[$s['email']] = (int) Db::table('employees')->insertGetId([
                'department_id' => $deptIds[$s['dept']],
                'name' => $s['name'],
                'email' => $s['email'],
                'password_hash' => $demoHash,
                'role' => $s['role'],
                'title' => $s['title'],
                'hourly_rate' => $s['rate'],
                'max_hours_week' => $s['max'],
                'skills' => $s['skills'],
                'active' => 1,
            ]);
        }

        // Seed current week shifts (mix of published, draft, overtime, and open shifts)
        $seedShifts = [
            // ER
            ['elena@shiftgrid.io', 'ER', 0, '07:00', '15:30', 30, 'morning', 'published', 'Ops review'],
            ['elena@shiftgrid.io', 'ER', 1, '07:00', '15:30', 30, 'morning', 'published', ''],
            ['elena@shiftgrid.io', 'ER', 2, '08:00', '16:30', 30, 'morning', 'published', ''],
            ['elena@shiftgrid.io', 'ER', 3, '07:00', '15:30', 30, 'morning', 'draft', ''],
            ['marcus@shiftgrid.io', 'ER', 0, '07:00', '19:30', 30, 'morning', 'published', '12h Trauma'],
            ['marcus@shiftgrid.io', 'ER', 1, '07:00', '19:30', 30, 'morning', 'published', '12h Trauma'],
            ['marcus@shiftgrid.io', 'ER', 2, '07:00', '19:30', 30, 'morning', 'published', ''],
            ['marcus@shiftgrid.io', 'ER', 4, '07:00', '15:30', 30, 'morning', 'draft', 'Overtime alert'],
            ['priya@shiftgrid.io', 'ER', 0, '15:00', '23:30', 30, 'afternoon', 'published', ''],
            ['priya@shiftgrid.io', 'ER', 1, '15:00', '23:30', 30, 'afternoon', 'published', ''],
            ['priya@shiftgrid.io', 'ER', 3, '15:00', '23:30', 30, 'afternoon', 'published', ''],
            ['priya@shiftgrid.io', 'ER', 5, '07:00', '15:30', 30, 'morning', 'draft', ''],
            ['devon@shiftgrid.io', 'ER', 0, '23:00', '07:30', 30, 'night', 'published', 'Night ER'],
            ['devon@shiftgrid.io', 'ER', 2, '23:00', '07:30', 30, 'night', 'published', 'Night ER'],
            ['devon@shiftgrid.io', 'ER', 4, '23:00', '07:30', 30, 'night', 'draft', 'Night ER'],
            // ICU
            ['hannah@shiftgrid.io', 'ICU', 0, '07:00', '19:30', 30, 'morning', 'published', 'ICU Lead'],
            ['hannah@shiftgrid.io', 'ICU', 2, '07:00', '19:30', 30, 'morning', 'published', ''],
            ['hannah@shiftgrid.io', 'ICU', 4, '07:00', '19:30', 30, 'morning', 'draft', ''],
            ['kenji@shiftgrid.io', 'ICU', 1, '19:00', '07:30', 30, 'night', 'published', 'ICU Night'],
            ['kenji@shiftgrid.io', 'ICU', 3, '19:00', '07:30', 30, 'night', 'published', 'ICU Night'],
            ['kenji@shiftgrid.io', 'ICU', 5, '19:00', '07:30', 30, 'night', 'draft', ''],
            ['sofia@shiftgrid.io', 'ICU', 0, '08:00', '16:30', 30, 'morning', 'published', 'Vent rounds'],
            ['sofia@shiftgrid.io', 'ICU', 2, '08:00', '16:30', 30, 'morning', 'published', ''],
            ['sofia@shiftgrid.io', 'ICU', 3, '08:00', '16:30', 30, 'morning', 'draft', ''],
            // Front Desk
            ['liam@shiftgrid.io', 'DESK', 0, '07:00', '15:30', 30, 'morning', 'published', ''],
            ['liam@shiftgrid.io', 'DESK', 1, '07:00', '15:30', 30, 'morning', 'published', ''],
            ['liam@shiftgrid.io', 'DESK', 2, '07:00', '15:30', 30, 'morning', 'published', ''],
            ['amara@shiftgrid.io', 'DESK', 1, '13:00', '21:30', 30, 'afternoon', 'published', ''],
            ['amara@shiftgrid.io', 'DESK', 3, '07:00', '15:30', 30, 'morning', 'draft', ''],
            ['amara@shiftgrid.io', 'DESK', 4, '07:00', '15:30', 30, 'morning', 'draft', ''],
            // Pharmacy
            ['claire@shiftgrid.io', 'PHARM', 0, '08:00', '16:30', 30, 'morning', 'published', ''],
            ['claire@shiftgrid.io', 'PHARM', 1, '08:00', '16:30', 30, 'morning', 'published', ''],
            ['claire@shiftgrid.io', 'PHARM', 2, '08:00', '16:30', 30, 'morning', 'published', ''],
            ['claire@shiftgrid.io', 'PHARM', 3, '08:00', '16:30', 30, 'morning', 'draft', ''],
            ['mateo@shiftgrid.io', 'PHARM', 0, '10:00', '18:30', 30, 'afternoon', 'published', ''],
            ['mateo@shiftgrid.io', 'PHARM', 2, '10:00', '18:30', 30, 'afternoon', 'published', ''],
            ['mateo@shiftgrid.io', 'PHARM', 4, '10:00', '18:30', 30, 'afternoon', 'draft', ''],
            // Logistics
            ['noah@shiftgrid.io', 'OPS', 0, '06:00', '14:30', 30, 'morning', 'published', 'Cold-chain delivery'],
            ['noah@shiftgrid.io', 'OPS', 1, '06:00', '14:30', 30, 'morning', 'published', ''],
            ['noah@shiftgrid.io', 'OPS', 3, '06:00', '14:30', 30, 'morning', 'draft', ''],
            ['noah@shiftgrid.io', 'OPS', 4, '06:00', '14:30', 30, 'morning', 'draft', ''],
            // Open shifts ready for 1-click claiming OR Auto-Fill Open Shifts Queue Job!
            [null, 'ER', 2, '15:00', '23:30', 30, 'afternoon', 'open', 'Urgent triage coverage'],
            [null, 'ER', 5, '15:00', '23:30', 30, 'afternoon', 'open', 'Weekend ER'],
            [null, 'ICU', 6, '07:00', '19:30', 30, 'morning', 'open', 'Sunday ICU'],
            [null, 'DESK', 5, '08:00', '16:30', 30, 'morning', 'open', 'Saturday intake'],
            [null, 'PHARM', 5, '09:00', '17:30', 30, 'morning', 'open', 'Weekend pharmacy'],
        ];

        $shiftIds = [];
        foreach ($seedShifts as $row) {
            [$email, $deptCode, $dOff, $start, $end, $brk, $type, $status, $notes] = $row;
            $shiftIds[] = (int) Db::table('shifts')->insertGetId([
                'employee_id' => $email !== null ? $empIds[$email] : null,
                'department_id' => $deptIds[$deptCode],
                'work_date' => $day($dOff),
                'start_time' => $start,
                'end_time' => $end,
                'break_mins' => $brk,
                'shift_type' => $type,
                'status' => $status,
                'notes' => $notes,
            ]);
        }

        // Seed approved & pending time-off (includes an approved PTO so conflict engine can demonstrate blocking!)
        Db::table('time_off')->insert([
            'employee_id' => $empIds['liam@shiftgrid.io'],
            'start_date' => $day(4),
            'end_date' => $day(5),
            'type' => 'pto',
            'reason' => 'Family wedding out of town',
            'status' => 'approved',
            'reviewed_by' => 'Elena Vance',
            'created_at' => time() - 86400 * 3,
        ]);
        Db::table('time_off')->insert([
            'employee_id' => $empIds['sofia@shiftgrid.io'],
            'start_date' => $day(5),
            'end_date' => $day(6),
            'type' => 'pto',
            'reason' => 'Personal weekend travel',
            'status' => 'pending',
            'reviewed_by' => null,
            'created_at' => time() - 7200,
        ]);
        Db::table('time_off')->insert([
            'employee_id' => $empIds['mateo@shiftgrid.io'],
            'start_date' => $day(8),
            'end_date' => $day(9),
            'type' => 'sick',
            'reason' => 'Dental surgery follow-up',
            'status' => 'pending',
            'reviewed_by' => null,
            'created_at' => time() - 3600,
        ]);

        // Seed pending shift swap requests
        Db::table('swap_requests')->insert([
            'shift_id' => $shiftIds[10], // Priya Thu 15:00-23:30
            'requester_id' => $empIds['priya@shiftgrid.io'],
            'target_employee_id' => $empIds['devon@shiftgrid.io'],
            'reason' => 'Childcare conflict Thursday evening',
            'status' => 'pending',
            'reviewed_by' => null,
            'created_at' => time() - 5400,
        ]);
        Db::table('swap_requests')->insert([
            'shift_id' => $shiftIds[27], // Amara Tue 13:00-21:30
            'requester_id' => $empIds['amara@shiftgrid.io'],
            'target_employee_id' => $empIds['liam@shiftgrid.io'],
            'reason' => 'Evening certification class',
            'status' => 'pending',
            'reviewed_by' => null,
            'created_at' => time() - 1800,
        ]);

        self::audit('Elena Vance', 'seed', 'Initialized ShiftGrid workspace with 5 departments, 12 staff, and weekly schedule.');
    }
}
