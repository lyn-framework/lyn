<?php

declare(strict_types=1);

namespace Lyn\Queue;

use Closure;
use InvalidArgumentException;
use Lyn\Db\Db;
use Lyn\Db\Schema;
use Lyn\Db\Table;
use Lyn\Live\Live;
use RuntimeException;
use Throwable;

/**
 * Zero-dependency durable database-backed job queue with:
 *  - Atomic race-safe job claiming (BEGIN IMMEDIATE on SQLite / conditional atomic update)
 *  - Priority ordering + delayed scheduling (`dispatchAfter`)
 *  - Unique job deduplication (`uniqueKey`)
 *  - Crash recovery via worker leases (`leaseSeconds`)
 *  - Exponential backoff retries + dead-letter `_lyn_failed_jobs` table
 *  - Named closure handlers OR invokable / `handle(array $payload)` job classes
 */
final class Queue
{
    public const JOBS_TABLE = '_lyn_jobs';
    public const FAILED_TABLE = '_lyn_failed_jobs';
    public const PROGRESS_TABLE = '_lyn_job_progress';
    public const MAX_PAYLOAD_BYTES = 1_048_576; // 1 MiB safety cap

    /** @var array<string, Closure(array<string, mixed>, Job): void> */
    private static array $handlers = [];

    private static string $connection = 'default';

    private static int $backoffBaseSeconds = 5;

    private static int $progressTtlSeconds = 3600;

    /** @var array<string, bool> connection => tables ensured */
    private static array $ensured = [];

    /** @var array<string, array<int, bool>> connection => [jobId => tracked] */
    private static array $trackedProgress = [];

    /** Sets the default DB connection name used by Queue (default: 'default'). */
    public static function useConnection(string $connection): void
    {
        self::$connection = $connection;
    }

    /** Sets the base delay (seconds) for exponential backoff retries (default: 5s -> 5s, 10s, 20s...). */
    public static function setBackoffBase(int $seconds): void
    {
        if ($seconds < 0) {
            throw new InvalidArgumentException('Backoff base seconds must be >= 0');
        }
        self::$backoffBaseSeconds = $seconds;
    }

    /** Sets how long (in seconds) completed/failed job progress rows are retained before pruning (default: 3600s). */
    public static function setProgressTtl(int $seconds): void
    {
        if ($seconds < 0) {
            throw new InvalidArgumentException('Progress TTL seconds must be >= 0');
        }
        self::$progressTtlSeconds = $seconds;
    }

    /**
     * Registers a named job handler:
     *     Queue::register('send_welcome', fn(array $payload) => ...);
     *
     * @param callable(array<string, mixed>, Job): mixed $handler
     */
    public static function register(string $name, callable $handler): void
    {
        $clean = trim($name);
        if ($clean === '') {
            throw new InvalidArgumentException('Job handler name cannot be empty');
        }
        self::$handlers[$clean] = Closure::fromCallable($handler);
    }

    /** Ensures `_lyn_jobs` and `_lyn_failed_jobs` tables exist on $connection (idempotent). */
    public static function ensureTables(?string $connection = null): void
    {
        $conn = $connection ?? self::$connection;
        if (isset(self::$ensured[$conn])) {
            return;
        }
        Schema::create(self::JOBS_TABLE, static function (Table $t): void {
            $t->id();
            $t->string('queue', 64)->default('default');
            $t->string('name', 191);
            $t->text('payload');
            $t->integer('attempts')->default(0);
            $t->integer('max_attempts')->default(3);
            $t->integer('priority')->default(0);
            $t->integer('available_at');
            $t->integer('reserved_at')->nullable();
            $t->string('reserved_by', 120)->nullable();
            $t->string('unique_key', 191)->nullable();
            $t->text('last_error')->nullable();
            $t->integer('created_at');
            $t->index(['queue', 'available_at', 'reserved_at']);
            $t->index(['queue', 'unique_key']);
        }, ifNotExists: true, connection: $conn);

        Schema::create(self::FAILED_TABLE, static function (Table $t): void {
            $t->id();
            $t->string('queue', 64)->default('default');
            $t->string('name', 191);
            $t->text('payload');
            $t->integer('attempts')->default(0);
            $t->string('exception_class', 191);
            $t->text('error_message');
            $t->text('trace')->nullable();
            $t->integer('failed_at');
            $t->index(['queue', 'failed_at']);
        }, ifNotExists: true, connection: $conn);

        Schema::create(self::PROGRESS_TABLE, static function (Table $t): void {
            $t->id();
            $t->integer('job_id')->unique();
            $t->string('queue', 64)->default('default');
            $t->string('name', 191);
            $t->string('status', 32)->default('pending');
            $t->integer('progress')->default(0);
            $t->text('message')->nullable();
            $t->text('result')->nullable();
            $t->text('error')->nullable();
            $t->integer('updated_at');
            $t->integer('expires_at');
            $t->index(['status', 'updated_at']);
            $t->index(['expires_at']);
        }, ifNotExists: true, connection: $conn);

        self::$ensured[$conn] = true;
    }

    /**
     * Persists a durable job onto $queue and returns its job ID.
     * If $uniqueKey is provided and a job with that key is already pending/reserved on $queue,
     * returns the existing job ID without inserting a duplicate.
     *
     * @param array<string, mixed> $payload
     */
    public static function dispatch(
        string $job,
        array $payload = [],
        string $queue = 'default',
        int $delaySeconds = 0,
        int $maxAttempts = 3,
        ?string $uniqueKey = null,
        int $priority = 0,
        ?string $connection = null,
        ?int $now = null,
    ): int {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);

        $job = trim($job);
        if ($job === '') {
            throw new InvalidArgumentException('Job name cannot be empty');
        }
        if ($maxAttempts < 1) {
            throw new InvalidArgumentException('maxAttempts must be at least 1');
        }
        $ts = $now ?? time();
        $availableAt = $ts + max(0, $delaySeconds);
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($encoded) > self::MAX_PAYLOAD_BYTES) {
            throw new InvalidArgumentException('Job payload exceeds maximum size of ' . self::MAX_PAYLOAD_BYTES . ' bytes');
        }

        return Db::transaction(static function () use ($conn, $queue, $job, $encoded, $maxAttempts, $priority, $availableAt, $uniqueKey, $ts): int {
            if ($uniqueKey !== null && $uniqueKey !== '') {
                $existing = Db::table(self::JOBS_TABLE, $conn)
                    ->where('queue', $queue)
                    ->where('unique_key', $uniqueKey)
                    ->first();
                if ($existing !== null) {
                    return (int) $existing['id'];
                }
            }

            return (int) Db::table(self::JOBS_TABLE, $conn)->insertGetId([
                'queue' => $queue,
                'name' => $job,
                'payload' => $encoded,
                'attempts' => 0,
                'max_attempts' => $maxAttempts,
                'priority' => $priority,
                'available_at' => $availableAt,
                'reserved_at' => null,
                'reserved_by' => null,
                'unique_key' => $uniqueKey !== '' ? $uniqueKey : null,
                'last_error' => null,
                'created_at' => $ts,
            ]);
        }, $conn);
    }

    /**
     * Convenience wrapper to schedule a delayed job.
     *
     * @param array<string, mixed> $payload
     */
    public static function dispatchAfter(
        int $delaySeconds,
        string $job,
        array $payload = [],
        string $queue = 'default',
        int $maxAttempts = 3,
        ?string $uniqueKey = null,
        int $priority = 0,
        ?string $connection = null,
        ?int $now = null,
    ): int {
        return self::dispatch($job, $payload, $queue, $delaySeconds, $maxAttempts, $uniqueKey, $priority, $connection, $now);
    }

    /**
     * Atomically claims the next eligible job from $queue (or reclaims an expired worker lease).
     * Safe under concurrent workers: wrapped in a write transaction + conditional update.
     */
    public static function reserve(
        string $queue = 'default',
        ?string $workerId = null,
        int $leaseSeconds = 60,
        ?string $connection = null,
        ?int $now = null,
    ): ?Job {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);

        $ts = $now ?? time();
        $staleBefore = $ts - max(1, $leaseSeconds);
        $worker = $workerId ?? (gethostname() . ':' . getmypid());

        return Db::transaction(static function () use ($conn, $queue, $ts, $staleBefore, $worker): ?Job {
            $rows = Db::select(
                'SELECT * FROM "' . self::JOBS_TABLE . '"'
                . ' WHERE "queue" = ? AND "available_at" <= ? AND ("reserved_at" IS NULL OR "reserved_at" <= ?)'
                . ' ORDER BY "priority" DESC, "available_at" ASC, "id" ASC LIMIT 1',
                [$queue, $ts, $staleBefore],
                $conn,
            );
            if ($rows === []) {
                return null;
            }
            $row = $rows[0];
            $id = (int) $row['id'];
            $nextAttempts = ((int) $row['attempts']) + 1;

            $affected = Db::statement(
                'UPDATE "' . self::JOBS_TABLE . '"'
                . ' SET "reserved_at" = ?, "reserved_by" = ?, "attempts" = ?'
                . ' WHERE "id" = ? AND ("reserved_at" IS NULL OR "reserved_at" <= ?)',
                [$ts, $worker, $nextAttempts, $id, $staleBefore],
                $conn,
            );
            if ($affected !== 1) {
                return null;
            }

            $row['reserved_at'] = $ts;
            $row['reserved_by'] = $worker;
            $row['attempts'] = $nextAttempts;
            return Job::fromRow($row, $conn);
        }, $conn);
    }

    /**
     * Claims and executes a single job from $queue.
     * Returns `'processed'`, `'failed'` (retried or dead-lettered), or `'empty'`.
     */
    public static function workNext(
        string $queue = 'default',
        ?string $workerId = null,
        int $leaseSeconds = 60,
        ?string $connection = null,
        ?int $now = null,
    ): string {
        $conn = $connection ?? self::$connection;
        $job = self::reserve($queue, $workerId, $leaseSeconds, $conn, $now);
        if ($job === null) {
            return 'empty';
        }
        return self::executeReserved($job, $conn, $now) ? 'processed' : 'failed';
    }

    /**
     * Runs a worker loop over one or more queues (comma-separated, checked in priority order).
     *
     * @return int number of jobs attempted (processed + failed)
     */
    public static function work(
        string $queues = 'default',
        int $sleepMs = 250,
        int $maxJobs = 0,
        bool $stopWhenEmpty = false,
        int $leaseSeconds = 60,
        ?string $workerId = null,
        ?string $connection = null,
    ): int {
        $queueList = array_values(array_filter(array_map('trim', explode(',', $queues)), static fn (string $q): bool => $q !== ''));
        if ($queueList === []) {
            $queueList = ['default'];
        }
        $processed = 0;

        while (true) {
            $didWork = false;
            foreach ($queueList as $q) {
                $status = self::workNext($q, $workerId, $leaseSeconds, $connection);
                if ($status !== 'empty') {
                    $didWork = true;
                    $processed++;
                    if ($maxJobs > 0 && $processed >= $maxJobs) {
                        return $processed;
                    }
                    break; // re-check higher-priority queues first
                }
            }

            if (!$didWork) {
                if ($stopWhenEmpty) {
                    return $processed;
                }
                usleep(max(10, $sleepMs) * 1000);
            }
        }
    }

    /**
     * Returns aggregate queue counts (pending, delayed, reserved, failed) and per-queue breakdown.
     *
     * @return array{pending: int, delayed: int, reserved: int, failed: int, queues: array<string, int>}
     */
    public static function stats(?string $connection = null, ?int $now = null): array
    {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);
        $ts = $now ?? time();

        $pending = (int) (Db::select(
            'SELECT COUNT(*) AS c FROM "' . self::JOBS_TABLE . '" WHERE "reserved_at" IS NULL AND "available_at" <= ?',
            [$ts],
            $conn,
        )[0]['c'] ?? 0);
        $delayed = (int) (Db::select(
            'SELECT COUNT(*) AS c FROM "' . self::JOBS_TABLE . '" WHERE "reserved_at" IS NULL AND "available_at" > ?',
            [$ts],
            $conn,
        )[0]['c'] ?? 0);
        $reserved = (int) (Db::select(
            'SELECT COUNT(*) AS c FROM "' . self::JOBS_TABLE . '" WHERE "reserved_at" IS NOT NULL',
            [],
            $conn,
        )[0]['c'] ?? 0);
        $failed = (int) (Db::select(
            'SELECT COUNT(*) AS c FROM "' . self::FAILED_TABLE . '"',
            [],
            $conn,
        )[0]['c'] ?? 0);

        $queues = [];
        foreach (Db::select('SELECT "queue", COUNT(*) AS c FROM "' . self::JOBS_TABLE . '" GROUP BY "queue"', [], $conn) as $row) {
            $queues[(string) $row['queue']] = (int) $row['c'];
        }

        return [
            'pending' => $pending,
            'delayed' => $delayed,
            'reserved' => $reserved,
            'failed' => $failed,
            'queues' => $queues,
        ];
    }

    /**
     * Lists active/pending jobs.
     *
     * @return list<Job>
     */
    public static function list(?string $queue = null, int $limit = 50, ?string $connection = null): array
    {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);
        $q = Db::table(self::JOBS_TABLE, $conn);
        if ($queue !== null && $queue !== '') {
            $q = $q->where('queue', $queue);
        }
        $rows = $q->orderBy('priority', 'desc')->orderBy('available_at', 'asc')->orderBy('id', 'asc')->limit($limit)->get();
        return array_map(static fn (array $r): Job => Job::fromRow($r, $conn), $rows);
    }

    /**
     * Lists dead-lettered failed jobs (most recent first).
     *
     * @return list<array<string, mixed>>
     */
    public static function failed(int $limit = 50, ?string $connection = null): array
    {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);
        return Db::table(self::FAILED_TABLE, $conn)->orderBy('id', 'desc')->limit($limit)->get();
    }

    /**
     * Re-queues a single failed job from `_lyn_failed_jobs` back into `_lyn_jobs` and returns the new job ID.
     */
    public static function retry(int $failedId, ?string $connection = null, ?int $now = null): int
    {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);

        return Db::transaction(static function () use ($conn, $failedId, $now): int {
            $row = Db::table(self::FAILED_TABLE, $conn)->where('id', $failedId)->first();
            if ($row === null) {
                throw new RuntimeException("Failed job #{$failedId} not found");
            }
            $payload = json_decode((string) ($row['payload'] ?? '{}'), true);
            $newId = self::dispatch(
                (string) $row['name'],
                is_array($payload) ? $payload : [],
                (string) ($row['queue'] ?? 'default'),
                delaySeconds: 0,
                maxAttempts: max(1, (int) ($row['attempts'] ?? 3)),
                connection: $conn,
                now: $now,
            );
            Db::table(self::FAILED_TABLE, $conn)->where('id', $failedId)->delete();
            return $newId;
        }, $conn);
    }

    /** Re-queues all failed jobs and returns the number of jobs re-queued. */
    public static function retryAll(?string $connection = null, ?int $now = null): int
    {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);
        $rows = Db::table(self::FAILED_TABLE, $conn)->orderBy('id', 'asc')->get();
        $count = 0;
        foreach ($rows as $row) {
            self::retry((int) $row['id'], $conn, $now);
            $count++;
        }
        return $count;
    }

    /** Deletes a single failed job record. */
    public static function forget(int $failedId, ?string $connection = null): bool
    {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);
        return Db::table(self::FAILED_TABLE, $conn)->where('id', $failedId)->delete() > 0;
    }

    /** Deletes all failed job records and returns the count removed. */
    public static function flushFailed(?string $connection = null): int
    {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);
        return Db::table(self::FAILED_TABLE, $conn)->delete();
    }

    /** Clears pending/reserved jobs (for a single queue or all queues). */
    public static function clear(?string $queue = null, ?string $connection = null): int
    {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);
        $q = Db::table(self::JOBS_TABLE, $conn);
        if ($queue !== null && $queue !== '') {
            $q = $q->where('queue', $queue);
        }
        return $q->delete();
    }

    /**
     * Records or updates progress (0–100) for a running job in `_lyn_job_progress`.
     * Usually called via `$job->progress($percent, $message, $result)` inside a job handler.
     */
    public static function reportProgress(
        int $jobId,
        int $percent,
        ?string $message = null,
        mixed $result = null,
        string $queue = 'default',
        string $name = '',
        ?string $connection = null,
        ?int $now = null,
    ): void {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);
        $ts = $now ?? time();
        $pct = max(0, min(100, $percent));
        $encodedResult = $result !== null
            ? json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
            : null;
        $expiresAt = $ts + self::$progressTtlSeconds;

        $existing = Db::table(self::PROGRESS_TABLE, $conn)->where('job_id', $jobId)->first();
        if ($existing !== null) {
            $update = [
                'status' => 'running',
                'progress' => $pct,
                'message' => $message,
                'error' => null,
                'updated_at' => $ts,
                'expires_at' => $expiresAt,
            ];
            if ($encodedResult !== null) {
                $update['result'] = $encodedResult;
            }
            Db::table(self::PROGRESS_TABLE, $conn)->where('job_id', $jobId)->update($update);
        } else {
            Db::table(self::PROGRESS_TABLE, $conn)->insert([
                'job_id' => $jobId,
                'queue' => $queue,
                'name' => $name,
                'status' => 'running',
                'progress' => $pct,
                'message' => $message,
                'result' => $encodedResult,
                'error' => null,
                'updated_at' => $ts,
                'expires_at' => $expiresAt,
            ]);
        }

        self::$trackedProgress[$conn][$jobId] = true;
        self::publishProgressLive($jobId, $conn, $ts);
    }

    /**
     * Returns live progress & status for a job ID, or `null` if unknown/expired.
     * Works even before the worker starts (falls back to `_lyn_jobs` for `'pending'` / `'running'`).
     *
     * @return array{jobId: int, queue: string, name: string, status: string, progress: int, message: ?string, result: mixed, error: ?string, updatedAt: int}|null
     */
    public static function progress(int $jobId, ?string $connection = null): ?array
    {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);

        $row = Db::table(self::PROGRESS_TABLE, $conn)->where('job_id', $jobId)->first();
        if ($row !== null) {
            return self::formatProgressRow($row);
        }

        $job = Db::table(self::JOBS_TABLE, $conn)->where('id', $jobId)->first();
        if ($job !== null) {
            return [
                'jobId' => (int) $job['id'],
                'queue' => (string) $job['queue'],
                'name' => (string) $job['name'],
                'status' => $job['reserved_at'] !== null ? 'running' : 'pending',
                'progress' => 0,
                'message' => null,
                'result' => null,
                'error' => isset($job['last_error']) && $job['last_error'] !== null ? (string) $job['last_error'] : null,
                'updatedAt' => (int) ($job['reserved_at'] ?? $job['created_at']),
            ];
        }

        return null;
    }

    /**
     * Lists recently updated job progress records (most recent first) for monitoring dashboards.
     *
     * @return list<array{jobId: int, queue: string, name: string, status: string, progress: int, message: ?string, result: mixed, error: ?string, updatedAt: int}>
     */
    public static function recentProgress(int $limit = 25, ?string $connection = null): array
    {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);
        $rows = Db::table(self::PROGRESS_TABLE, $conn)
            ->orderBy('updated_at', 'desc')
            ->orderBy('id', 'desc')
            ->limit($limit)
            ->get();
        return array_map(static fn (array $r): array => self::formatProgressRow($r), $rows);
    }

    /** Deletes expired progress rows (`expires_at <= $now`) and returns the number removed. */
    public static function pruneProgress(?string $connection = null, ?int $now = null): int
    {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);
        $ts = $now ?? time();
        return Db::statement(
            'DELETE FROM "' . self::PROGRESS_TABLE . '" WHERE "expires_at" <= ?',
            [$ts],
            $conn,
        );
    }

    /** Resets in-memory handler registry & ensured-table cache (for tests). */
    public static function reset(): void
    {
        self::$handlers = [];
        self::$connection = 'default';
        self::$backoffBaseSeconds = 5;
        self::$progressTtlSeconds = 3600;
        self::$ensured = [];
        self::$trackedProgress = [];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{jobId: int, queue: string, name: string, status: string, progress: int, message: ?string, result: mixed, error: ?string, updatedAt: int}
     */
    private static function formatProgressRow(array $row): array
    {
        $result = null;
        if (isset($row['result']) && $row['result'] !== null && $row['result'] !== '') {
            $result = json_decode((string) $row['result'], true);
        }
        return [
            'jobId' => (int) $row['job_id'],
            'queue' => (string) $row['queue'],
            'name' => (string) $row['name'],
            'status' => (string) $row['status'],
            'progress' => (int) $row['progress'],
            'message' => isset($row['message']) && $row['message'] !== null ? (string) $row['message'] : null,
            'result' => $result,
            'error' => isset($row['error']) && $row['error'] !== null ? (string) $row['error'] : null,
            'updatedAt' => (int) $row['updated_at'],
        ];
    }

    private static function executeReserved(Job $job, string $conn, ?int $now): bool
    {
        $ts = $now ?? time();
        unset(self::$trackedProgress[$conn][$job->id]);
        try {
            $handler = self::resolveHandler($job->name);
            $handler($job->payload, $job);
            Db::table(self::JOBS_TABLE, $conn)->where('id', $job->id)->delete();
            if (!empty(self::$trackedProgress[$conn][$job->id])) {
                Db::table(self::PROGRESS_TABLE, $conn)->where('job_id', $job->id)->update([
                    'status' => 'completed',
                    'progress' => 100,
                    'error' => null,
                    'updated_at' => $ts,
                    'expires_at' => $ts + self::$progressTtlSeconds,
                ]);
                unset(self::$trackedProgress[$conn][$job->id]);
                self::publishProgressLive($job->id, $conn, $ts);
            }
            return true;
        } catch (Throwable $e) {
            $errText = get_class($e) . ': ' . $e->getMessage();
            if ($job->attempts < $job->maxAttempts) {
                $delay = self::$backoffBaseSeconds > 0
                    ? min(3600, self::$backoffBaseSeconds * (1 << max(0, $job->attempts - 1)))
                    : 0;
                Db::table(self::JOBS_TABLE, $conn)->where('id', $job->id)->update([
                    'reserved_at' => null,
                    'reserved_by' => null,
                    'available_at' => $ts + $delay,
                    'last_error' => $errText,
                ]);
                if (!empty(self::$trackedProgress[$conn][$job->id])) {
                    Db::table(self::PROGRESS_TABLE, $conn)->where('job_id', $job->id)->update([
                        'status' => 'pending',
                        'error' => $errText,
                        'updated_at' => $ts,
                        'expires_at' => $ts + self::$progressTtlSeconds,
                    ]);
                    unset(self::$trackedProgress[$conn][$job->id]);
                    self::publishProgressLive($job->id, $conn, $ts);
                }
            } else {
                Db::transaction(static function () use ($conn, $job, $e, $ts, $errText): void {
                    Db::table(self::FAILED_TABLE, $conn)->insert([
                        'queue' => $job->queue,
                        'name' => $job->name,
                        'payload' => json_encode($job->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                        'attempts' => $job->attempts,
                        'exception_class' => get_class($e),
                        'error_message' => $e->getMessage(),
                        'trace' => $e->getTraceAsString(),
                        'failed_at' => $ts,
                    ]);
                    Db::table(self::JOBS_TABLE, $conn)->where('id', $job->id)->delete();
                    if (!empty(self::$trackedProgress[$conn][$job->id])) {
                        Db::table(self::PROGRESS_TABLE, $conn)->where('job_id', $job->id)->update([
                            'status' => 'failed',
                            'error' => $errText,
                            'updated_at' => $ts,
                            'expires_at' => $ts + self::$progressTtlSeconds,
                        ]);
                        unset(self::$trackedProgress[$conn][$job->id]);
                    }
                }, $conn);
                self::publishProgressLive($job->id, $conn, $ts);
            }
            return false;
        }
    }

    private static function publishProgressLive(int $jobId, string $conn, int $ts): void
    {
        $channel = 'job:' . $jobId;
        if (!Live::hasChannels() || !Live::hasChannelMatching($channel)) {
            return;
        }
        $snap = self::progress($jobId, $conn);
        if ($snap !== null) {
            Live::publish($channel, $snap, 'progress', $conn, $ts);
        }
    }

    /** @return Closure(array<string, mixed>, Job): mixed */
    private static function resolveHandler(string $name): Closure
    {
        if (isset(self::$handlers[$name])) {
            return self::$handlers[$name];
        }
        if (class_exists($name)) {
            $ref = new \ReflectionClass($name);
            $hasHandle = $ref->hasMethod('handle') && $ref->getMethod('handle')->isPublic();
            $hasInvoke = $ref->hasMethod('__invoke') && $ref->getMethod('__invoke')->isPublic();
            if (!$ref->isInstantiable() || (!$hasHandle && !$hasInvoke)) {
                throw new RuntimeException("Job class '{$name}' must be instantiable and implement public handle(array \$payload) or __invoke(array \$payload)");
            }
            $ctor = $ref->getConstructor();
            if ($ctor !== null && (!$ctor->isPublic() || $ctor->getNumberOfRequiredParameters() > 0)) {
                throw new RuntimeException("Job class '{$name}' must have a public zero-required-argument constructor");
            }
            $instance = $ref->newInstance();
            if ($hasHandle) {
                return static fn (array $payload, Job $job): mixed => $instance->handle($payload, $job);
            }
            return static fn (array $payload, Job $job): mixed => $instance($payload, $job);
        }
        throw new RuntimeException("No job handler registered for '{$name}'");
    }
}
