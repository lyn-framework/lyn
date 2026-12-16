<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Db\Db;
use PDO;
use RuntimeException;
use Throwable;

/**
 * The database the tests run on: a real PostgreSQL or MySQL/MariaDB server when LYN_TEST_DB_DSN is set, else
 * SQLite.
 *
 *     LYN_TEST_DB_DSN='pgsql:host=127.0.0.1;port=5432;dbname=lyn_test' LYN_TEST_DB_USER=postgres \
 *         LYN_TEST_DB_PASSWORD=secret php tests/run.php DatabaseDrivers
 *     LYN_TEST_DB_DSN='mysql:host=127.0.0.1;port=3306;dbname=lyn_test' LYN_TEST_DB_USER=root php tests/run.php Queue
 *
 * Every open() gets an empty namespace of its own, dropped again by close(), so runs never see each other's
 * tables and a failed run leaves nothing behind in the database named by the DSN: on PostgreSQL a new schema
 * (the DSN's search_path points at it), on MySQL a new database (the user needs CREATE and DROP on it). With
 * SQLite it is an in-memory database, or a temp file when the test needs one.
 */
final class TestDb
{
    /** @var array<string, array{kind: string, name: string}> connection name => what close() drops */
    private static array $opened = [];

    private static bool $closeOnShutdown = false;

    /** True when LYN_TEST_DB_DSN names a server to test against. */
    public static function configured(): bool
    {
        $dsn = getenv('LYN_TEST_DB_DSN');
        return is_string($dsn) && trim($dsn) !== '';
    }

    /** The driver the tests run on: pgsql, mysql or sqlite. */
    public static function driver(): string
    {
        if (!self::configured()) {
            return 'sqlite';
        }
        return strtolower(strstr(self::baseDsn(), ':', true) ?: '');
    }

    /** A short description of where the tests run, for skip and progress lines. */
    public static function describe(): string
    {
        return self::configured() ? self::driver() . ' (' . preg_replace('/(password|pwd)=[^;]*/i', '$1=***', self::baseDsn()) . ')' : 'sqlite';
    }

    /**
     * Connects $name (Db::connect) to a new, empty namespace on the test database and returns the DSN it used,
     * which a child process can connect to as well. $sqliteFile: on SQLite, a temp file (in WAL mode) rather
     * than an in-memory database, for tests that need a second connection or process.
     */
    public static function open(string $name = 'default', bool $sqliteFile = false): string
    {
        self::close($name);
        if (!self::$closeOnShutdown) {
            // A test that fails before its own close() still leaves nothing behind
            self::$closeOnShutdown = true;
            register_shutdown_function(static fn () => self::close());
        }
        if (!self::configured()) {
            if (!$sqliteFile) {
                Db::connect('sqlite::memory:', name: $name);
                return 'sqlite::memory:';
            }
            $file = sys_get_temp_dir() . '/lyn_testdb_' . bin2hex(random_bytes(4)) . '.sqlite';
            Db::connect('sqlite:' . $file, name: $name, wal: true);
            self::$opened[$name] = ['kind' => 'file', 'name' => $file];
            return 'sqlite:' . $file;
        }

        $namespace = 'lyn_t_' . getmypid() . '_' . bin2hex(random_bytes(3));
        $driver = self::driver();
        $admin = self::admin();
        if ($driver === 'pgsql') {
            $admin->exec('CREATE SCHEMA "' . $namespace . '"');
            // libpq reads options from the DSN: every connection made with it starts in the new schema
            $dsn = rtrim(self::baseDsn(), ';') . ";options='--search_path={$namespace}'";
            self::$opened[$name] = ['kind' => 'schema', 'name' => $namespace];
        } elseif ($driver === 'mysql') {
            $admin->exec('CREATE DATABASE `' . $namespace . '` CHARACTER SET utf8mb4');
            $base = self::baseDsn();
            $dsn = preg_match('/dbname=[^;]*/i', $base) === 1
                ? (string) preg_replace('/dbname=[^;]*/i', 'dbname=' . $namespace, $base)
                : rtrim($base, ';') . ';dbname=' . $namespace;
            self::$opened[$name] = ['kind' => 'database', 'name' => $namespace];
        } else {
            throw new RuntimeException("LYN_TEST_DB_DSN: unsupported driver '{$driver}' (use pgsql or mysql)");
        }

        Db::connect($dsn, self::user(), self::password(), name: $name);
        return $dsn;
    }

    /** Disconnects $name, or every connection open() made, and drops what open() created for it. */
    public static function close(?string $name = null): void
    {
        $names = $name === null ? array_keys(self::$opened) : [$name];
        foreach ($names as $n) {
            if (!isset(self::$opened[$n])) {
                continue;
            }
            $what = self::$opened[$n];
            unset(self::$opened[$n]);
            // Closed first: MySQL's DROP DATABASE waits for an open transaction's metadata locks
            Db::disconnect($n);
            try {
                match ($what['kind']) {
                    'file' => array_map(static fn (string $f): bool => @unlink($f), [$what['name'], $what['name'] . '-wal', $what['name'] . '-shm']),
                    'schema' => self::admin()->exec('DROP SCHEMA IF EXISTS "' . $what['name'] . '" CASCADE'),
                    'database' => self::admin()->exec('DROP DATABASE IF EXISTS `' . $what['name'] . '`'),
                    default => null,
                };
            } catch (Throwable $e) {
                fwrite(STDERR, "[TestDb] could not drop {$what['kind']} {$what['name']}: {$e->getMessage()}\n");
            }
        }
    }

    /** A second connection to the namespace $name was opened on (for tests of concurrent sessions). */
    public static function connectAlso(string $dsn, string $name): void
    {
        if (str_starts_with($dsn, 'sqlite:')) {
            Db::connect($dsn, name: $name);
            return;
        }
        Db::connect($dsn, self::user(), self::password(), name: $name);
    }

    private static ?PDO $admin = null;

    /** A connection of its own (not in Db) to the DSN's database, which creates and drops the namespaces. */
    private static function admin(): PDO
    {
        if (self::$admin === null) {
            self::$admin = new PDO(self::baseDsn(), self::user(), self::password(), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        }
        return self::$admin;
    }

    private static function baseDsn(): string
    {
        return trim((string) getenv('LYN_TEST_DB_DSN'));
    }

    private static function user(): ?string
    {
        $user = getenv('LYN_TEST_DB_USER');
        return is_string($user) && $user !== '' ? $user : null;
    }

    private static function password(): ?string
    {
        $password = getenv('LYN_TEST_DB_PASSWORD');
        return is_string($password) ? $password : null;
    }
}
