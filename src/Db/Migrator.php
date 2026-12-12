<?php

declare(strict_types=1);

namespace Lyn\Db;

use RuntimeException;

/**
 * Versioned database migration runner with batch tracking and rollback support.
 *
 * Migration files live in a directory (e.g. `database/migrations/`):
 *  - `.php` files returning `['up' => fn() => ..., 'down' => fn() => ...]` or an object with `up()` / `down()`
 *  - `.sql` files executed directly on migrate (optional `-- down` marker splits up/down SQL)
 */
final class Migrator
{
    public const TABLE = '_lyn_migrations';

    public function __construct(
        private readonly string $directory,
        private readonly string $connection = 'default',
    ) {
    }

    /** Ensures the migrations tracking table exists (and persistently enables SQLite WAL mode once). */
    public function ensureTable(): void
    {
        Db::enableWal($this->connection);
        Schema::create(self::TABLE, static function (Table $t): void {
            $t->id();
            $t->string('migration')->unique();
            $t->integer('batch');
            $t->timestamp('ran_at')->defaultCurrent();
        }, ifNotExists: true, connection: $this->connection);
    }

    /**
     * Runs all pending migrations in alphabetical order.
     *
     * @return list<string> migration names that ran
     */
    public function migrate(): array
    {
        $this->ensureTable();
        $ran = $this->ranMap();
        $files = $this->files();
        $pending = array_values(array_filter($files, static fn (string $name): bool => !isset($ran[$name])));
        if ($pending === []) {
            return [];
        }

        $nextBatch = $this->lastBatch() + 1;
        $applied = [];

        foreach ($pending as $name) {
            $path = $this->safePath($name);
            $this->runFile($path, 'up');
            Db::table(self::TABLE, $this->connection)->insert([
                'migration' => $name,
                'batch' => $nextBatch,
            ]);
            $applied[] = $name;
        }

        return $applied;
    }

    /**
     * Rolls back the last $steps batches (default 1) in reverse order.
     *
     * @return list<string> migration names that were rolled back
     */
    public function rollback(int $steps = 1): array
    {
        $this->ensureTable();
        $steps = max(1, $steps);
        $lastBatch = $this->lastBatch();
        if ($lastBatch === 0) {
            return [];
        }

        $minBatch = max(1, $lastBatch - $steps + 1);
        $rows = Db::table(self::TABLE, $this->connection)
            ->where('batch', '>=', $minBatch)
            ->orderBy('batch', 'DESC')
            ->orderBy('id', 'DESC')
            ->get();

        $rolledBack = [];
        foreach ($rows as $row) {
            $name = (string) $row['migration'];
            $path = $this->safePath($name);
            if (is_file($path)) {
                $this->runFile($path, 'down');
            }
            Db::table(self::TABLE, $this->connection)->where('id', $row['id'])->delete();
            $rolledBack[] = $name;
        }

        return $rolledBack;
    }

    /**
     * Returns status of all discovered and previously-run migrations.
     *
     * @return list<array{migration: string, status: string, batch: ?int, ran_at: ?string}>
     */
    public function status(): array
    {
        $this->ensureTable();
        $ran = $this->ranMap();
        $all = array_unique(array_merge($this->files(), array_keys($ran)));
        sort($all);

        $out = [];
        foreach ($all as $name) {
            $info = $ran[$name] ?? null;
            $out[] = [
                'migration' => $name,
                'status' => $info !== null ? 'ran' : 'pending',
                'batch' => $info !== null ? (int) $info['batch'] : null,
                'ran_at' => $info !== null ? (string) $info['ran_at'] : null,
            ];
        }
        return $out;
    }

    /** @return list<string> */
    private function files(): array
    {
        if (!is_dir($this->directory)) {
            return [];
        }
        $entries = scandir($this->directory) ?: [];
        $files = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if ((str_ends_with($entry, '.php') || str_ends_with($entry, '.sql'))
                && is_file($this->directory . DIRECTORY_SEPARATOR . $entry)) {
                $files[] = $entry;
            }
        }
        sort($files);
        return $files;
    }

    /** @return array<string, array<string, mixed>> */
    private function ranMap(): array
    {
        $rows = Db::table(self::TABLE, $this->connection)->orderBy('id', 'ASC')->get();
        $map = [];
        foreach ($rows as $r) {
            $map[(string) $r['migration']] = $r;
        }
        return $map;
    }

    private function lastBatch(): int
    {
        $row = Db::selectOne(
            'SELECT MAX(' . Db::quoteIdentifier('batch', $this->connection) . ') AS max_batch FROM ' . Db::quoteIdentifier(self::TABLE, $this->connection),
            [],
            $this->connection,
        );
        return (int) ($row['max_batch'] ?? 0);
    }

    private function safePath(string $name): string
    {
        if (str_contains($name, '/') || str_contains($name, '\\') || str_contains($name, '..')) {
            throw new RuntimeException("Invalid migration filename: '{$name}'");
        }
        return rtrim($this->directory, '/\\') . DIRECTORY_SEPARATOR . $name;
    }

    private function runFile(string $path, string $direction): void
    {
        if (str_ends_with($path, '.sql')) {
            $content = (string) file_get_contents($path);
            $parts = preg_split('/^--\s*down\s*$/im', $content, 2) ?: [$content];
            $sql = $direction === 'up' ? ($parts[0] ?? '') : ($parts[1] ?? '');
            $sql = trim($sql);
            if ($sql !== '') {
                Db::pdo($this->connection)->exec($sql);
            }
            return;
        }

        $migration = require $path;
        if (is_array($migration)) {
            $fn = $migration[$direction] ?? null;
            if (is_callable($fn)) {
                $fn();
            }
            return;
        }
        if (is_object($migration) && method_exists($migration, $direction)) {
            $migration->{$direction}();
            return;
        }
        throw new RuntimeException("Migration '{$path}' must return an array ['up' => ..., 'down' => ...] or an object with up()/down() methods");
    }
}
