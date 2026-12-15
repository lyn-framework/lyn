<?php

declare(strict_types=1);

namespace Kanban\App;

use DateInterval;
use DateTimeImmutable;
use Lyn\Auth;
use Lyn\Db\Db;
use Lyn\Queue\Job;
use Lyn\Storage\Storage;

/**
 * Core project management & Kanban domain engine:
 *  - Deterministic drag-and-drop column & intra-column position re-sequencing
 *  - WIP limit evaluation & sprint metrics
 *  - Durable Queue jobs: sprint capacity auto-balancer & CSV project export
 *  - Idempotent rich realistic seed data across 3 projects, 6 team members, 3 sprints, and 26 tasks
 */
final class BoardEngine
{
    public static function logActivity(int $projectId, ?int $taskId, string $actor, string $action, string $summary): void
    {
        Db::table('activities')->insert([
            'project_id' => $projectId,
            'task_id' => $taskId,
            'actor_name' => $actor,
            'action' => $action,
            'summary' => $summary,
            'created_at' => time(),
        ]);
    }

    /**
     * Atomically moves `$taskId` into `$targetColumnId`, placed immediately before `$beforeTaskId`
     * (or appended to the bottom of `$targetColumnId` when `$beforeTaskId <= 0`), re-indexing all
     * positions in both source and destination columns cleanly.
     *
     * @return array{moved: bool, wipExceeded: bool, wipLimit: int, columnCount: int, columnName: string}
     */
    public static function moveTask(int $taskId, int $targetColumnId, int $beforeTaskId, string $actorName): array
    {
        $task = Db::table('tasks')->where('id', $taskId)->first();
        if ($task === null) {
            throw new \RuntimeException('Task not found.');
        }
        $targetCol = Db::table('columns')->where('id', $targetColumnId)->first();
        if ($targetCol === null || (int) $targetCol['project_id'] !== (int) $task['project_id']) {
            throw new \RuntimeException('Invalid target column for this project.');
        }

        $sourceColId = (int) $task['column_id'];
        $projectId = (int) $task['project_id'];

        $colCount = Db::transaction(static function () use ($taskId, $sourceColId, $targetColumnId, $beforeTaskId): int {
            $now = time();

            // 1. Collect ordered IDs currently in target column (excluding the dragged task itself)
            $destRows = Db::table('tasks')
                ->where('column_id', $targetColumnId)
                ->orderBy('position', 'asc')
                ->orderBy('id', 'asc')
                ->get();

            $destIds = [];
            foreach ($destRows as $r) {
                $rid = (int) $r['id'];
                if ($rid !== $taskId) {
                    $destIds[] = $rid;
                }
            }

            // 2. Insert dragged task right before $beforeTaskId (or at the bottom)
            $insertAt = count($destIds);
            if ($beforeTaskId > 0 && $beforeTaskId !== $taskId) {
                $idx = array_search($beforeTaskId, $destIds, true);
                if (is_int($idx)) {
                    $insertAt = $idx;
                }
            }
            array_splice($destIds, $insertAt, 0, [$taskId]);

            // 3. Persist destination column order + column_id
            foreach ($destIds as $pos => $id) {
                $update = ['position' => ($pos + 1) * 10];
                if ($id === $taskId) {
                    $update['column_id'] = $targetColumnId;
                    $update['updated_at'] = $now;
                }
                Db::table('tasks')->where('id', $id)->update($update);
            }

            // 4. Re-pack source column if moved across columns
            if ($sourceColId !== $targetColumnId) {
                $srcRows = Db::table('tasks')
                    ->where('column_id', $sourceColId)
                    ->orderBy('position', 'asc')
                    ->orderBy('id', 'asc')
                    ->get();
                foreach ($srcRows as $pos => $r) {
                    Db::table('tasks')->where('id', (int) $r['id'])->update(['position' => ($pos + 1) * 10]);
                }
            }

            return count($destIds);
        });

        $verb = $sourceColId === $targetColumnId ? 'reordered' : 'moved';
        $colName = (string) $targetCol['name'];
        self::logActivity(
            $projectId,
            $taskId,
            $actorName,
            $verb . '_task',
            ucfirst($verb) . " {$task['code']} ({$task['title']}) in {$colName}",
        );

        $wipLimit = (int) $targetCol['wip_limit'];
        return [
            'moved' => true,
            'wipExceeded' => $wipLimit > 0 && $colCount > $wipLimit,
            'wipLimit' => $wipLimit,
            'columnCount' => $colCount,
            'columnName' => $colName,
        ];
    }

    /**
     * Durable Queue handler: balances unassigned tasks in the active sprint across team members
     * respecting each member's story-point capacity and least-loaded priority.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function runAutoBalanceJob(array $payload, Job $job): array
    {
        $projectId = (int) ($payload['project_id'] ?? 1);
        $actor = (string) ($payload['actor'] ?? 'Auto-Balancer');

        $job->progress(10, 'Loading sprint workload & member capacities...');
        $users = Db::table('users')->orderBy('id', 'asc')->get();
        $activeSprint = Db::table('sprints')
            ->where('project_id', $projectId)
            ->where('status', 'active')
            ->first();

        $doneColIds = array_map(
            static fn (array $c): int => (int) $c['id'],
            Db::table('columns')->where('project_id', $projectId)->where('is_done', 1)->get(),
        );

        $tasks = Db::table('tasks')->where('project_id', $projectId)->orderBy('id', 'asc')->get();

        // Compute current open story points per user
        $load = [];
        $cap = [];
        $names = [];
        foreach ($users as $u) {
            $uid = (int) $u['id'];
            $load[$uid] = 0;
            $cap[$uid] = max(1, (int) $u['capacity_pts']);
            $names[$uid] = (string) $u['name'];
        }

        $unassigned = [];
        foreach ($tasks as $t) {
            if (in_array((int) $t['column_id'], $doneColIds, true)) {
                continue;
            }
            $aid = $t['assignee_id'] !== null ? (int) $t['assignee_id'] : 0;
            if ($aid > 0 && isset($load[$aid])) {
                $load[$aid] += (int) $t['story_points'];
            } else {
                $unassigned[] = $t;
            }
        }

        // Prioritize urgent -> high -> medium -> low
        $rank = ['urgent' => 0, 'high' => 1, 'medium' => 2, 'low' => 3];
        usort($unassigned, static fn (array $a, array $b): int => ($rank[$a['priority']] ?? 2) <=> ($rank[$b['priority']] ?? 2));

        $total = count($unassigned);
        if ($total === 0) {
            $meta = ['assigned' => 0, 'projectId' => $projectId, 'summary' => 'No unassigned tasks remaining.'];
            $job->progress(100, 'All open tasks already have assignees.', $meta);
            return $meta;
        }

        $assignedCount = 0;
        $assignments = [];
        foreach ($unassigned as $i => $t) {
            $pct = 15 + (int) round((($i + 1) / $total) * 80);
            $job->progress($pct, "Balancing {$t['code']} ({$t['story_points']} pts)...");

            // Pick least-utilized member (ratio load/capacity)
            $bestUid = null;
            $bestRatio = PHP_FLOAT_MAX;
            foreach ($load as $uid => $pts) {
                $ratio = ($pts + (int) $t['story_points']) / $cap[$uid];
                if ($ratio < $bestRatio) {
                    $bestRatio = $ratio;
                    $bestUid = $uid;
                }
            }
            if ($bestUid !== null) {
                $upd = ['assignee_id' => $bestUid, 'updated_at' => time()];
                if ($t['sprint_id'] === null && $activeSprint !== null) {
                    $upd['sprint_id'] = (int) $activeSprint['id'];
                }
                Db::table('tasks')->where('id', (int) $t['id'])->update($upd);
                $load[$bestUid] += (int) $t['story_points'];
                $assignedCount++;
                $assignments[] = "{$t['code']} → {$names[$bestUid]}";
            }
        }

        self::logActivity(
            $projectId,
            null,
            $actor,
            'auto_balance',
            "Auto-balanced {$assignedCount} task(s): " . implode(', ', array_slice($assignments, 0, 4)),
        );
        $meta = [
            'assigned' => $assignedCount,
            'projectId' => $projectId,
            'assignments' => $assignments,
            'summary' => "Balanced {$assignedCount} unassigned task(s) across team capacity.",
        ];
        $job->progress(100, "Assigned {$assignedCount} task(s) across team.", $meta);
        return $meta;
    }

    /**
     * Durable Queue handler: exports a full project CSV report into `Storage::disk('local')`.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function runExportCsvJob(array $payload, Job $job): array
    {
        $projectId = (int) ($payload['project_id'] ?? 1);
        $actor = (string) ($payload['actor'] ?? 'System');
        $proj = Db::table('projects')->where('id', $projectId)->first();
        $code = (string) ($proj['code'] ?? 'PROJ');

        $job->progress(20, "Querying {$code} tasks & statuses...");
        $cols = [];
        foreach (Db::table('columns')->where('project_id', $projectId)->get() as $c) {
            $cols[(int) $c['id']] = (string) $c['name'];
        }
        $users = [];
        foreach (Db::table('users')->get() as $u) {
            $users[(int) $u['id']] = (string) $u['name'];
        }
        $sprints = [];
        foreach (Db::table('sprints')->where('project_id', $projectId)->get() as $s) {
            $sprints[(int) $s['id']] = (string) $s['name'];
        }

        $tasks = Db::table('tasks')
            ->where('project_id', $projectId)
            ->orderBy('column_id', 'asc')
            ->orderBy('position', 'asc')
            ->get();

        $job->progress(65, 'Building CSV rows...');
        $fp = fopen('php://temp', 'r+');
        fputcsv($fp, ['Code', 'Title', 'Column', 'Sprint', 'Type', 'Priority', 'Points', 'Assignee', 'Due Date', 'Labels'], ',', '"', '');
        foreach ($tasks as $t) {
            fputcsv($fp, [
                $t['code'],
                $t['title'],
                $cols[(int) $t['column_id']] ?? 'Unknown',
                $t['sprint_id'] !== null ? ($sprints[(int) $t['sprint_id']] ?? 'Backlog') : 'Backlog',
                $t['type'],
                $t['priority'],
                $t['story_points'],
                $t['assignee_id'] !== null ? ($users[(int) $t['assignee_id']] ?? 'Unassigned') : 'Unassigned',
                $t['due_date'] ?? '',
                $t['labels'] ?? '',
            ], ',', '"', '');
        }
        rewind($fp);
        $csv = (string) stream_get_contents($fp);
        fclose($fp);

        $relPath = 'exports/project_' . strtolower($code) . '_job_' . $job->id . '.csv';
        Storage::disk('local')->put($relPath, $csv, ['Content-Type' => 'text/csv']);

        self::logActivity($projectId, null, $actor, 'export_csv', "Exported {$code} CSV report (" . count($tasks) . ' tasks)');
        $meta = [
            'projectCode' => $code,
            'rows' => count($tasks),
            'storagePath' => $relPath,
            'downloadUrl' => '/api/exports/' . $job->id . '/download',
            'summary' => "Exported {$code} CSV (" . count($tasks) . ' tasks).',
        ];
        $job->progress(100, 'Export ready for download.', $meta);
        return $meta;
    }

    /** Idempotent rich seed data on fresh SQLite DB. */
    public static function seedIfEmpty(): void
    {
        if (Db::table('users')->count() > 0) {
            return;
        }
        $now = time();
        $today = new DateTimeImmutable('today');
        $d = static fn (int $days): string => $days >= 0
            ? $today->add(new DateInterval("P{$days}D"))->format('Y-m-d')
            : $today->sub(new DateInterval('P' . abs($days) . 'D'))->format('Y-m-d');

        $pw = Auth::hash('demo1234');
        $userSpecs = [
            ['name' => 'Maya Lin', 'email' => 'maya@sprintflow.io', 'role' => 'admin', 'title' => 'VP of Engineering', 'avatar_color' => '#6366f1', 'capacity_pts' => 18],
            ['name' => 'Jordan Cruz', 'email' => 'jordan@sprintflow.io', 'role' => 'lead', 'title' => 'Staff Backend Eng', 'avatar_color' => '#0ea5e9', 'capacity_pts' => 24],
            ['name' => 'Aisha Patel', 'email' => 'aisha@sprintflow.io', 'role' => 'lead', 'title' => 'Design Systems Lead', 'avatar_color' => '#ec4899', 'capacity_pts' => 20],
            ['name' => 'Lucas Meyer', 'email' => 'lucas@sprintflow.io', 'role' => 'member', 'title' => 'Full-Stack Engineer', 'avatar_color' => '#10b981', 'capacity_pts' => 22],
            ['name' => 'Nadia Kim', 'email' => 'nadia@sprintflow.io', 'role' => 'member', 'title' => 'Platform & SRE', 'avatar_color' => '#f59e0b', 'capacity_pts' => 20],
            ['name' => 'Rafael Silva', 'email' => 'rafael@sprintflow.io', 'role' => 'member', 'title' => 'QA & Automation', 'avatar_color' => '#8b5cf6', 'capacity_pts' => 16],
        ];
        $uId = [];
        foreach ($userSpecs as $u) {
            $uId[$u['email']] = (int) Db::table('users')->insertGetId($u + ['password_hash' => $pw]);
        }

        // Projects
        $pSfl = (int) Db::table('projects')->insertGetId([
            'code' => 'SFL',
            'name' => 'SprintFlow Core',
            'description' => 'Core web platform, Kanban board, realtime sync, and billing workflows.',
            'color' => '#6366f1',
            'lead_id' => $uId['maya@sprintflow.io'],
            'next_seq' => 117,
            'created_at' => $now - 86400 * 30,
        ]);
        $pApi = (int) Db::table('projects')->insertGetId([
            'code' => 'API',
            'name' => 'Realtime API & Edge',
            'description' => 'High-throughput Redis/Mercure pub-sub gateway, OAuth PKCE, and webhook workers.',
            'color' => '#0ea5e9',
            'lead_id' => $uId['jordan@sprintflow.io'],
            'next_seq' => 209,
            'created_at' => $now - 86400 * 20,
        ]);
        $pMob = (int) Db::table('projects')->insertGetId([
            'code' => 'MOB',
            'name' => 'Mobile Companion',
            'description' => 'Offline-first PWA, push notifications, and quick sprint triage.',
            'color' => '#10b981',
            'lead_id' => $uId['aisha@sprintflow.io'],
            'next_seq' => 305,
            'created_at' => $now - 86400 * 10,
        ]);

        $mkCols = static function (int $pid): array {
            $defs = [
                ['slug' => 'backlog', 'name' => 'Backlog', 'color' => '#64748b', 'wip_limit' => 0, 'position' => 10, 'is_done' => 0],
                ['slug' => 'todo', 'name' => 'Ready', 'color' => '#3b82f6', 'wip_limit' => 5, 'position' => 20, 'is_done' => 0],
                ['slug' => 'in_progress', 'name' => 'In Progress', 'color' => '#f59e0b', 'wip_limit' => 3, 'position' => 30, 'is_done' => 0],
                ['slug' => 'review', 'name' => 'In Review', 'color' => '#8b5cf6', 'wip_limit' => 3, 'position' => 40, 'is_done' => 0],
                ['slug' => 'done', 'name' => 'Done', 'color' => '#10b981', 'wip_limit' => 0, 'position' => 50, 'is_done' => 1],
            ];
            $map = [];
            foreach ($defs as $c) {
                $map[$c['slug']] = (int) Db::table('columns')->insertGetId($c + ['project_id' => $pid]);
            }
            return $map;
        };

        $cSfl = $mkCols($pSfl);
        $cApi = $mkCols($pApi);
        $cMob = $mkCols($pMob);

        // Sprints for SFL & API & MOB
        $sSflPrev = (int) Db::table('sprints')->insertGetId([
            'project_id' => $pSfl, 'name' => 'Sprint 13 · Foundations', 'goal' => 'Ship auth, migrations, and dark theme',
            'start_date' => $d(-21), 'end_date' => $d(-8), 'status' => 'completed',
        ]);
        $sSflAct = (int) Db::table('sprints')->insertGetId([
            'project_id' => $pSfl, 'name' => 'Sprint 14 · Drag-and-Drop v1', 'goal' => 'Zero-JS Kanban DnD, live WIP limits & attachment uploads',
            'start_date' => $d(-7), 'end_date' => $d(6), 'status' => 'active',
        ]);
        $sSflNext = (int) Db::table('sprints')->insertGetId([
            'project_id' => $pSfl, 'name' => 'Sprint 15 · Enterprise Scale', 'goal' => 'S3 presigned uploads, OAuth SSO & custom workflows',
            'start_date' => $d(7), 'end_date' => $d(20), 'status' => 'planned',
        ]);
        $sApiAct = (int) Db::table('sprints')->insertGetId([
            'project_id' => $pApi, 'name' => 'Edge Sprint 4 · Mercure Push', 'goal' => 'Sub-50ms realtime fan-out on Redis + Mercure',
            'start_date' => $d(-5), 'end_date' => $d(8), 'status' => 'active',
        ]);
        $sMobAct = (int) Db::table('sprints')->insertGetId([
            'project_id' => $pMob, 'name' => 'Mobile Sprint 2 · Triage UI', 'goal' => 'Quick swipe actions & push digest',
            'start_date' => $d(-4), 'end_date' => $d(9), 'status' => 'active',
        ]);

        $seedTasks = [
            // SFL Active Sprint & Backlog (16 tasks)
            [$pSfl, $cSfl['backlog'], null, 'SFL-101', 'Custom column color & WIP alert thresholds', 'Allow project leads to customize column colors and configure soft vs hard WIP warnings.', 'medium', 'feature', 5, null, 'maya@sprintflow.io', $d(10), 'ux,kanban', 10, [['text' => 'Design color palette picker', 'done' => true], ['text' => 'Persist WIP threshold rule', 'done' => false]]],
            [$pSfl, $cSfl['backlog'], $sSflNext, 'SFL-102', 'SAML / OIDC workspace SSO provisioning', 'Support Okta and Microsoft Entra ID group mapping via Lyn OAuth PKCE.', 'high', 'feature', 8, null, 'maya@sprintflow.io', $d(14), 'auth,enterprise', 20, [['text' => 'Configure PKCE S256 verifier', 'done' => true], ['text' => 'Map group claims to roles', 'done' => false]]],
            [$pSfl, $cSfl['backlog'], null, 'SFL-103', 'Keyboard shortcuts cheat sheet modal', 'Press ? to show quick navigation & card triage shortcuts.', 'low', 'chore', 2, null, 'aisha@sprintflow.io', $d(12), 'ux,a11y', 30, []],
            [$pSfl, $cSfl['todo'], $sSflAct, 'SFL-104', 'Live attachment progress bar in task drawer', 'Wire call() 6th slot $progress to stream XHR upload percentages during multipart uploads.', 'high', 'feature', 5, 'lucas@sprintflow.io', 'maya@sprintflow.io', $d(2), 'uploads,frontend', 10, [['text' => 'Add UploadedFile validation', 'done' => true], ['text' => 'Render live <progress> bar', 'done' => true], ['text' => 'Add download route', 'done' => false]]],
            [$pSfl, $cSfl['todo'], $sSflAct, 'SFL-105', 'Fix duplicate history step on double-click filter', 'Ensure clicking an already active priority chip replaces instead of pushing duplicate URL.', 'urgent', 'bug', 3, 'aisha@sprintflow.io', 'rafael@sprintflow.io', $d(1), 'routing,bugfix', 20, [['text' => 'Reproduce in Chrome', 'done' => true], ['text' => 'Add regression test', 'done' => false]]],
            [$pSfl, $cSfl['todo'], $sSflAct, 'SFL-106', 'Scheduled overdue task digest via Mailer::queue()', 'Send daily 08:30 summary email to team leads listing tasks due within 24h.', 'medium', 'chore', 3, null, 'maya@sprintflow.io', $d(4), 'mail,cron', 30, []],
            [$pSfl, $cSfl['todo'], $sSflAct, 'SFL-107', 'Audit trail filter by actor and action type', 'Let admins filter Insights activity stream by task moves, uploads, and sprint completions.', 'low', 'feature', 3, 'rafael@sprintflow.io', 'jordan@sprintflow.io', $d(5), 'analytics', 40, []],
            [$pSfl, $cSfl['in_progress'], $sSflAct, 'SFL-108', 'Cross-column & vertical drag-and-drop reordering', 'HTML5 draggable cards with drop insertion indicators and atomic SQLite position re-indexing.', 'urgent', 'feature', 8, 'lucas@sprintflow.io', 'maya@sprintflow.io', $d(1), 'kanban,core', 10, [['text' => 'Column drop targets', 'done' => true], ['text' => 'Card-over-card insertion line', 'done' => true], ['text' => 'Atomic DB transaction re-index', 'done' => true], ['text' => 'Browser E2E drag test', 'done' => false]]],
            [$pSfl, $cSfl['in_progress'], $sSflAct, 'SFL-109', 'Prevent SQLite busy lock under concurrent drags', 'Use BEGIN IMMEDIATE transaction + WAL mode when multiple users reorder cards simultaneously.', 'high', 'bug', 5, 'jordan@sprintflow.io', 'nadia@sprintflow.io', $d(-1), 'database,perf', 20, [['text' => 'Benchmark 32 concurrent workers', 'done' => true], ['text' => 'Verify 0 lock errors', 'done' => false]]],
            [$pSfl, $cSfl['in_progress'], $sSflAct, 'SFL-110', 'Dark mode token contrast audit (WCAG AA)', 'Verify badges, drop highlights, and priority indicators exceed 4.5:1 contrast in dark theme.', 'medium', 'chore', 3, 'aisha@sprintflow.io', 'aisha@sprintflow.io', $d(3), 'design,a11y', 30, [['text' => 'Check card surfaces', 'done' => true], ['text' => 'Tune amber WIP badge', 'done' => false]]],
            [$pSfl, $cSfl['review'], $sSflAct, 'SFL-111', 'Sprint capacity auto-balancer background job', 'Queue handler that assigns unassigned tasks to the least-utilized engineer with live progress.', 'high', 'feature', 5, 'jordan@sprintflow.io', 'maya@sprintflow.io', $d(2), 'queue,planning', 10, [['text' => 'Write balancing algorithm', 'done' => true], ['text' => 'Stream job_progress() to UI', 'done' => true]]],
            [$pSfl, $cSfl['review'], $sSflAct, 'SFL-112', 'CSV export job with signed download link', 'Generate RFC 4180 CSV in background queue and store on LocalDisk / S3Disk.', 'medium', 'feature', 3, 'nadia@sprintflow.io', 'maya@sprintflow.io', $d(3), 'export,storage', 20, [['text' => 'CSV builder', 'done' => true], ['text' => 'Download endpoint', 'done' => true]]],
            [$pSfl, $cSfl['done'], $sSflAct, 'SFL-113', 'Zero-JS reactive Page::title() & dark Page::head()', 'Update tab title with active filter and swap dark CSS tokens cleanly.', 'medium', 'feature', 3, 'aisha@sprintflow.io', 'maya@sprintflow.io', $d(-2), 'core,ui', 10, [['text' => 'Title binding', 'done' => true], ['text' => 'Theme-color meta tag', 'done' => true]]],
            [$pSfl, $cSfl['done'], $sSflAct, 'SFL-114', 'Eliminate async/await from .lyn event handlers', 'Auto-await server calls and wrap external APIs in destructured call().', 'high', 'spike', 5, 'jordan@sprintflow.io', 'maya@sprintflow.io', $d(-3), 'compiler', 20, [['text' => 'Reject async/await with helpful error', 'done' => true], ['text' => '100% call.js coverage', 'done' => true]]],
            [$pSfl, $cSfl['done'], $sSflPrev, 'SFL-115', 'Subtask checklist & threaded comments', 'Add inline checklists and live-synced task discussion inside the drawer.', 'medium', 'feature', 5, 'lucas@sprintflow.io', 'aisha@sprintflow.io', $d(-9), 'collaboration', 30, [['text' => 'Checklist JSON schema', 'done' => true], ['text' => 'Live comments feed', 'done' => true]]],
            [$pSfl, $cSfl['done'], $sSflPrev, 'SFL-116', 'End-to-end AppTester + BrowserSession suite', 'Automated SSR, upload, RPC, and hydrated DOM regression checks.', 'high', 'chore', 5, 'rafael@sprintflow.io', 'maya@sprintflow.io', $d(-8), 'testing,ci', 40, [['text' => 'HTTP & RPC assertions', 'done' => true], ['text' => 'Headless DOM clicks', 'done' => true]]],

            // API Project (6 tasks)
            [$pApi, $cApi['backlog'], null, 'API-201', 'Rate-limit burst headers (X-RateLimit-Remaining)', 'Expose remaining quota and reset epoch on all public REST endpoints.', 'medium', 'feature', 3, null, 'jordan@sprintflow.io', $d(8), 'api,security', 10, []],
            [$pApi, $cApi['todo'], $sApiAct, 'API-202', 'Redis Pub/Sub transport soak test at 10k msg/s', 'Verify zero dropped cursor events under sustained Redis ZADD + PUBLISH load.', 'high', 'spike', 5, 'nadia@sprintflow.io', 'jordan@sprintflow.io', $d(3), 'redis,realtime', 10, [['text' => 'Write load generator', 'done' => true], ['text' => 'Capture p99 latency', 'done' => false]]],
            [$pApi, $cApi['in_progress'], $sApiAct, 'API-203', 'Mercure private topic JWT key rotation', 'Support dual verification keys during zero-downtime JWT secret rotation.', 'urgent', 'feature', 5, 'jordan@sprintflow.io', 'maya@sprintflow.io', $d(1), 'mercure,security', 10, [['text' => 'Sign subscriber JWT', 'done' => true], ['text' => 'Rotate key safely', 'done' => false]]],
            [$pApi, $cApi['review'], $sApiAct, 'API-204', 'AWS SigV4 presigned PUT upload verification', 'Validate Content-Length & expiry on direct-to-R2 presigned URLs.', 'high', 'feature', 5, 'nadia@sprintflow.io', 'jordan@sprintflow.io', $d(2), 's3,storage', 10, []],
            [$pApi, $cApi['done'], $sApiAct, 'API-205', 'Native SSE stream mode on /_lyn/live?stream=1', 'Return text/event-stream with Last-Event-ID cursor resumption.', 'medium', 'feature', 3, 'jordan@sprintflow.io', 'maya@sprintflow.io', $d(-1), 'sse,realtime', 10, []],
            [$pApi, $cApi['done'], $sApiAct, 'API-206', 'OAuth 2.0 PKCE S256 for GitHub & Google', 'Stateless signed state cookie + private GitHub email fallback.', 'high', 'feature', 5, 'lucas@sprintflow.io', 'maya@sprintflow.io', $d(-2), 'oauth,auth', 20, []],

            // MOB Project (4 tasks)
            [$pMob, $cMob['todo'], $sMobAct, 'MOB-301', 'Touch-friendly quick move buttons on mobile cards', 'Allow single-tap column transitions alongside desktop drag-and-drop.', 'high', 'feature', 3, 'aisha@sprintflow.io', 'maya@sprintflow.io', $d(4), 'mobile,ux', 10, []],
            [$pMob, $cMob['in_progress'], $sMobAct, 'MOB-302', 'Compact sprint burn widget for small viewports', 'Collapse KPI strip cleanly into a 2×2 grid below 720px.', 'medium', 'feature', 3, 'aisha@sprintflow.io', 'aisha@sprintflow.io', $d(2), 'responsive', 10, []],
            [$pMob, $cMob['review'], $sMobAct, 'MOB-303', 'PWA manifest & theme-color sync', 'Match dynamic light/dark theme-color meta tag on iOS & Android.', 'low', 'chore', 2, 'lucas@sprintflow.io', 'aisha@sprintflow.io', $d(5), 'pwa', 10, []],
            [$pMob, $cMob['done'], $sMobAct, 'MOB-304', 'Offline empty-state banner', 'Surface clear retry button when call() hits network error.', 'medium', 'bug', 2, 'rafael@sprintflow.io', 'aisha@sprintflow.io', $d(-1), 'offline', 10, []],
        ];

        $taskIdByCode = [];
        foreach ($seedTasks as $row) {
            [$pid, $cid, $sid, $code, $title, $desc, $prio, $type, $pts, $assignEmail, $repEmail, $due, $labels, $pos, $check] = $row;
            $tid = (int) Db::table('tasks')->insertGetId([
                'project_id' => $pid,
                'column_id' => $cid,
                'sprint_id' => $sid,
                'code' => $code,
                'title' => $title,
                'description' => $desc,
                'priority' => $prio,
                'type' => $type,
                'story_points' => $pts,
                'assignee_id' => $assignEmail !== null ? $uId[$assignEmail] : null,
                'reporter_id' => $uId[$repEmail],
                'due_date' => $due,
                'labels' => $labels,
                'position' => $pos,
                'checklist_json' => json_encode($check, JSON_UNESCAPED_UNICODE),
                'created_at' => $now - 86400 * 4,
                'updated_at' => $now - 3600,
            ]);
            $taskIdByCode[$code] = $tid;
        }

        // Seed realistic task comments
        $comments = [
            ['SFL-108', 'lucas@sprintflow.io', 'Drag-and-drop works smoothly with zero JavaScript files — Lyn compiles onDragStart/onDragOver/onDrop straight from .lyn!'],
            ['SFL-108', 'maya@sprintflow.io', 'Awesome! Make sure dropping between two cards re-indexes positions inside a single SQLite transaction.'],
            ['SFL-109', 'jordan@sprintflow.io', 'Verified WAL + BEGIN IMMEDIATE under wrk 32-connection bursts — zero lock timeouts.'],
            ['SFL-104', 'aisha@sprintflow.io', 'Using the 6th destructured slot `$progress` from `call()` gives us a live 0–100% progress bar automatically.'],
        ];
        foreach ($comments as $i => [$code, $email, $body]) {
            Db::table('task_comments')->insert([
                'task_id' => $taskIdByCode[$code],
                'user_id' => $uId[$email],
                'body' => $body,
                'created_at' => $now - (3600 * (6 - $i)),
            ]);
        }

        // Seed initial activity feed
        $acts = [
            [$pSfl, $taskIdByCode['SFL-108'], 'Lucas Meyer', 'moved_task', 'Moved SFL-108 (Cross-column & vertical drag-and-drop reordering) in In Progress'],
            [$pSfl, $taskIdByCode['SFL-111'], 'Jordan Cruz', 'moved_task', 'Moved SFL-111 (Sprint capacity auto-balancer background job) in In Review'],
            [$pSfl, $taskIdByCode['SFL-114'], 'Jordan Cruz', 'moved_task', 'Completed SFL-114 (Eliminate async/await from .lyn event handlers)'],
            [$pApi, $taskIdByCode['API-203'], 'Jordan Cruz', 'created_task', 'Created API-203 (Mercure private topic JWT key rotation)'],
        ];
        foreach ($acts as $i => [$pid, $tid, $actor, $action, $summary]) {
            Db::table('activities')->insert([
                'project_id' => $pid,
                'task_id' => $tid,
                'actor_name' => $actor,
                'action' => $action,
                'summary' => $summary,
                'created_at' => $now - (1800 * (5 - $i)),
            ]);
        }
    }
}
