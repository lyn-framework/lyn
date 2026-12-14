<?php

declare(strict_types=1);

namespace Lyn\Db;

use Closure;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Zero-dependency PDO database manager with named connections, nested savepoint transactions,
 * and query logging for Lyn Studio and tests.
 *
 *     Db::connect('sqlite:' . __DIR__ . '/app.db');
 *     $users = Db::table('users')->where('active', 1)->orderBy('id', 'desc')->get();
 */
final class Db
{
    /** @var array<string, PDO> */
    private static array $connections = [];

    /** @var array<string, array{dsn: string, username: ?string, password: ?string, options: array<int, mixed>, wal: bool}> */
    private static array $configs = [];

    /** @var array<string, int> transaction nesting depth per connection */
    private static array $txDepth = [];

    /** @var array<string, string> driver name per connection */
    private static array $drivers = [];

    private static bool $logging = false;

    /** @var list<array{connection: string, sql: string, bindings: array<int|string, mixed>, durationMs: float, rows: int, time: float}> */
    private static array $queryLog = [];

    private static int $maxLogEntries = 500;

    /**
     * Registers a lazy database connection (default: 'default'). The PDO connection is not opened until
     * the first query executes, so non-DB endpoints (e.g. /api/ping or cached pages) pay zero DB overhead.
     *
     * @param array<int, mixed> $options
     */
    public static function register(
        string $dsn,
        ?string $username = null,
        ?string $password = null,
        array $options = [],
        string $name = 'default',
        bool $wal = false,
    ): void {
        unset(self::$connections[$name], self::$drivers[$name], self::$txDepth[$name]);
        self::$configs[$name] = [
            'dsn' => $dsn,
            'username' => $username,
            'password' => $password,
            'options' => $options,
            'wal' => $wal,
        ];
    }

    /**
     * Connects a PDO instance (or DSN string) under a connection name (default: 'default').
     *
     * For SQLite, `PRAGMA journal_mode = WAL` is persistent in the database file header and is therefore
     * opt-in (`$wal = true` or one-time via `Db::enableWal()` / `Migrator::migrate()`) to avoid per-request
     * lock overhead in PHP-FPM.
     *
     * @param array<int, mixed> $options
     */
    public static function connect(
        string|PDO $dsnOrPdo,
        ?string $username = null,
        ?string $password = null,
        array $options = [],
        string $name = 'default',
        bool $wal = false,
    ): PDO {
        unset(self::$configs[$name]);
        if ($dsnOrPdo instanceof PDO) {
            $pdo = $dsnOrPdo;
        } else {
            // Auto-create parent directory for file-based SQLite
            if (str_starts_with($dsnOrPdo, 'sqlite:')) {
                $path = substr($dsnOrPdo, 7);
                if ($path !== ':memory:' && $path !== '' && !str_starts_with($path, 'file:')) {
                    $dir = dirname($path);
                    if (!is_dir($dir)) {
                        @mkdir($dir, 0775, true);
                    }
                }
            }
            $defaults = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ];
            $pdo = new PDO($dsnOrPdo, $username, $password, $options + $defaults);
        }

        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $pragmas = 'PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 5000';
            if ($wal && ($dsnOrPdo instanceof PDO || !str_contains($dsnOrPdo, ':memory:'))) {
                $pragmas .= '; PRAGMA journal_mode = WAL';
            }
            @$pdo->exec($pragmas);
        }

        self::$connections[$name] = $pdo;
        self::$drivers[$name] = $driver;
        self::$txDepth[$name] = 0;
        return $pdo;
    }

    /**
     * Persistently enables SQLite WAL journal mode (call once during setup/migrations, not per request).
     */
    public static function enableWal(string $name = 'default'): void
    {
        if (self::driver($name) === 'sqlite') {
            @self::pdo($name)->exec('PRAGMA journal_mode = WAL');
        }
    }

    public static function hasConnection(string $name = 'default'): bool
    {
        return isset(self::$connections[$name]) || isset(self::$configs[$name]);
    }

    /** True only when the underlying PDO instance has actually been opened (false for lazy registered configs). */
    public static function isConnected(string $name = 'default'): bool
    {
        return isset(self::$connections[$name]);
    }

    public static function pdo(string $name = 'default'): PDO
    {
        if (!isset(self::$connections[$name])) {
            if (isset(self::$configs[$name])) {
                $cfg = self::$configs[$name];
                return self::connect($cfg['dsn'], $cfg['username'], $cfg['password'], $cfg['options'], $name, $cfg['wal']);
            }
            throw new RuntimeException("Database connection '{$name}' is not configured. Call Db::connect() or Db::register() first.");
        }
        return self::$connections[$name];
    }

    public static function driver(string $name = 'default'): string
    {
        if (!isset(self::$drivers[$name])) {
            if (isset(self::$configs[$name])) {
                $dsn = self::$configs[$name]['dsn'];
                $colon = strpos($dsn, ':');
                if ($colon !== false && $colon > 0) {
                    return strtolower(substr($dsn, 0, $colon));
                }
            }
            self::pdo($name);
        }
        return self::$drivers[$name];
    }

    public static function table(string $table, string $connection = 'default'): Query
    {
        return new Query($table, $connection);
    }

    /**
     * Executes a SELECT query and returns all rows as associative arrays.
     *
     * @param array<int|string, mixed> $bindings
     * @return list<array<string, mixed>>
     */
    public static function select(string $sql, array $bindings = [], string $connection = 'default'): array
    {
        $start = hrtime(true);
        $stmt = self::pdo($connection)->prepare($sql);
        $stmt->execute($bindings);
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        self::record($connection, $sql, $bindings, $start, count($rows));
        return $rows;
    }

    /**
     * Executes a SELECT query and returns the first row or null.
     *
     * @param array<int|string, mixed> $bindings
     * @return array<string, mixed>|null
     */
    public static function selectOne(string $sql, array $bindings = [], string $connection = 'default'): ?array
    {
        $rows = self::select($sql, $bindings, $connection);
        return $rows[0] ?? null;
    }

    /**
     * Executes an INSERT, UPDATE, DELETE, or DDL statement and returns affected row count.
     *
     * @param array<int|string, mixed> $bindings
     */
    public static function statement(string $sql, array $bindings = [], string $connection = 'default'): int
    {
        $start = hrtime(true);
        $stmt = self::pdo($connection)->prepare($sql);
        $stmt->execute($bindings);
        $count = $stmt->rowCount();
        self::record($connection, $sql, $bindings, $start, $count);
        return $count;
    }

    /**
     * Executes an INSERT and returns the last insert ID as string (or int if numeric).
     *
     * @param array<int|string, mixed> $bindings
     */
    public static function insert(string $sql, array $bindings = [], string $connection = 'default'): string
    {
        self::statement($sql, $bindings, $connection);
        return (string) self::pdo($connection)->lastInsertId();
    }

    /**
     * Runs a callback inside a database transaction, using SAVEPOINTs for nested calls.
     *
     * On SQLite, outer transactions default to `BEGIN IMMEDIATE` so concurrent same-ms writers
     * serialize cleanly via `busy_timeout` instead of hitting read-to-write lock-upgrade deadlocks.
     * Transient deadlock / SQLITE_BUSY errors on outer transactions are retried up to $attempts times
     * with exponential backoff + jitter.
     *
     * @template T
     * @param Closure(): T $callback
     * @return T
     */
    public static function transaction(
        Closure $callback,
        string $connection = 'default',
        int $attempts = 3,
        bool $immediate = true,
    ): mixed {
        $pdo = self::pdo($connection);
        $depth = self::$txDepth[$connection] ?? 0;
        $maxAttempts = $depth === 0 ? max(1, $attempts) : 1;
        $driver = self::driver($connection);

        for ($try = 1; $try <= $maxAttempts; $try++) {
            $usedManualBegin = false;
            if ($depth === 0) {
                if ($driver === 'sqlite' && $immediate) {
                    $pdo->exec('BEGIN IMMEDIATE');
                    $usedManualBegin = true;
                } else {
                    $pdo->beginTransaction();
                }
            } else {
                $pdo->exec($driver === 'sqlsrv' ? 'SAVE TRANSACTION lyn_sp_' . $depth : 'SAVEPOINT lyn_sp_' . $depth);
            }
            self::$txDepth[$connection] = $depth + 1;

            try {
                $result = $callback();
                self::$txDepth[$connection] = $depth;
                if ($depth === 0) {
                    if ($usedManualBegin) {
                        $pdo->exec('COMMIT');
                    } else {
                        $pdo->commit();
                    }
                } elseif ($driver !== 'sqlsrv') {
                    $pdo->exec('RELEASE SAVEPOINT lyn_sp_' . $depth);
                }
                return $result;
            } catch (Throwable $e) {
                self::$txDepth[$connection] = $depth;
                if ($depth === 0) {
                    if ($usedManualBegin) {
                        try {
                            $pdo->exec('ROLLBACK');
                        } catch (Throwable) {
                            // already rolled back by SQLite on certain errors
                        }
                    } elseif ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                } else {
                    $pdo->exec($driver === 'sqlsrv' ? 'ROLLBACK TRANSACTION lyn_sp_' . $depth : 'ROLLBACK TO SAVEPOINT lyn_sp_' . $depth);
                }

                if ($try < $maxAttempts && self::isRetryableLockError($e)) {
                    usleep((int) (min(250000, (10000 * (2 ** ($try - 1))) + random_int(1000, 10000))));
                    continue;
                }
                throw $e;
            }
        }

        throw new RuntimeException('Transaction failed after retries');
    }

    private static function isRetryableLockError(Throwable $e): bool
    {
        if (!$e instanceof \PDOException) {
            return false;
        }
        $state = (string) $e->getCode();
        $msg = strtolower($e->getMessage());
        return in_array($state, ['40001', '40P01', '1205'], true)
            || str_contains($msg, 'database is locked')
            || str_contains($msg, 'database table is locked')
            || str_contains($msg, 'deadlock found')
            || str_contains($msg, 'deadlock detected')
            || str_contains($msg, 'deadlock victim')
            || str_contains($msg, 'serialization failure');
    }

    /**
     * Quotes a validated SQL identifier (table or column name, optionally qualified with table.column).
     * Throws InvalidArgumentException on any suspicious characters to prevent SQL injection.
     */
    public static function quoteIdentifier(string $identifier, string $connection = 'default'): string
    {
        $identifier = trim($identifier);
        if ($identifier === '*') {
            return '*';
        }
        if (str_contains($identifier, '.')) {
            $parts = explode('.', $identifier);
            if (count($parts) !== 2) {
                throw new InvalidArgumentException("Invalid SQL identifier: '{$identifier}'");
            }
            return self::quoteSingle($parts[0], $connection)
                . '.'
                . ($parts[1] === '*' ? '*' : self::quoteSingle($parts[1], $connection));
        }
        return self::quoteSingle($identifier, $connection);
    }

    private static function quoteSingle(string $part, string $connection): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $part)) {
            throw new InvalidArgumentException("Invalid SQL identifier: '{$part}'");
        }
        $driver = self::$drivers[$connection] ?? (self::hasConnection($connection) ? self::driver($connection) : 'sqlite');
        return match ($driver) {
            'mysql' => "`{$part}`",
            'sqlsrv' => "[{$part}]",
            default => "\"{$part}\"",
        };
    }

    public static function enableQueryLog(bool $enabled = true): void
    {
        self::$logging = $enabled;
    }

    public static function isQueryLogEnabled(): bool
    {
        return self::$logging;
    }

    /**
     * @return list<array{connection: string, sql: string, bindings: array<int|string, mixed>, durationMs: float, rows: int, time: float}>
     */
    public static function queryLog(): array
    {
        return self::$queryLog;
    }

    public static function flushQueryLog(): void
    {
        self::$queryLog = [];
    }

    public static function disconnect(?string $name = null): void
    {
        if ($name === null) {
            self::$connections = [];
            self::$configs = [];
            self::$drivers = [];
            self::$txDepth = [];
        } else {
            unset(self::$connections[$name], self::$configs[$name], self::$drivers[$name], self::$txDepth[$name]);
        }
    }

    public static function reset(): void
    {
        self::disconnect();
        self::$logging = false;
        self::$queryLog = [];
    }

    /** @param array<int|string, mixed> $bindings */
    private static function record(string $connection, string $sql, array $bindings, int $startNs, int $rows): void
    {
        if (!self::$logging) {
            return;
        }
        $entry = [
            'connection' => $connection,
            'sql' => $sql,
            'bindings' => $bindings,
            'durationMs' => round((hrtime(true) - $startNs) / 1e6, 3),
            'rows' => $rows,
            'time' => microtime(true),
        ];
        self::$queryLog[] = $entry;
        if (count(self::$queryLog) > self::$maxLogEntries) {
            array_shift(self::$queryLog);
        }
    }
}
