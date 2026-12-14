<?php

declare(strict_types=1);

namespace Lyn\Tests;

use InvalidArgumentException;
use Lyn\Cli\Application;
use Lyn\Db\Db;
use Lyn\Queue\Job;
use Lyn\Queue\Queue;
use RuntimeException;

final class QueueTestHandleJob
{
    /** @var list<array<string, mixed>> */
    public static array $ran = [];

    /** @param array<string, mixed> $payload */
    public function handle(array $payload, Job $job): void
    {
        self::$ran[] = $payload + ['_id' => $job->id];
    }
}

final class QueueTestInvokableJob
{
    public static int $calls = 0;

    /** @param array<string, mixed> $payload */
    public function __invoke(array $payload): void
    {
        self::$calls += (int) ($payload['delta'] ?? 1);
    }
}

final class QueueTestInvalidJob
{
}

final class QueueTest
{
    public function run(): void
    {
        Db::reset();
        Queue::reset();
        QueueTestHandleJob::$ran = [];
        QueueTestInvokableJob::$calls = 0;

        $dbFile = sys_get_temp_dir() . '/lyn_queue_' . bin2hex(random_bytes(4)) . '.sqlite';
        try {
            Db::connect('sqlite:' . $dbFile, wal: true);
            Queue::useConnection('default');
            Queue::setBackoffBase(5);

            $this->testValidationErrors();
            $this->testDispatchPriorityDeduplicationAndDelay();
            $this->testClassAndClosureHandlers();
            $this->testRetriesBackoffDeadLetterAndRetry();
            $this->testStaleLeaseReclamation();
            $this->testWorkerLoopAndCli();
        } finally {
            Queue::reset();
            Db::reset();
            @unlink($dbFile);
            @unlink($dbFile . '-wal');
            @unlink($dbFile . '-shm');
        }
    }

    private function testValidationErrors(): void
    {
        $threw = false;
        try {
            Queue::setBackoffBase(-1);
        } catch (InvalidArgumentException) {
            $threw = true;
        }
        Assert::true($threw, 'negative backoff throws');

        $threw = false;
        try {
            Queue::register('   ', static fn (): null => null);
        } catch (InvalidArgumentException) {
            $threw = true;
        }
        Assert::true($threw, 'empty handler name throws');

        $threw = false;
        try {
            Queue::dispatch('');
        } catch (InvalidArgumentException) {
            $threw = true;
        }
        Assert::true($threw, 'empty job name throws');

        $threw = false;
        try {
            Queue::dispatch('ok', maxAttempts: 0);
        } catch (InvalidArgumentException) {
            $threw = true;
        }
        Assert::true($threw, 'maxAttempts < 1 throws');
    }

    private function testDispatchPriorityDeduplicationAndDelay(): void
    {
        $now = time();
        $order = [];
        Queue::register('record', static function (array $payload) use (&$order): void {
            $order[] = $payload['tag'];
        });

        $id1 = dispatch('record', ['tag' => 'low'], priority: 0);
        $id2 = Queue::dispatch('record', ['tag' => 'high'], priority: 10, now: $now);
        // Deduplication with uniqueKey returns the existing job ID
        $id3 = Queue::dispatch('record', ['tag' => 'dup'], uniqueKey: 'invoice:42', now: $now);
        $id3Dup = Queue::dispatch('record', ['tag' => 'dup2'], uniqueKey: 'invoice:42', now: $now);
        Assert::same($id3, $id3Dup, 'uniqueKey deduplicates pending job');

        // Delayed job is not reserved until available_at
        $delayedId = Queue::dispatchAfter(120, 'record', ['tag' => 'later'], now: $now);
        Assert::true($delayedId > 0);

        $stats = Queue::stats(now: $now);
        Assert::same(3, $stats['pending'], '3 ready pending jobs');
        Assert::same(1, $stats['delayed'], '1 delayed job');
        Assert::same(0, $stats['reserved']);
        Assert::same(0, $stats['failed']);
        Assert::same(4, $stats['queues']['default'] ?? 0);

        $listed = Queue::list('default', 10);
        Assert::same(4, count($listed));
        Assert::same('high', $listed[0]->payload['tag'], 'highest priority first');

        // Process the 3 ready jobs at $now
        Assert::same('processed', Queue::workNext('default', 'w1', 60, null, $now));
        Assert::same('processed', Queue::workNext('default', 'w1', 60, null, $now));
        Assert::same('processed', Queue::workNext('default', 'w1', 60, null, $now));
        Assert::same('empty', Queue::workNext('default', 'w1', 60, null, $now), 'delayed job not ready yet');
        Assert::same('high', $order[0], 'high priority ran first');

        // Advance clock past delay
        Assert::same('processed', Queue::workNext('default', 'w1', 60, null, $now + 121));
        Assert::same('later', $order[3], 'delayed job ran once ready');

        Assert::true($id1 > 0 && $id2 > 0);
    }

    private function testClassAndClosureHandlers(): void
    {
        $now = 1_700_000_000;
        Queue::dispatch(QueueTestHandleJob::class, ['email' => 'a@b.test'], now: $now);
        Queue::dispatch(QueueTestInvokableJob::class, ['delta' => 7], now: $now);
        Queue::dispatch(QueueTestInvalidJob::class, [], maxAttempts: 1, now: $now);
        Queue::dispatch('unregistered_job_xyz', [], maxAttempts: 1, now: $now);

        Assert::same('processed', Queue::workNext('default', 'w1', 60, null, $now));
        Assert::same('processed', Queue::workNext('default', 'w1', 60, null, $now));
        Assert::same('failed', Queue::workNext('default', 'w1', 60, null, $now), 'invalid job class fails');
        Assert::same('failed', Queue::workNext('default', 'w1', 60, null, $now), 'unregistered job fails');

        Assert::same('a@b.test', QueueTestHandleJob::$ran[0]['email'] ?? null);
        Assert::same(7, QueueTestInvokableJob::$calls);
        Assert::same(2, Queue::flushFailed(), 'flushed 2 failed jobs');
    }

    private function testRetriesBackoffDeadLetterAndRetry(): void
    {
        $now = 1_700_000_000;
        $attempts = 0;
        Queue::register('flaky', static function () use (&$attempts): void {
            $attempts++;
            throw new RuntimeException('boom #' . $attempts);
        });

        Queue::dispatch('flaky', ['x' => 1], queue: 'emails', maxAttempts: 2, now: $now);

        // Attempt 1 fails -> released with 5s backoff (5 * 2^0)
        Assert::same('failed', Queue::workNext('emails', 'w1', 60, null, $now));
        Assert::same('empty', Queue::workNext('emails', 'w1', 60, null, $now + 4), 'still in backoff window');

        // Attempt 2 at +5s fails -> attempts == maxAttempts -> moved to _lyn_failed_jobs
        Assert::same('failed', Queue::workNext('emails', 'w1', 60, null, $now + 5));
        Assert::same(0, count(Queue::list('emails')), 'removed from active jobs');

        $failed = Queue::failed();
        Assert::same(1, count($failed), 'moved to dead-letter table');
        Assert::same('flaky', $failed[0]['name']);
        Assert::same('boom #2', $failed[0]['error_message']);

        // Retry missing ID throws
        $missing = false;
        try {
            Queue::retry(999999);
        } catch (RuntimeException) {
            $missing = true;
        }
        Assert::true($missing, 'retry missing failed ID throws');

        // Register fixed handler and retryAll()
        $fixed = false;
        Queue::register('flaky', static function () use (&$fixed): void {
            $fixed = true;
        });
        Assert::same(1, Queue::retryAll(now: $now + 10));
        Assert::same([], Queue::failed(), 'failed table cleared after retryAll');
        Assert::same('processed', Queue::workNext('emails', 'w1', 60, null, $now + 10));
        Assert::true($fixed, 're-queued job succeeded');

        // forget() single failed job
        Queue::register('always_fail', static function (): void {
            throw new RuntimeException('nope');
        });
        Queue::dispatch('always_fail', maxAttempts: 1, now: $now);
        Queue::workNext('default', 'w1', 60, null, $now);
        $f = Queue::failed();
        Assert::true(Queue::forget((int) $f[0]['id']), 'forget removes failed job');
        Assert::same(false, Queue::forget((int) $f[0]['id']), 'second forget returns false');
    }

    private function testStaleLeaseReclamation(): void
    {
        $now = 1_700_000_000;
        $id = Queue::dispatch('lease_job', ['k' => 'v'], now: $now);

        // Worker 1 reserves the job and "crashes" (never completes or releases)
        $claimed1 = Queue::reserve('default', 'worker-1', leaseSeconds: 30, now: $now);
        Assert::true($claimed1 !== null && $claimed1->id === $id);
        Assert::same(1, $claimed1->attempts);

        // Within lease (now + 10): Worker 2 cannot steal it
        Assert::same(null, Queue::reserve('default', 'worker-2', leaseSeconds: 30, now: $now + 10));

        // After lease expires (now + 31): Worker 2 reclaims it safely
        $claimed2 = Queue::reserve('default', 'worker-2', leaseSeconds: 30, now: $now + 31);
        Assert::true($claimed2 !== null && $claimed2->id === $id);
        Assert::same('worker-2', $claimed2->reservedBy);
        Assert::same(2, $claimed2->attempts);

        Assert::same(1, Queue::clear('default'), 'clear removes active job');
    }

    private function testWorkerLoopAndCli(): void
    {
        $seen = [];
        Queue::register('multi', static function (array $p) use (&$seen): void {
            $seen[] = $p['q'];
        });
        Queue::dispatch('multi', ['q' => 'low'], queue: 'low');
        Queue::dispatch('multi', ['q' => 'high'], queue: 'high');

        // Multi-queue worker checks 'high' before 'low'
        $ran = Queue::work('high,low', sleepMs: 10, maxJobs: 0, stopWhenEmpty: true);
        Assert::same(2, $ran);
        Assert::same(['high', 'low'], $seen, 'higher priority queue drained first');

        // CLI queue:status, queue:work --stop-when-empty, queue:failed, queue:retry
        Queue::dispatch('multi', ['q' => 'cli']);
        $app = new Application();
        ob_start();
        $rc1 = $app->run(['lyn', 'queue:status']);
        $out1 = (string) ob_get_clean();
        Assert::same(0, $rc1);
        Assert::contains('Pending:  1', $out1);

        ob_start();
        $rc2 = $app->run(['lyn', 'queue:work', '--stop-when-empty', '--queue', 'default']);
        $out2 = (string) ob_get_clean();
        Assert::same(0, $rc2);
        Assert::contains('Processed 1 job(s)', $out2);

        ob_start();
        $rc3 = $app->run(['lyn', 'queue:failed']);
        $out3 = (string) ob_get_clean();
        Assert::same(0, $rc3);
        Assert::contains('No failed jobs.', $out3);
    }
}
