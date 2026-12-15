<?php

declare(strict_types=1);

namespace Lyn\Schedule;

use DateTimeInterface;
use Lyn\Queue\Queue;
use Throwable;

/**
 * Zero-dependency task scheduler registry & runner (`lyn schedule:run`, `lyn schedule:work`, `lyn schedule:list`).
 *
 * Register tasks in `bootstrap.php`:
 *
 *     Schedule::call(fn () => Live::prune(3600), 'prune-live')->hourly()->withoutOverlapping();
 *     Schedule::job('export_payroll_csv', ['week' => 'current'], 'default', 'weekly-payroll')
 *         ->weeklyOn(1, '06:00');
 */
final class Schedule
{
    /** @var list<Task> */
    private static array $tasks = [];

    private static ?string $lockDir = null;

    public static function call(callable $callback, ?string $name = null): Task
    {
        $task = new Task($callback, $name ?? ('task-' . (count(self::$tasks) + 1)));
        self::$tasks[] = $task;
        return $task;
    }

    /**
     * Schedules a durable `Lyn\Queue\Queue` job dispatch.
     *
     * @param array<string, mixed> $payload
     */
    public static function job(string $handler, array $payload = [], string $queue = 'default', ?string $name = null): Task
    {
        $task = new Task(
            static fn (): int => Queue::dispatch($handler, $payload, $queue),
            $name ?? "job:{$handler}",
        );
        $task->description("Dispatch queue job '{$handler}' on '{$queue}'");
        self::$tasks[] = $task;
        return $task;
    }

    public static function setLockDir(?string $dir): void
    {
        self::$lockDir = $dir;
    }

    /** @return list<Task> */
    public static function all(): array
    {
        return self::$tasks;
    }

    /** @return list<Task> */
    public static function due(?DateTimeInterface $at = null): array
    {
        return array_values(array_filter(self::$tasks, static fn (Task $t): bool => $t->isDue($at)));
    }

    /**
     * Executes every task due at `$at`, honoring `withoutOverlapping()` atomic locks.
     *
     * @return list<array{name: string, expression: string, status: 'ran'|'skipped_lock'|'failed', durationMs: float, error: ?string}>
     */
    public static function runDue(?DateTimeInterface $at = null, ?string $lockDir = null): array
    {
        $results = [];
        $dir = $lockDir ?? self::$lockDir ?? (sys_get_temp_dir() . '/lyn-schedule-locks');

        foreach (self::due($at) as $task) {
            $lockFile = null;
            if ($task->preventOverlap) {
                $lockFile = self::acquireLock($dir, $task->name, $task->overlapTtl);
                if ($lockFile === null) {
                    $results[] = [
                        'name' => $task->name,
                        'expression' => $task->expression,
                        'status' => 'skipped_lock',
                        'durationMs' => 0.0,
                        'error' => null,
                    ];
                    continue;
                }
            }

            $start = hrtime(true);
            try {
                $task->execute();
                $results[] = [
                    'name' => $task->name,
                    'expression' => $task->expression,
                    'status' => 'ran',
                    'durationMs' => round((hrtime(true) - $start) / 1_000_000, 2),
                    'error' => null,
                ];
            } catch (Throwable $e) {
                $results[] = [
                    'name' => $task->name,
                    'expression' => $task->expression,
                    'status' => 'failed',
                    'durationMs' => round((hrtime(true) - $start) / 1_000_000, 2),
                    'error' => $e->getMessage(),
                ];
            } finally {
                if ($lockFile !== null) {
                    @unlink($lockFile);
                }
            }
        }

        return $results;
    }

    public static function reset(): void
    {
        self::$tasks = [];
        self::$lockDir = null;
    }

    private static function acquireLock(string $dir, string $name, int $ttl): ?string
    {
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $file = rtrim($dir, '/\\') . '/' . sha1($name) . '.lock';
        // Clear stale lock whose TTL has expired
        if (is_file($file)) {
            $expires = (int) trim((string) @file_get_contents($file));
            if ($expires > 0 && $expires < time()) {
                @unlink($file);
            }
        }
        $fp = @fopen($file, 'xb');
        if ($fp === false) {
            return null;
        }
        fwrite($fp, (string) (time() + $ttl));
        fclose($fp);
        return $file;
    }
}
