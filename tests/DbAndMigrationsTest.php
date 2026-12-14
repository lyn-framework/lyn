<?php

declare(strict_types=1);

namespace Lyn\Tests;

use InvalidArgumentException;
use Lyn\Db\Db;
use Lyn\Db\Migrator;
use Lyn\Db\Query;
use Lyn\Db\Schema;
use Lyn\Db\Table;
use RuntimeException;

final class DbAndMigrationsTest
{
    public function run(): void
    {
        Db::reset();
        Db::connect('sqlite::memory:');
        Db::enableQueryLog(true);

        // 1. Schema creation & introspection
        Schema::create('users', static function (Table $t): void {
            $t->id();
            $t->string('name');
            $t->string('email')->unique();
            $t->integer('score')->default(0);
            $t->string('bio')->nullable();
            $t->timestamps();
        });
        Assert::true(Schema::hasTable('users'), 'users table exists');
        Assert::true(in_array('users', Schema::tables(), true), 'tables() includes users');
        $cols = Schema::columns('users');
        Assert::true(count($cols) >= 6, 'columns() returns table columns');

        // 2. Insert, batch insert, find, first, value, pluck
        $id1 = Db::table('users')->insertGetId(['name' => 'Alice', 'email' => 'alice@example.com', 'score' => 10]);
        Assert::same('1', $id1, 'insertGetId returns 1');
        Db::table('users')->insert([
            ['name' => 'Bob', 'email' => 'bob@example.com', 'score' => 25],
            ['name' => 'Carol', 'email' => 'carol@example.com', 'score' => 50],
        ]);
        Assert::same(3, db('users')->count(), 'db() helper count');
        Assert::same('Bob', db('users')->find(2)['name'] ?? null, 'find by id');
        Assert::same('carol@example.com', db('users')->where('name', 'Carol')->value('email'), 'value()');
        Assert::same(['Alice', 'Bob', 'Carol'], db('users')->orderBy('id', 'ASC')->pluck('name'), 'pluck()');

        // 3. Edge cases: empty whereIn / whereNotIn, nested where groups, whereNull
        Assert::same([], db('users')->whereIn('id', [])->get(), 'whereIn([]) safely returns empty');
        Assert::same(3, db('users')->whereNotIn('id', [])->count(), 'whereNotIn([]) matches all');
        Assert::same(3, db('users')->whereNull('bio')->count(), 'whereNull matches all');

        $grouped = db('users')
            ->where('score', '>=', 10)
            ->where(static fn (Query $q): Query => $q->where('name', 'Alice')->orWhere('name', 'Carol'))
            ->orderBy('id', 'ASC')
            ->pluck('name');
        Assert::same(['Alice', 'Carol'], $grouped, 'nested where(fn) group');

        // 4. Update, increment, decrement, upsert, paginate clamping
        db('users')->where('id', 1)->increment('score', 5);
        Assert::same(15, (int) db('users')->where('id', 1)->value('score'), 'increment');
        db('users')->where('id', 1)->decrement('score', 3);
        Assert::same(12, (int) db('users')->where('id', 1)->value('score'), 'decrement');

        db('users')->upsert(['name' => 'Alice Updated', 'email' => 'alice@example.com', 'score' => 99], ['email']);
        Assert::same(99, (int) db('users')->where('email', 'alice@example.com')->value('score'), 'upsert updates existing');

        $page = db('users')->orderBy('id', 'ASC')->paginate(2, 0); // page 0 clamped to 1
        Assert::same(1, $page['page'], 'paginate clamps page >= 1');
        Assert::same(2, count($page['items']), 'paginate page size');
        Assert::same(3, $page['total'], 'paginate total');
        Assert::true($page['hasMore'], 'paginate hasMore');

        // 5. SQL injection hardening on identifiers & operators
        foreach (['users; DROP TABLE users', 'id ASC; --', '1=1', 'a.b.c'] as $badIdent) {
            $rejected = false;
            try {
                Db::quoteIdentifier($badIdent);
            } catch (InvalidArgumentException) {
                $rejected = true;
            }
            Assert::true($rejected, "Rejected malicious identifier: {$badIdent}");
        }
        $badOp = false;
        try {
            db('users')->where('id', '= 1 OR 1=1 --', 1);
        } catch (InvalidArgumentException) {
            $badOp = true;
        }
        Assert::true($badOp, 'Rejected malicious operator');

        // 6. Nested SAVEPOINT transactions
        Db::transaction(static function (): void {
            db('users')->insert(['name' => 'Outer', 'email' => 'outer@example.com', 'score' => 1]);
            try {
                Db::transaction(static function (): void {
                    db('users')->insert(['name' => 'Inner', 'email' => 'inner@example.com', 'score' => 1]);
                    throw new RuntimeException('boom');
                });
            } catch (RuntimeException) {
                // Inner rolled back to savepoint, outer continues!
            }
        });
        Assert::true(db('users')->where('email', 'outer@example.com')->exists(), 'outer tx committed');
        Assert::same(false, db('users')->where('email', 'inner@example.com')->exists(), 'inner savepoint rolled back');

        // 7. Query log recorded queries
        Assert::true(count(Db::queryLog()) > 5, 'query log captures queries');

        // 8. Migrator: PHP + SQL migrations, batches, rollback, status
        $migDir = sys_get_temp_dir() . '/lyn_mig_' . bin2hex(random_bytes(4));
        mkdir($migDir, 0775, true);
        file_put_contents($migDir . '/001_create_posts.php', <<<'PHP'
<?php
use Lyn\Db\Schema;
use Lyn\Db\Table;
return [
    'up' => static function (): void {
        Schema::create('posts', static function (Table $t): void {
            $t->id();
            $t->string('title');
        });
    },
    'down' => static function (): void {
        Schema::dropIfExists('posts');
    },
];
PHP);
        file_put_contents($migDir . '/002_create_tags.sql', "CREATE TABLE tags (id INTEGER PRIMARY KEY, name TEXT);\n-- down\nDROP TABLE IF EXISTS tags;\n");

        try {
            $migrator = new Migrator($migDir);
            $applied = $migrator->migrate();
            Assert::same(['001_create_posts.php', '002_create_tags.sql'], $applied, 'migrator runs both php and sql');
            Assert::true(Schema::hasTable('posts'), 'posts created');
            Assert::true(Schema::hasTable('tags'), 'tags created');
            Assert::same([], $migrator->migrate(), 'second migrate is idempotent');

            $status = $migrator->status();
            Assert::same('ran', $status[0]['status'], 'status shows ran');
            Assert::same(1, $status[0]['batch'], 'batch 1');

            $rolled = $migrator->rollback(1);
            Assert::same(['002_create_tags.sql', '001_create_posts.php'], $rolled, 'rollback runs in reverse order');
            Assert::same(false, Schema::hasTable('tags'), 'tags dropped');
            Assert::same(false, Schema::hasTable('posts'), 'posts dropped');

            // 6. Lazy Db::register() + opt-in WAL & Db::enableWal()
            $dbFile = sys_get_temp_dir() . '/lyn_lazy_' . bin2hex(random_bytes(4)) . '.sqlite';
            try {
                Db::reset();
                Db::register('sqlite:' . $dbFile);
                Assert::true(Db::hasConnection(), 'register() marks connection available');
                Assert::same(false, Db::isConnected(), 'register() does not open PDO eagerly');
                Assert::same(false, is_file($dbFile), 'SQLite file not even created until first query');

                Db::enableWal();
                Assert::true(Db::isConnected(), 'first use opens PDO lazily');
                $mode = (string) Db::pdo()->query('PRAGMA journal_mode')->fetchColumn();
                Assert::same('wal', strtolower($mode), 'enableWal() persistently enables WAL');

                // Reconnecting without wal: true preserves persistent WAL mode without re-running PRAGMA journal_mode
                Db::disconnect();
                Db::connect('sqlite:' . $dbFile);
                $modeAfter = (string) Db::pdo()->query('PRAGMA journal_mode')->fetchColumn();
                Assert::same('wal', strtolower($modeAfter), 'WAL persists across connections without per-request PRAGMA');

                // Opt-in wal: true also works
                Db::disconnect();
                Db::connect('sqlite:' . $dbFile, wal: true);
                Assert::true(Db::isConnected());

                // Cross-driver dialect generation (sqlsrv, pgsql, mysql) via lazy Db::register()
                Db::register('sqlsrv:Server=127.0.0.1,1433;Database=app', 'sa', 'pw', name: 'ms');
                Db::register('pgsql:host=127.0.0.1;port=5432;dbname=app', 'pg', 'pw', name: 'pg');
                Db::register('mysql:host=127.0.0.1;port=3306;dbname=app', 'root', 'pw', name: 'my');

                Assert::same('sqlsrv', Db::driver('ms'));
                Assert::same('[users].[email]', Db::quoteIdentifier('users.email', 'ms'));
                Assert::same('"users"."email"', Db::quoteIdentifier('users.email', 'pg'));
                Assert::same('`users`.`email`', Db::quoteIdentifier('users.email', 'my'));

                // SQL Server DDL (IDENTITY, NVARCHAR, BIT, DATETIME2, IF OBJECT_ID, sys.indexes)
                $msTable = new Table('orders', 'ms');
                $msTable->id();
                $msTable->string('title', 120);
                $msTable->text('notes')->nullable();
                $msTable->boolean('paid')->default(false);
                $msTable->json('meta')->nullable();
                $msTable->timestamp('created_at')->defaultCurrent();
                $msTable->index('title');
                $msSqls = $msTable->toSql(ifNotExists: true);
                Assert::contains("IF OBJECT_ID(N'orders', N'U') IS NULL CREATE TABLE [orders]", $msSqls[0]);
                Assert::contains('[id] BIGINT IDENTITY(1,1) PRIMARY KEY', $msSqls[0]);
                Assert::contains('[title] NVARCHAR(120) NOT NULL', $msSqls[0]);
                Assert::contains('[paid] BIT NOT NULL DEFAULT 0', $msSqls[0]);
                Assert::contains('[meta] NVARCHAR(MAX)', $msSqls[0]);
                Assert::contains('[created_at] DATETIME2 NOT NULL DEFAULT CURRENT_TIMESTAMP', $msSqls[0]);
                Assert::contains('sys.indexes', $msSqls[1]);

                // SQL Server SELECT: TOP, OFFSET...FETCH NEXT, WITH (UPDLOCK, ROWLOCK)
                [$topSql] = Db::table('orders', 'ms')->limit(10)->toSql();
                Assert::same('SELECT TOP 10 * FROM [orders]', $topSql);

                [$pageSql, $pageBindings] = Db::table('orders', 'ms')
                    ->where('paid', 1)
                    ->orderBy('id', 'DESC')
                    ->limit(20)
                    ->offset(40)
                    ->lockForUpdate()
                    ->toSql();
                Assert::same('SELECT * FROM [orders] WITH (UPDLOCK, ROWLOCK) WHERE [paid] = ? ORDER BY [id] DESC OFFSET 40 ROWS FETCH NEXT 20 ROWS ONLY', $pageSql);
                Assert::same([1], $pageBindings);

                // PostgreSQL & MySQL DDL sanity checks
                $pgTable = new Table('orders', 'pg');
                $pgTable->id();
                $pgTable->json('meta');
                Assert::contains('"id" BIGSERIAL PRIMARY KEY', $pgTable->toSql()[0]);
                Assert::contains('"meta" JSONB NOT NULL', $pgTable->toSql()[0]);

                $myTable = new Table('orders', 'my');
                $myTable->id();
                $myTable->json('meta');
                Assert::contains('`id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY', $myTable->toSql()[0]);
                Assert::contains('`meta` JSON NOT NULL', $myTable->toSql()[0]);
            } finally {
                Db::reset();
                @unlink($dbFile);
                @unlink($dbFile . '-wal');
                @unlink($dbFile . '-shm');
            }
        } finally {
            @unlink($migDir . '/001_create_posts.php');
            @unlink($migDir . '/002_create_tags.sql');
            @rmdir($migDir);
            Db::reset();
        }
    }
}
