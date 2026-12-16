<?php

declare(strict_types=1);

namespace Lyn\Tests;

use DateTimeImmutable;
use DateTimeZone;
use Lyn\Db\Db;
use Lyn\Live\Live;
use Lyn\Live\MercureTransport;
use Lyn\Live\RedisTransport;
use Lyn\Live\TransportInterface;
use Lyn\Queue\Job;
use Lyn\Queue\Queue;
use Lyn\Schedule\CronExpression;
use Lyn\Schedule\Schedule;
use PDO;
use PDOStatement;
use RuntimeException;

/**
 * Feedback #3 items 11, 23 and the queue / live / schedule parts of 26: SQL in each database's dialect, live
 * publish failures that mustn't fail writes, job owners, lease ownership, unique keys, Redis replies after a
 * timeout, Mercure ids, Vixie cron day and DST rules, and flock() schedule locks.
 */
final class Feedback3QueueLiveTest
{
    public function run(): void
    {
        try {
            $this->testSqlDialects();
            $this->testLeaseOwnership();
            $this->testExtendLease();
            $this->testUniqueKeyIsEnforcedByIndex();
            $this->testJobOwnerAndGuard();
            $this->testOwnerColumnAddedToOldTables();
            $this->testTransportFailureDoesNotFailWrites();
            $this->testNotificationsWaitForTransaction();
            $this->testSqlEventsRollBackWithTheWrite();
            $this->testAfterCommit();
            $this->testRolledBackWritesNotifyNobody();
            $this->testLiveGuardNeedsExactTrue();
            $this->testRedisClosesSocketAfterTimeout();
            $this->testMercureIdsAcrossProcesses();
            $this->testCronDayOfMonthOrDayOfWeek();
            $this->testCronDaylightSaving();
            $this->testScheduleLocksUseFlock();
        } finally {
            Live::reset();
            Queue::reset();
            Schedule::reset();
            Db::reset();
        }
    }

    // ---- #11: the statements Queue and Live write, per driver ----

    private function testSqlDialects(): void
    {
        $logs = [];
        foreach (['mysql', 'pgsql', 'sqlsrv'] as $driver) {
            $logs[$driver] = $this->runQueueAndLiveOn($driver);
        }

        foreach (['mysql', 'sqlsrv'] as $driver) {
            foreach ($logs[$driver] as $sql) {
                // A double-quoted name is a string in MySQL's default sql_mode, and not an identifier in SQL Server
                Assert::true(preg_match('/"[A-Za-z_]+"/', $sql) !== 1, "{$driver}: no double-quoted identifiers in: {$sql}");
            }
        }
        foreach ($logs['sqlsrv'] as $sql) {
            Assert::true(!str_contains($sql, ' LIMIT '), "sqlsrv: no LIMIT in: {$sql}");
        }

        $mysql = implode("\n", $logs['mysql']);
        Assert::contains('SELECT * FROM `_lyn_jobs` WHERE `queue` = ? AND `available_at` <= ? AND (`reserved_at` IS NULL OR `reserved_at` <= ?)'
            . ' ORDER BY `priority` DESC, `available_at` ASC, `id` ASC LIMIT 1', $mysql, 'mysql reserve');
        Assert::contains('UPDATE `_lyn_jobs` SET `reserved_at` = ?, `reserved_by` = ?, `attempts` = ? WHERE `id` = ?'
            . ' AND (`reserved_at` IS NULL OR `reserved_at` <= ?)', $mysql, 'mysql claim');
        Assert::contains('SELECT `queue`, COUNT(*) AS c FROM `_lyn_jobs` GROUP BY `queue`', $mysql, 'mysql stats');
        Assert::contains('DELETE FROM `_lyn_job_progress` WHERE `expires_at` <= ?', $mysql, 'mysql prune progress');
        Assert::contains('DELETE FROM `_lyn_live_events` WHERE `created_at` <= ?', $mysql, 'mysql live auto-prune');
        Assert::contains('SELECT MAX(`id`) AS m FROM `_lyn_live_events`', $mysql, 'mysql latestCursor');
        Assert::contains('SELECT `id`, `channel`, `event`, `payload`, `created_at` FROM `_lyn_live_events` WHERE `id` > ?'
            . ' AND `channel` IN (?, ?) ORDER BY `id` ASC LIMIT 50', $mysql, 'mysql since');
        Assert::contains('ALTER TABLE `_lyn_jobs` ADD COLUMN `owner` VARCHAR(191)', $mysql, 'mysql owner column upgrade');

        $pgsql = implode("\n", $logs['pgsql']);
        Assert::contains('SELECT * FROM "_lyn_jobs" WHERE "queue" = ? AND "available_at" <= ?', $pgsql, 'pgsql reserve');
        Assert::contains('ORDER BY "id" ASC LIMIT 50', $pgsql, 'pgsql since');
        // The unique-key lookups lock, so MySQL's repeatable read sees the other dispatch's committed rows
        Assert::contains('SELECT "job_id" FROM "_lyn_job_unique_keys" WHERE "queue" = ? AND "unique_key" = ? LIMIT 1 FOR UPDATE', $pgsql);

        $sqlsrv = implode("\n", $logs['sqlsrv']);
        Assert::contains('SELECT * FROM [_lyn_jobs] WHERE [queue] = ? AND [available_at] <= ? AND ([reserved_at] IS NULL OR [reserved_at] <= ?)'
            . ' ORDER BY [priority] DESC, [available_at] ASC, [id] ASC OFFSET 0 ROWS FETCH NEXT 1 ROWS ONLY', $sqlsrv, 'sqlsrv reserve');
        Assert::contains('ORDER BY [id] ASC OFFSET 0 ROWS FETCH NEXT 50 ROWS ONLY', $sqlsrv, 'sqlsrv since');
        Assert::contains('SELECT MAX([id]) AS m FROM [_lyn_live_events]', $sqlsrv, 'sqlsrv latestCursor');
        Assert::contains('ALTER TABLE [_lyn_jobs] ADD [owner] NVARCHAR(191)', $sqlsrv, 'sqlsrv owner column upgrade');
    }

    /** @return list<string> every statement Queue and Live sent through a fake connection of this driver */
    private function runQueueAndLiveOn(string $driver): array
    {
        $name = 'f3_' . $driver;
        $pdo = new Feedback3FakePdo($driver);
        $pdo->responses = [
            // Schema::hasTable() for _lyn_live_events
            '/SHOW TABLES|pg_tables|INFORMATION_SCHEMA\.TABLES/' => [['name' => Live::EVENTS_TABLE]],
            // latestCursor(): an event newer than since(…, 0), so with APCu on since() still runs its query
            '/^SELECT MAX\(/' => [['m' => 5]],
            // the reserve SELECT finds one job, so the claiming UPDATE runs too
            '/^SELECT \* FROM .?_lyn_jobs.? WHERE .*ORDER BY/s' => [[
                'id' => 5, 'queue' => 'default', 'name' => 'x', 'payload' => '{}', 'attempts' => 0, 'max_attempts' => 3,
                'priority' => 0, 'available_at' => 1, 'reserved_at' => null, 'reserved_by' => null, 'unique_key' => null,
                'last_error' => null, 'created_at' => 1, 'owner' => null,
            ]],
        ];
        Db::connect($pdo, name: $name);
        Queue::reset();
        Live::reset();
        try {
            Queue::dispatch('x', ['a' => 1], uniqueKey: 'k1', connection: $name, owner: 7);
            Queue::reserve('default', 'w1', connection: $name);
            Queue::stats($name);
            Queue::pruneProgress($name);
            Queue::clear(null, $name);
            Queue::ownerOf(5, $name);

            Live::useConnection($name);
            Live::publish('orders', ['id' => 1], now: 1_700_000_000);
            // With APCu on (phpdbg, FPM) publish() caches the cursor; drop it so latestCursor() runs its query
            if (function_exists('apcu_delete')) {
                \apcu_delete("lyn:live:{$name}:cursor");
            }
            Live::latestCursor($name);
            Live::since(['orders', 'orders:1'], 0, 50, $name);
            Live::prune(60, $name);

            // Force the unique-key conflict path: the insert fails as a duplicate, and the holder is looked up
            $pdo->failNext = '/INSERT INTO .?_lyn_job_unique_keys/';
            try {
                Queue::dispatch('x', [], uniqueKey: 'k2', connection: $name);
            } catch (\Throwable) {
                // the fake finds no holder and fails the retry too; only the statements matter here
            }
            return $pdo->log;
        } finally {
            Live::reset();
            Queue::reset();
            Db::disconnect($name);
        }
    }

    // ---- #26: a job that outlives its lease ----

    private function testLeaseOwnership(): void
    {
        $this->freshDb();
        // The lost-lease warnings below are expected: keep them out of the test output
        $log = ini_set('error_log', sys_get_temp_dir() . '/lyn_f3_queue_' . getmypid() . '.log');
        try {
            $this->runLeaseOwnership();
        } finally {
            @unlink((string) ini_get('error_log'));
            ini_set('error_log', $log === false ? '' : $log);
        }
    }

    private function runLeaseOwnership(): void
    {
        $now = 1_700_000_000;

        // Worker 1's run outlasts its lease; worker 2 claims the job meanwhile. Worker 1 then must not delete it.
        $id = Queue::dispatch('slow', ['n' => 1], now: $now);
        $stolen = null;
        Queue::register('slow', static function () use (&$stolen, $now): void {
            $stolen = Queue::reserve('default', 'w2', leaseSeconds: 30, now: $now + 31);
        });
        Assert::same('processed', Queue::workNext('default', 'w1', leaseSeconds: 30, now: $now));
        Assert::true($stolen instanceof Job && $stolen->id === $id, 'second worker claimed the expired lease');
        $row = Db::table('_lyn_jobs')->where('id', $id)->first();
        Assert::true($row !== null, 'the first worker did not delete the job the second one is running');
        Assert::same('w2', $row['reserved_by'] ?? null);

        // The same with a failing run, and with both workers using the same worker id
        Queue::clear();
        $id2 = Queue::dispatch('slow_fail', [], maxAttempts: 1, now: $now);
        Queue::register('slow_fail', static function () use ($now): void {
            Queue::reserve('default', 'same', leaseSeconds: 30, now: $now + 31);
            throw new RuntimeException('late failure');
        });
        Assert::same('failed', Queue::workNext('default', 'same', leaseSeconds: 30, now: $now));
        Assert::same(0, count(Queue::failed()), 'a run that lost its lease does not dead-letter the job');
        Assert::same(2, (int) Db::table('_lyn_jobs')->where('id', $id2)->value('attempts'), 'the second claim still holds it');

        // A run that still holds its lease finishes normally
        Queue::clear();
        Queue::register('quick', static fn () => null);
        $id3 = Queue::dispatch('quick', [], now: $now);
        Assert::same('processed', Queue::workNext('default', 'w1', now: $now));
        Assert::same(null, Db::table('_lyn_jobs')->where('id', $id3)->first());
    }

    private function testExtendLease(): void
    {
        $this->freshDb();
        $now = 1_700_000_000;
        Queue::dispatch('long', [], now: $now);
        $job = Queue::reserve('default', 'w1', leaseSeconds: 30, now: $now);
        Assert::true($job !== null);
        Assert::true(Queue::extendLease($job, $now + 25), 'renewing a held lease succeeds');
        Assert::true(Queue::extendLease($job, $now + 25), 'renewing twice in the same second still reports true');
        Assert::same(null, Queue::reserve('default', 'w2', leaseSeconds: 30, now: $now + 31), 'renewed lease is not claimable');
        $taken = Queue::reserve('default', 'w2', leaseSeconds: 30, now: $now + 56);
        Assert::true($taken !== null, 'claimable once the renewed lease runs out');
        Assert::same(false, $job->extendLease(), 'the first worker learns it lost the job');

        $listed = Queue::list()[0];
        Assert::same(false, Queue::extendLease(new Job(...[...get_object_vars($listed), 'reservedBy' => null])),
            'an unreserved Job snapshot is never marked reserved');
        Queue::clear();
    }

    // ---- #26: uniqueKey ----

    private function testUniqueKeyIsEnforcedByIndex(): void
    {
        $this->freshDb();
        $now = 1_700_000_000;
        $a = Queue::dispatch('sync', [], uniqueKey: 'stripe:9', now: $now);

        // Another dispatch that started before $a committed doesn't see it in _lyn_jobs: hide it the same way
        Db::table('_lyn_jobs')->where('id', $a)->update(['unique_key' => null]);
        $b = Queue::dispatch('sync', [], uniqueKey: 'stripe:9', now: $now);
        Assert::same($a, $b, 'the unique index settles the race in favour of the first job');
        Assert::same(1, Db::table('_lyn_jobs')->count(), 'no duplicate row is left behind');

        // A key whose job was deleted outside Queue doesn't block the key forever
        Db::table('_lyn_jobs')->where('id', $a)->delete();
        $c = Queue::dispatch('sync', [], uniqueKey: 'stripe:9', now: $now);
        Assert::true($c !== $a, 'a stale key is freed');
        Assert::same($c, (int) Db::table(Queue::UNIQUE_TABLE)->where('unique_key', 'stripe:9')->value('job_id'));

        // Finishing the job frees the key
        Queue::register('sync', static fn () => null);
        Assert::same('processed', Queue::workNext(now: $now));
        Assert::same(0, Db::table(Queue::UNIQUE_TABLE)->count(), 'completion frees the key');
        $d = Queue::dispatch('sync', [], uniqueKey: 'stripe:9', now: $now);
        Assert::true($d !== $c, 'the key can be used again');

        Queue::clear();
        Assert::same(0, Db::table(Queue::UNIQUE_TABLE)->count(), 'clear() frees keys too');
    }

    // ---- #23: job:{id} readable only by its owner ----

    private function testJobOwnerAndGuard(): void
    {
        $this->freshDb();
        Live::reset();
        Live::channel('job:{id}', Queue::jobGuard());
        $mine = Queue::dispatch('report', [], owner: 7);
        $nobodys = Queue::dispatch('report', []);

        Assert::true(Queue::isOwner($mine, 7) && Queue::isOwner($mine, '7'));
        Assert::same('9', Queue::ownerOf(\dispatch('report', [], owner: 9)), 'the dispatch() helper passes the owner on');
        Assert::true(!Queue::isOwner($mine, 8) && !Queue::isOwner($nobodys, 7) && !Queue::isOwner($mine, null));
        Assert::true(Live::canSubscribe("job:{$mine}", ['id' => 7]), 'owner may subscribe');
        Assert::true(!Live::canSubscribe("job:{$mine}", ['id' => 8]), 'another user may not');
        Assert::true(!Live::canSubscribe("job:{$mine}", null), 'a guest may not');
        Assert::true(!Live::canSubscribe("job:{$nobodys}", ['id' => 7]), 'a job without owner belongs to nobody');
        Assert::true(!Live::canSubscribe('job:0x1', ['id' => 7]), 'odd ids are refused');

        // Still guarded, with its final status readable, after the job has finished and left _lyn_jobs
        Queue::register('report', static fn () => null);
        Queue::work(stopWhenEmpty: true);
        Assert::same(0, Db::table('_lyn_jobs')->count());
        Assert::same('completed', Queue::progress($mine)['status'] ?? null, 'owned jobs keep a final status');
        Assert::true(Live::canSubscribe("job:{$mine}", ['id' => 7]));
        Assert::true(!Live::canSubscribe("job:{$mine}", ['id' => 8]));
        Live::reset();
    }

    private function testOwnerColumnAddedToOldTables(): void
    {
        $this->freshDb();
        // _lyn_jobs and _lyn_job_progress as Lyn created them before job owners
        Db::statement('CREATE TABLE "_lyn_jobs" ("id" INTEGER PRIMARY KEY AUTOINCREMENT, "queue" TEXT NOT NULL DEFAULT \'default\','
            . ' "name" TEXT NOT NULL, "payload" TEXT NOT NULL, "attempts" INTEGER NOT NULL DEFAULT 0, "max_attempts" INTEGER NOT NULL DEFAULT 3,'
            . ' "priority" INTEGER NOT NULL DEFAULT 0, "available_at" INTEGER NOT NULL, "reserved_at" INTEGER, "reserved_by" TEXT,'
            . ' "unique_key" TEXT, "last_error" TEXT, "created_at" INTEGER NOT NULL)');
        Db::statement('CREATE TABLE "_lyn_job_progress" ("id" INTEGER PRIMARY KEY AUTOINCREMENT, "job_id" INTEGER NOT NULL UNIQUE,'
            . ' "queue" TEXT NOT NULL DEFAULT \'default\', "name" TEXT NOT NULL, "status" TEXT NOT NULL DEFAULT \'pending\','
            . ' "progress" INTEGER NOT NULL DEFAULT 0, "message" TEXT, "result" TEXT, "error" TEXT, "updated_at" INTEGER NOT NULL,'
            . ' "expires_at" INTEGER NOT NULL)');
        $id = Queue::dispatch('old', [], owner: 'u-1');
        Assert::same('u-1', Queue::ownerOf($id), 'owner column added on first use');
    }

    // ---- #23: a live transport that fails ----

    private function testTransportFailureDoesNotFailWrites(): void
    {
        $this->freshDb();
        Live::reset();
        Db::statement('CREATE TABLE orders (id INTEGER PRIMARY KEY AUTOINCREMENT, status TEXT)');
        Live::watch('orders');
        $transport = new Feedback3Transport(fail: true);
        Live::useTransport($transport);
        $failures = [];
        Live::onPublishFailure(static function (string $channel, \Throwable $e) use (&$failures): void {
            $failures[] = $channel . ': ' . $e->getMessage();
        });

        $id = (int) Db::table('orders')->insertGetId(['status' => 'new']);
        Assert::same(1, Db::table('orders')->where('id', $id)->update(['status' => 'paid']), 'update succeeds with Redis down');
        Db::transaction(static fn () => Db::table('orders')->insert(['status' => 'in-tx']));
        Live::flushDeferred();
        Assert::same(2, Db::table('orders')->count(), 'the transaction was not rolled back by the publish failure');
        Assert::same(['orders: redis down', 'orders: redis down', 'orders: redis down'], $failures, 'failures are reported, not thrown');

        // A failing progress publish doesn't fail (and so retry) the job; its warning is expected, keep it quiet
        Live::channel('job:{id}', static fn (): bool => true);
        Queue::register('progressing', static function (array $p, Job $job): void {
            $job->progress(50, 'half');
        });
        $progressJob = Queue::dispatch('progressing');
        $log = ini_set('error_log', sys_get_temp_dir() . '/lyn_f3_live_' . getmypid() . '.log');
        try {
            Assert::same('processed', Queue::workNext());
        } finally {
            @unlink((string) ini_get('error_log'));
            ini_set('error_log', $log === false ? '' : $log);
        }
        Assert::same('completed', Queue::progress($progressJob)['status'] ?? null, 'the progress itself was stored');

        // An explicit publish still throws: the caller asked for it and can decide
        Assert::throws(static fn () => Live::publish('orders', null), 'redis down');
        Live::reset();
    }

    private function testNotificationsWaitForTransaction(): void
    {
        $this->freshDb();
        Live::reset();
        Db::statement('CREATE TABLE orders (id INTEGER PRIMARY KEY AUTOINCREMENT, status TEXT)');
        Live::watch('orders');
        $transport = new Feedback3Transport();
        Live::useTransport($transport);

        $seenInside = -1;
        Db::transaction(static function () use ($transport, &$seenInside): void {
            Db::table('orders')->insert(['status' => 'a']);
            $seenInside = count($transport->published);
        });
        Assert::same(0, $seenInside, 'nothing is pushed while the write is uncommitted');
        Db::table('orders')->insert(['status' => 'b']); // the next notification sends what was held back first
        Assert::same(['orders', 'orders'], array_column($transport->published, 'channel'));
        Live::reset();
    }

    private function testSqlEventsRollBackWithTheWrite(): void
    {
        $this->freshDb();
        Live::reset();
        Db::statement('CREATE TABLE orders (id INTEGER PRIMARY KEY AUTOINCREMENT, status TEXT)');
        Live::watch('orders');
        try {
            Db::transaction(static function (): void {
                Db::table('orders')->insert(['status' => 'x']);
                throw new RuntimeException('abort');
            });
        } catch (RuntimeException) {
        }
        Assert::same([], Live::since(['orders'])['events'], 'the event rolled back with the write');
        Db::table('orders')->insert(['status' => 'y']);
        Assert::same(1, count(Live::since(['orders'])['events']));
        Live::reset();
    }

    /** Db::afterCommit(): after the outermost COMMIT, dropped by the rollback of its own (nested) transaction */
    private function testAfterCommit(): void
    {
        $this->freshDb();
        $log = [];
        Db::afterCommit(static function () use (&$log): void {
            $log[] = 'now';
        });
        Assert::same(['now'], $log, 'outside a transaction it runs at once');
        Assert::same(0, Db::transactionLevel());

        $log = [];
        Db::transaction(static function () use (&$log): void {
            Assert::same(1, Db::transactionLevel());
            Db::afterCommit(static function () use (&$log): void {
                $log[] = 'outer';
            });
            Db::transaction(static function () use (&$log): void {
                Assert::same(2, Db::transactionLevel());
                Db::afterCommit(static function () use (&$log): void {
                    $log[] = 'released savepoint';
                });
            });
            try {
                Db::transaction(static function () use (&$log): void {
                    Db::afterCommit(static function () use (&$log): void {
                        $log[] = 'rolled-back savepoint';
                    });
                    throw new RuntimeException('inner abort');
                });
            } catch (RuntimeException) {
            }
            $log[] = 'body done';
        });
        Assert::same(['body done', 'outer', 'released savepoint'], $log, 'after the commit, in order; a rolled-back savepoint drops its own');

        $log = [];
        try {
            Db::transaction(static function () use (&$log): void {
                Db::afterCommit(static function () use (&$log): void {
                    $log[] = 'never';
                });
                Db::transaction(static function () use (&$log): void {
                    Db::afterCommit(static function () use (&$log): void {
                        $log[] = 'never either';
                    });
                });
                throw new RuntimeException('outer abort');
            });
        } catch (RuntimeException) {
        }
        Assert::same([], $log, 'an outer rollback drops everything, released savepoints included');
        Db::afterCommit(static function () use (&$log): void {
            $log[] = 'later';
        });
        Assert::same(['later'], $log, 'and nothing is left over for the next transaction');

        // A retried transaction (lock error) runs its callbacks once, from the attempt that committed
        $log = [];
        $try = 0;
        Db::transaction(static function () use (&$log, &$try): void {
            $try++;
            Db::afterCommit(static function () use (&$log, $try): void {
                $log[] = "attempt {$try}";
            });
            if ($try === 1) {
                throw new \PDOException('database is locked');
            }
        });
        Assert::same(['attempt 2'], $log);

        // A failing callback: the others still run, the commit stands, the error reaches the caller
        Db::statement('CREATE TABLE notes (id INTEGER PRIMARY KEY AUTOINCREMENT, body TEXT)');
        $log = [];
        Assert::throws(static function () use (&$log): void {
            Db::transaction(static function () use (&$log): void {
                Db::table('notes')->insert(['body' => 'kept']);
                Db::afterCommit(static fn () => throw new RuntimeException('mail down'));
                Db::afterCommit(static function () use (&$log): void {
                    $log[] = 'second';
                });
            });
        }, 'mail down');
        Assert::same(['second'], $log);
        Assert::same(1, Db::table('notes')->count(), 'the transaction committed');
    }

    /** Live: a write that rolls back notifies nobody; one that commits notifies right after the COMMIT */
    private function testRolledBackWritesNotifyNobody(): void
    {
        $this->freshDb();
        Live::reset();
        Db::statement('CREATE TABLE orders (id INTEGER PRIMARY KEY AUTOINCREMENT, status TEXT)');
        Db::statement('CREATE TABLE notes (id INTEGER PRIMARY KEY AUTOINCREMENT, body TEXT)');
        Live::watch('orders');
        Live::watch('notes');
        $transport = new Feedback3Transport();
        Live::useTransport($transport);

        try {
            Db::transaction(static function (): void {
                Db::table('orders')->insert(['status' => 'x']);
                throw new RuntimeException('abort');
            });
        } catch (RuntimeException) {
        }
        Live::flushDeferred();
        Db::table('notes')->insert(['body' => 'later write']); // a later notification used to send what was held
        Assert::same(['notes'], array_column($transport->published, 'channel'), 'the rolled-back write notified nobody');

        $transport->published = [];
        Db::transaction(static function (): void {
            Db::table('orders')->insert(['status' => 'kept']);
            try {
                Db::transaction(static function (): void {
                    Db::table('notes')->insert(['body' => 'undone']);
                    throw new RuntimeException('inner abort');
                });
            } catch (RuntimeException) {
            }
        });
        Assert::same(['orders'], array_column($transport->published, 'channel'), 'sent right after the commit, without the rolled-back savepoint');

        // A transaction begun on the PDO directly: Lyn can't see how it ends, so it holds until it is over
        $transport->published = [];
        Db::pdo()->beginTransaction();
        Db::table('orders')->insert(['status' => 'manual']);
        Assert::same([], $transport->published, 'held while the transaction is open');
        Db::pdo()->commit();
        Live::flushDeferred();
        Assert::same(['orders'], array_column($transport->published, 'channel'));
        Live::reset();
    }

    private function testLiveGuardNeedsExactTrue(): void
    {
        Live::reset();
        Live::channel('truthy-array', static fn (?array $u) => $u, watch: false);
        Live::channel('truthy-int', static fn () => 1, watch: false);
        Live::channel('real-true', static fn (): bool => true, watch: false);
        Assert::true(!Live::canSubscribe('truthy-array', ['id' => 1]), 'a guard returning the user array does not allow');
        Assert::true(!Live::canSubscribe('truthy-int', ['id' => 1]), 'a guard returning 1 does not allow');
        Assert::true(Live::canSubscribe('real-true', null));
        Live::reset();
    }

    // ---- #26: Redis replies after a timeout ----

    private function testRedisClosesSocketAfterTimeout(): void
    {
        // A scripted server: the first connection answers its first command too late; a new connection answers
        // at once. A client that kept the first socket would read the late reply as the answer to command two.
        $script = <<<'PHP'
<?php
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
echo stream_socket_get_name($server, false), "\n";
fflush(STDOUT);
$first = stream_socket_accept($server, 5);
fgets($first); fgets($first); fgets($first);          // *1 / $4 / PING
usleep(400000);
fwrite($first, "+LATE\r\n");
stream_set_blocking($server, true);
$second = @stream_socket_accept($server, 2);
if ($second) {
    fgets($second); fgets($second); fgets($second);
    fwrite($second, "+FRESH\r\n");
} else {
    fgets($first); fgets($first); fgets($first);      // the client stayed on the first socket
    fwrite($first, "+WRONG\r\n");
}
usleep(200000);
PHP;
        $file = sys_get_temp_dir() . '/lyn_f3_redis_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($file, $script);
        $proc = proc_open([Assert::php(), $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        Assert::true(is_resource($proc), 'fake redis server started');
        try {
            $addr = trim((string) fgets($pipes[1]));
            Assert::true(str_contains($addr, ':'), 'fake redis server reported its port');
            $redis = new RedisTransport('redis://' . $addr, timeout: 0.15);
            Assert::throws(static fn () => $redis->cmd(['PING']), 'timed out');
            usleep(450000); // the late reply has now arrived on the first socket
            Assert::same('FRESH', $redis->cmd(['PING']), 'the next command reconnects instead of reading the stale reply');
            $redis->close();
        } finally {
            foreach ($pipes as $p) {
                fclose($p);
            }
            $status = proc_get_status($proc);
            if ($status['running']) {
                proc_terminate($proc);
            }
            proc_close($proc);
            @unlink($file);
        }
    }

    // ---- #26: Mercure ids under FPM ----

    private function testMercureIdsAcrossProcesses(): void
    {
        $sent = [];
        $sender = static function (string $url, array $headers, string $body) use (&$sent): array {
            parse_str($body, $form);
            $sent[] = $form;
            return ['status' => 200, 'body' => 'ok'];
        };
        // Two FPM requests: each builds its own transport, as each request does
        $a = new MercureTransport('https://hub.test/.well-known/mercure', 'k', httpSender: $sender);
        $b = new MercureTransport('https://hub.test/.well-known/mercure', 'k', httpSender: $sender);
        $idA = $a->publish('orders', 'change', ['n' => 1]);
        $cursorBefore = $b->latestCursor();
        $idB = $b->publish('orders', 'change', ['n' => 2]);
        Assert::true($idA > 1_000_000 && $idB > 1_000_000, 'ids no longer restart at 1 in every request');
        Assert::true($idB > $cursorBefore, 'a later publish anywhere is past a cursor taken before it');
        Assert::true($sent[0]['id'] !== $sent[1]['id'], 'the hub gets a distinct id per update, so Last-Event-ID resumes correctly');
    }

    // ---- #26: cron ----

    private function testCronDayOfMonthOrDayOfWeek(): void
    {
        $c = new CronExpression('0 0 1 * 1'); // the 1st of the month OR any Monday (Vixie cron)
        Assert::true($c->isDue(new DateTimeImmutable('2026-12-07 00:00:00')), 'a Monday that is not the 1st');
        Assert::true($c->isDue(new DateTimeImmutable('2026-12-01 00:00:00')), 'a 1st that is a Tuesday');
        Assert::true(!$c->isDue(new DateTimeImmutable('2026-12-02 00:00:00')));
        Assert::same('2026-12-07', $c->nextRunDate(new DateTimeImmutable('2026-12-01 00:00:00'))->format('Y-m-d'));

        // With either field starting with *, the two are still ANDed
        $c2 = new CronExpression('0 0 */2 * 1');
        Assert::true(!$c2->isDue(new DateTimeImmutable('2026-12-14 00:00:00')), 'Monday the 14th: even day, no');
        Assert::true($c2->isDue(new DateTimeImmutable('2026-12-07 00:00:00')), 'Monday the 7th: odd day, yes');
    }

    private function testCronDaylightSaving(): void
    {
        $ny = new DateTimeZone('America/New_York');
        $runs = static function (string $expr, string $fromUtc, int $minutes) use ($ny): array {
            $cron = new CronExpression($expr);
            $out = [];
            $start = new DateTimeImmutable($fromUtc);
            for ($i = 0; $i < $minutes; $i++) {
                $at = $start->modify("+{$i} minutes")->setTimezone($ny);
                if ($cron->isDue($at)) {
                    $out[] = $at->format('H:i T');
                }
            }
            return $out;
        };
        // 2026-11-01: 01:00-01:59 happens twice in New York
        Assert::same(['01:30 EDT'], $runs('30 1 * * *', '2026-11-01 04:00:00 UTC', 240), 'fall back: a 01:30 job runs once');
        Assert::same(['00:00 EDT', '01:00 EDT', '01:00 EST', '02:00 EST'], $runs('0 * * * *', '2026-11-01 04:00:00 UTC', 240),
            'an hourly job runs every real hour');
        // 2026-03-08: 02:00-02:59 doesn't exist in New York
        Assert::same(['03:00 EDT'], $runs('30 2 * * *', '2026-03-08 05:00:00 UTC', 240), 'spring forward: a 02:30 job runs at 03:00');
        Assert::same(['03:15 EDT'], $runs('15 3 * * *', '2026-03-08 05:00:00 UTC', 240), 'a job after the gap is unaffected');

        // Through Task::timezone(), as the scheduler uses it
        Schedule::reset();
        $task = Schedule::call(static fn () => null, 'dst')->dailyAt('01:30')->timezone('America/New_York');
        Assert::true($task->isDue(new DateTimeImmutable('2026-11-01 05:30:00 UTC')), 'first 01:30');
        Assert::true(!$task->isDue(new DateTimeImmutable('2026-11-01 06:30:00 UTC')), 'repeated 01:30');
        Schedule::reset();
    }

    // ---- #26: schedule overlap locks ----

    private function testScheduleLocksUseFlock(): void
    {
        $dir = sys_get_temp_dir() . '/lyn_f3_locks_' . bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);
        Schedule::reset();
        $ran = 0;
        Schedule::call(static function () use (&$ran): void {
            $ran++;
        }, 'locked-task')->everyMinute()->withoutOverlapping(60);
        $at = new DateTimeImmutable('2026-12-16 10:00:00 UTC');
        $lockFile = $dir . '/' . sha1('locked-task') . '.lock';
        try {
            // A lock file left by a crashed run (old format: an expiry far in the future) no longer blocks
            file_put_contents($lockFile, (string) (time() + 86400));
            Assert::same('ran', Schedule::runDue($at, $dir)[0]['status'] ?? null, 'a lock nobody holds does not block');

            // A run in progress elsewhere holds the flock: skipped
            $held = fopen($lockFile, 'c+b');
            Assert::true($held !== false && flock($held, LOCK_EX | LOCK_NB));
            Assert::same('skipped_lock', Schedule::runDue($at, $dir)[0]['status'] ?? null);
            flock($held, LOCK_UN);
            fclose($held);

            Assert::same('ran', Schedule::runDue($at, $dir)[0]['status'] ?? null, 'released when that run ends');
            Assert::same(2, $ran);
            Assert::true(is_file($lockFile), 'the lock file stays, so two processes never lock different files');

            // A lock directory that can't be used is reported, not silently skipped every minute
            $blocked = $dir . '/not-a-dir';
            file_put_contents($blocked, '');
            Assert::same('failed', Schedule::runDue($at, $blocked)[0]['status'] ?? null);
        } finally {
            Schedule::reset();
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    private function freshDb(): void
    {
        Queue::reset();
        Db::reset();
        Db::connect('sqlite::memory:');
    }
}

/**
 * A PDO that reports another driver's name and records every statement. Statements don't run: SELECTs return
 * the rows in $responses for the first pattern matching the SQL (none otherwise), everything else does nothing.
 */
final class Feedback3FakePdo extends PDO
{
    /** @var list<string> */
    public array $log = [];

    /** @var array<string, list<array<string, mixed>>> pattern => rows */
    public array $responses = [];

    /** A pattern: the next statement matching it fails as a unique-constraint violation */
    public ?string $failNext = null;

    public function __construct(private readonly string $fakeDriver)
    {
        parent::__construct('sqlite::memory:');
        parent::setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function getAttribute(int $attribute): mixed
    {
        return $attribute === PDO::ATTR_DRIVER_NAME ? $this->fakeDriver : parent::getAttribute($attribute);
    }

    public function exec(string $statement): int|false
    {
        $this->log[] = $statement;
        return 0;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->log[] = $query;
        if ($this->failNext !== null && preg_match($this->failNext, $query) === 1) {
            $this->failNext = null;
            // Fails on execute with SQLSTATE 23000, like a duplicate key
            parent::exec('CREATE TEMP TABLE IF NOT EXISTS f3_dupe (k INTEGER PRIMARY KEY)');
            parent::exec('INSERT OR IGNORE INTO f3_dupe (k) VALUES (1)');
            return parent::prepare('INSERT INTO f3_dupe (k) VALUES (1' . str_repeat(' + coalesce(0 * ?, 0)', substr_count($query, '?')) . ')');
        }
        $rows = [];
        if (str_starts_with(ltrim($query), 'SELECT') || str_starts_with(ltrim($query), 'SHOW')) {
            foreach ($this->responses as $pattern => $canned) {
                if (preg_match($pattern, $query) === 1) {
                    $rows = $canned;
                    break;
                }
            }
        }
        // Keep the statement's placeholders so execute() accepts the same bindings
        $params = str_repeat(' AND (? IS NULL OR 1)', substr_count($query, '?'));
        if ($rows === []) {
            return parent::prepare('SELECT 1 WHERE 0' . $params);
        }
        $selects = [];
        foreach ($rows as $row) {
            $cols = [];
            foreach ($row as $k => $v) {
                $cols[] = ($v === null ? 'NULL' : (is_int($v) ? (string) $v : $this->quote((string) $v))) . ' AS "' . $k . '"';
            }
            $selects[] = 'SELECT ' . implode(', ', $cols);
        }
        return parent::prepare('SELECT * FROM (' . implode(' UNION ALL ', $selects) . ') WHERE 1' . $params);
    }
}

/** A live transport that records what it is asked to publish, or fails like an unreachable Redis. */
final class Feedback3Transport implements TransportInterface
{
    /** @var list<array{channel: string, event: string}> */
    public array $published = [];

    public function __construct(private readonly bool $fail = false)
    {
    }

    public function publish(string $channel, string $event, mixed $payload = null, ?int $now = null): int
    {
        if ($this->fail) {
            throw new RuntimeException('redis down');
        }
        $this->published[] = ['channel' => $channel, 'event' => $event];
        return count($this->published);
    }

    public function latestCursor(): int
    {
        return count($this->published);
    }

    public function since(array $channels, int $afterId = 0, int $limit = 50): array
    {
        return ['cursor' => $afterId, 'events' => []];
    }

    public function hubConnectionFor(array $channels, int $ttlSeconds = 300): ?array
    {
        return null;
    }

    public function prune(int $olderThanSeconds = 3600, ?int $now = null): int
    {
        return 0;
    }
}
