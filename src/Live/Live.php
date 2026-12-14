<?php

declare(strict_types=1);

namespace Lyn\Live;

use Closure;
use InvalidArgumentException;
use Lyn\Db\Db;
use Lyn\Db\Schema;
use Lyn\Db\Table;

/**
 * Zero-dependency realtime subscription & database change-tracking manager for Lyn's `live()` API.
 *
 * - Deny-by-default channel authorization: `Live::channel('orders', fn (?array $user): bool => $user !== null)`
 *   Supports parameterized patterns like `'order:{id}'` or `'job:{id}'`.
 * - Opt-in DB table watching: `Live::watch(['orders', 'messages'])` hooks `Query::insert/update/delete`
 *   with zero overhead on unwatched tables.
 * - Explicit publishing: `Live::publish('orders', ['action' => 'created'])` or `Live::publish("job:{$id}", $progress)`.
 * - Works out-of-the-box via lightweight cursor polling (`GET /_lyn/live?channels=...&since=...`) so PHP-FPM
 *   workers are never blocked, with an optional external Push Hub (`Live::useHub(...)`) for instant push.
 */
final class Live
{
    public const PATH = '/_lyn/live';
    public const EVENTS_TABLE = '_lyn_live_events';

    /** @var array<string, ?Closure(string, string, array<string, mixed>): (string|list<string>|null)> table => mapper */
    private static array $watchedTables = [];

    /** @var list<array{pattern: string, regex: string, guard: Closure}> */
    private static array $channels = [];

    private static string $connection = 'default';

    /** @var array<string, bool> connection => table ensured */
    private static array $ensured = [];

    private static ?string $hubUrl = null;
    private static ?string $hubSecret = null;

    private static bool $suppressNotify = false;

    /** Sets the DB connection name used for `_lyn_live_events` (default: 'default'). */
    public static function useConnection(string $connection): void
    {
        self::$connection = $connection;
    }

    /**
     * Configures an optional external Push Hub (e.g. a Go/Limer SSE server) to receive instant
     * fire-and-forget notifications whenever `Live::publish()` emits an event.
     */
    public static function useHub(?string $url, ?string $secret = null): void
    {
        self::$hubUrl = $url !== null && trim($url) !== '' ? rtrim(trim($url), '/') : null;
        self::$hubSecret = $secret;
    }

    /** Returns the configured external Push Hub URL, or `null` if using built-in `/_lyn/live`. */
    public static function hubUrl(): ?string
    {
        return self::$hubUrl;
    }

    /**
     * Registers an authorization guard for a live channel (exact name or `{param}` pattern).
     * Unregistered channels are denied (`403 Forbidden`) by default.
     *
     *     Live::channel('orders', fn (?array $user): bool => $user !== null);
     *     Live::channel('job:{id}', fn (?array $user, string $id): bool => $user !== null);
     *
     * @param callable(?array<string, mixed>, string ...$params): bool $guard
     */
    public static function channel(string $pattern, callable $guard): void
    {
        $clean = trim($pattern);
        if ($clean === '') {
            throw new InvalidArgumentException('Live channel pattern cannot be empty');
        }
        $regex = self::compilePattern($clean);
        $closure = Closure::fromCallable($guard);

        foreach (self::$channels as $idx => $entry) {
            if ($entry['pattern'] === $clean) {
                self::$channels[$idx] = ['pattern' => $clean, 'regex' => $regex, 'guard' => $closure];
                return;
            }
        }
        self::$channels[] = ['pattern' => $clean, 'regex' => $regex, 'guard' => $closure];
    }

    /** Returns true if any channel guards have been registered. */
    public static function hasChannels(): bool
    {
        return self::$channels !== [];
    }

    /** Returns true if a registered channel pattern matches $channel (without running the guard). */
    public static function hasChannelMatching(string $channel): bool
    {
        foreach (self::$channels as $entry) {
            if (preg_match($entry['regex'], $channel) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * Checks whether $user is authorized to subscribe to $channel.
     *
     * @param array<string, mixed>|null $user
     */
    public static function canSubscribe(string $channel, ?array $user = null): bool
    {
        $clean = trim($channel);
        if ($clean === '' || strlen($clean) > 191) {
            return false;
        }
        foreach (self::$channels as $entry) {
            if (preg_match($entry['regex'], $clean, $matches) === 1) {
                array_shift($matches);
                return (bool) ($entry['guard'])($user, ...$matches);
            }
        }
        return false;
    }

    /**
     * Opts one or more database tables into automatic live change notifications on insert/update/delete.
     * Unwatched tables incur zero overhead.
     *
     * @param string|list<string> $tables
     * @param (callable(string, string, array<string, mixed>): (string|list<string>|null))|null $channelMapper
     */
    public static function watch(string|array $tables, ?callable $channelMapper = null): void
    {
        $list = is_array($tables) ? $tables : [$tables];
        $mapper = $channelMapper !== null ? Closure::fromCallable($channelMapper) : null;
        foreach ($list as $table) {
            $t = trim($table);
            if ($t === '') {
                throw new InvalidArgumentException('Watched table name cannot be empty');
            }
            self::$watchedTables[$t] = $mapper;
        }
    }

    /** Fast O(1) check used by `Query` so unwatched tables pay zero overhead. */
    public static function hasWatchers(): bool
    {
        return self::$watchedTables !== [];
    }

    public static function isWatching(string $table): bool
    {
        return array_key_exists($table, self::$watchedTables);
    }

    /**
     * Called by `Lyn\Db\Query` after a mutating statement succeeds on $table.
     *
     * @param array<string, mixed> $context
     */
    public static function notifyTable(string $table, string $action, array $context = [], ?string $connection = null): void
    {
        if (self::$suppressNotify || $table === self::EVENTS_TABLE || !array_key_exists($table, self::$watchedTables)) {
            return;
        }
        $mapper = self::$watchedTables[$table];
        $channels = $mapper !== null ? $mapper($table, $action, $context) : [$table];
        if ($channels === null) {
            return;
        }
        $channelList = is_array($channels) ? $channels : [$channels];
        $payload = ['table' => $table, 'action' => $action] + $context;

        foreach ($channelList as $ch) {
            $ch = trim((string) $ch);
            if ($ch !== '') {
                self::publish($ch, $payload, $action, $connection);
            }
        }
    }

    /** Ensures `_lyn_live_events` exists on $connection (idempotent). */
    public static function ensureTable(?string $connection = null): void
    {
        $conn = $connection ?? self::$connection;
        if (isset(self::$ensured[$conn])) {
            return;
        }
        Schema::create(self::EVENTS_TABLE, static function (Table $t): void {
            $t->id();
            $t->string('channel', 191);
            $t->string('event', 64)->default('change');
            $t->text('payload')->nullable();
            $t->integer('created_at');
            $t->index(['channel', 'id']);
            $t->index(['created_at']);
        }, ifNotExists: true, connection: $conn);
        self::$ensured[$conn] = true;
    }

    /**
     * Publishes an event onto $channel and returns its monotonic cursor ID.
     */
    public static function publish(
        string $channel,
        mixed $payload = null,
        string $event = 'change',
        ?string $connection = null,
        ?int $now = null,
    ): int {
        $clean = trim($channel);
        if ($clean === '') {
            throw new InvalidArgumentException('Live channel cannot be empty');
        }
        $conn = $connection ?? self::$connection;
        self::ensureTable($conn);

        $ts = $now ?? time();
        $encoded = $payload !== null
            ? json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
            : null;

        self::$suppressNotify = true;
        try {
            $id = (int) Db::table(self::EVENTS_TABLE, $conn)->insertGetId([
                'channel' => $clean,
                'event' => $event,
                'payload' => $encoded,
                'created_at' => $ts,
            ]);
        } finally {
            self::$suppressNotify = false;
        }

        if (self::$hubUrl !== null) {
            self::notifyHub($id, $clean, $event, $payload);
        }

        return $id;
    }

    /**
     * Returns the current highest event cursor ID (0 if no events or table not yet created).
     * Never creates tables eagerly.
     */
    public static function latestCursor(?string $connection = null): int
    {
        $conn = $connection ?? self::$connection;
        if (!Db::hasConnection($conn) || !Schema::hasTable(self::EVENTS_TABLE, $conn)) {
            return 0;
        }
        $row = Db::selectOne('SELECT MAX("id") AS m FROM "' . self::EVENTS_TABLE . '"', [], $conn);
        return (int) ($row['m'] ?? 0);
    }

    /**
     * Fetches events for $channels with `id > $afterId`.
     *
     * @param list<string> $channels
     * @return array{cursor: int, events: list<array{id: int, channel: string, event: string, payload: mixed, createdAt: int}>}
     */
    public static function since(array $channels, int $afterId = 0, int $limit = 50, ?string $connection = null): array
    {
        $conn = $connection ?? self::$connection;
        $channels = array_values(array_unique(array_filter(array_map('trim', $channels), static fn (string $c): bool => $c !== '')));
        if ($channels === [] || !Db::hasConnection($conn) || !Schema::hasTable(self::EVENTS_TABLE, $conn)) {
            return ['cursor' => max(0, $afterId), 'events' => []];
        }

        $placeholders = implode(', ', array_fill(0, count($channels), '?'));
        $limit = max(1, min(200, $limit));
        $rows = Db::select(
            'SELECT "id", "channel", "event", "payload", "created_at" FROM "' . self::EVENTS_TABLE . '"'
            . ' WHERE "id" > ? AND "channel" IN (' . $placeholders . ')'
            . ' ORDER BY "id" ASC LIMIT ' . $limit,
            array_merge([max(0, $afterId)], $channels),
            $conn,
        );

        $cursor = max(0, $afterId);
        $events = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            if ($id > $cursor) {
                $cursor = $id;
            }
            $payload = null;
            if (isset($row['payload']) && $row['payload'] !== null && $row['payload'] !== '') {
                $payload = json_decode((string) $row['payload'], true);
            }
            $events[] = [
                'id' => $id,
                'channel' => (string) $row['channel'],
                'event' => (string) $row['event'],
                'payload' => $payload,
                'createdAt' => (int) $row['created_at'],
            ];
        }

        return ['cursor' => $cursor, 'events' => $events];
    }

    /** Deletes live events older than $olderThanSeconds and returns the count removed. */
    public static function prune(int $olderThanSeconds = 3600, ?string $connection = null, ?int $now = null): int
    {
        $conn = $connection ?? self::$connection;
        if (!Db::hasConnection($conn) || !Schema::hasTable(self::EVENTS_TABLE, $conn)) {
            return 0;
        }
        $cutoff = ($now ?? time()) - max(0, $olderThanSeconds);
        return Db::statement(
            'DELETE FROM "' . self::EVENTS_TABLE . '" WHERE "created_at" <= ?',
            [$cutoff],
            $conn,
        );
    }

    /** Resets all in-memory watchers, channel guards, and hub configuration (for tests). */
    public static function reset(): void
    {
        self::$watchedTables = [];
        self::$channels = [];
        self::$connection = 'default';
        self::$ensured = [];
        self::$hubUrl = null;
        self::$hubSecret = null;
        self::$suppressNotify = false;
    }

    private static function compilePattern(string $pattern): string
    {
        $escaped = preg_quote($pattern, '#');
        $regex = preg_replace('/\\\\\{([A-Za-z_][A-Za-z0-9_]*)\\\\\}/', '([^/:]+)', $escaped);
        return '#^' . $regex . '$#';
    }

    private static function notifyHub(int $id, string $channel, string $event, mixed $payload): void
    {
        $url = self::$hubUrl . '/publish';
        $headers = ['Content-Type: application/json'];
        if (self::$hubSecret !== null && self::$hubSecret !== '') {
            $headers[] = 'X-Lyn-Live-Secret: ' . self::$hubSecret;
        }
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $headers) . "\r\n",
                'content' => json_encode(['id' => $id, 'channel' => $channel, 'event' => $event, 'payload' => $payload]),
                'timeout' => 0.25,
                'ignore_errors' => true,
            ],
        ]);
        @file_get_contents($url, false, $ctx);
    }
}
