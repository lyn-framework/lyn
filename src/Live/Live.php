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
    private static ?TransportInterface $transport = null;

    private static int $retentionSeconds = 3600;
    private static int $lastAutoPruneAt = 0;

    private static bool $suppressNotify = false;

    private static int $trackDepth = 0;

    /** @var list<list<array{table: string, where: array<string, mixed>}>> */
    private static array $trackedReads = [];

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
        if ($url === null || trim($url) === '') {
            self::$hubUrl = null;
            self::$hubSecret = null;
            return;
        }
        $clean = rtrim(trim($url), '/');
        if (preg_match('#^https?://#i', $clean) !== 1) {
            throw new InvalidArgumentException('Live hub URL must use http:// or https:// scheme');
        }
        self::$hubUrl = $clean;
        self::$hubSecret = $secret;
    }

    /** Returns the configured external Push Hub URL, or `null` if using built-in `/_lyn/live`. */
    public static function hubUrl(): ?string
    {
        return self::$hubUrl;
    }

    /**
     * Installs a custom scale-out realtime transport (e.g. `RedisTransport` or `MercureTransport`).
     * Pass `null` to restore the default SQL database transport.
     */
    public static function useTransport(?TransportInterface $transport): void
    {
        self::$transport = $transport;
    }

    /** Returns the active custom transport, or `null` when using the built-in SQL table transport. */
    public static function transport(): ?TransportInterface
    {
        return self::$transport;
    }

    /** Configures Lyn `live()` to run on Redis (zero-dependency pure-PHP RESP client). */
    public static function useRedis(
        string $dsn = 'redis://127.0.0.1:6379',
        string $prefix = 'lyn:live',
        int $maxEventsPerChannel = 500,
        int $ttlSeconds = 3600,
    ): RedisTransport {
        $t = new RedisTransport($dsn, $prefix, $maxEventsPerChannel, $ttlSeconds);
        self::$transport = $t;
        return $t;
    }

    /** Configures Lyn `live()` to publish via a Mercure Hub with scoped HS256 subscriber JWTs. */
    public static function useMercure(
        string $hubUrl,
        string $publisherJwtKey,
        ?string $subscriberJwtKey = null,
        string $topicPrefix = 'https://lyn.local/live/',
        bool $privateUpdates = true,
    ): MercureTransport {
        $t = new MercureTransport($hubUrl, $publisherJwtKey, $subscriberJwtKey, $topicPrefix, $privateUpdates);
        self::$transport = $t;
        return $t;
    }

    /**
     * Returns `{hub, token, hubUrl?}` for browser SSE upgrade if a push hub or transport is configured, else `null`.
     *
     * @param list<string> $channels
     * @return array{hub: string, token?: string, hubUrl?: string}|null
     */
    public static function hubConnectionFor(array $channels, int $ttlSeconds = 300): ?array
    {
        if (self::$transport !== null) {
            $tHub = self::$transport->hubConnectionFor($channels, $ttlSeconds);
            if ($tHub !== null) {
                return $tHub;
            }
        }
        if (self::$hubUrl === null || self::$hubSecret === null || self::$hubSecret === '') {
            return null;
        }
        return [
            'hub' => self::$hubUrl,
            'token' => self::signToken($channels, $ttlSeconds),
        ];
    }

    /** Sets how long (seconds) live events are retained before automatic pruning (default: 3600s; 0 disables auto-prune). */
    public static function setRetention(int $seconds): void
    {
        if ($seconds < 0) {
            throw new InvalidArgumentException('Retention seconds must be >= 0');
        }
        self::$retentionSeconds = $seconds;
    }

    /**
     * Signs a short-lived HMAC-SHA256 subscription token for an external Push Hub (e.g. Go/Limer SSE server),
     * authorizing the holder to subscribe only to the listed $channels without calling PHP on every message.
     *
     * @param list<string> $channels
     */
    public static function signToken(array $channels, int $ttlSeconds = 300, ?int $now = null): string
    {
        if (self::$hubSecret === null || self::$hubSecret === '') {
            throw new InvalidArgumentException('Live::useHub($url, $secret) must be configured with a non-empty secret to sign hub tokens');
        }
        $ts = $now ?? time();
        $payload = json_encode([
            'channels' => array_values(array_unique($channels)),
            'exp' => $ts + max(10, $ttlSeconds),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $b64 = rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
        $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', $b64, self::$hubSecret, true)), '+/', '-_'), '=');
        return $b64 . '.' . $sig;
    }

    /**
     * Verifies a signed hub token and returns its authorized channel list, or `null` if invalid/expired.
     *
     * @return list<string>|null
     */
    public static function verifyToken(string $token, ?int $now = null): ?array
    {
        if (self::$hubSecret === null || self::$hubSecret === '' || !str_contains($token, '.')) {
            return null;
        }
        [$b64, $sig] = explode('.', $token, 2);
        $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', $b64, self::$hubSecret, true)), '+/', '-_'), '=');
        if (!hash_equals($expected, $sig)) {
            return null;
        }
        $json = base64_decode(strtr($b64, '-_', '+/'), true);
        if ($json === false) {
            return null;
        }
        $data = json_decode($json, true);
        if (!is_array($data) || !isset($data['exp'], $data['channels']) || !is_array($data['channels'])) {
            return null;
        }
        if ((int) $data['exp'] < ($now ?? time())) {
            return null;
        }
        return array_values(array_map('strval', $data['channels']));
    }

    /**
     * Registers an authorization guard for a live channel (exact name or `{param}` pattern).
     * Unregistered channels are denied (`403 Forbidden`) by default.
     *
     * When $watch is true (default), table-shaped patterns like `'orders'` or `'orders:{id}'` also
     * automatically opt the `'orders'` table into live change notifications (unless already watched).
     *
     *     Live::channel('orders', fn (?array $user): bool => $user !== null);
     *     Live::channel('orders:{id}', fn (?array $user, string $id): bool => $user !== null);
     *
     * @param callable(?array<string, mixed>, string ...$params): bool $guard
     */
    public static function channel(string $pattern, callable $guard, bool $watch = true): void
    {
        $clean = trim($pattern);
        if ($clean === '') {
            throw new InvalidArgumentException('Live channel pattern cannot be empty');
        }
        $regex = self::compilePattern($clean);
        $closure = Closure::fromCallable($guard);

        $updated = false;
        foreach (self::$channels as $idx => $entry) {
            if ($entry['pattern'] === $clean) {
                self::$channels[$idx] = ['pattern' => $clean, 'regex' => $regex, 'guard' => $closure];
                $updated = true;
                break;
            }
        }
        if (!$updated) {
            self::$channels[] = ['pattern' => $clean, 'regex' => $regex, 'guard' => $closure];
        }

        if ($watch) {
            if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)$/', $clean, $m) === 1 && !array_key_exists($m[1], self::$watchedTables)) {
                self::$watchedTables[$m[1]] = null;
            } elseif (preg_match('/^([A-Za-z_][A-Za-z0-9_]*):\{[A-Za-z_][A-Za-z0-9_]*\}$/', $clean, $m) === 1
                && $m[1] !== 'job' && !array_key_exists($m[1], self::$watchedTables)) {
                self::$watchedTables[$m[1]] = null;
            }
        }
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
        if ($clean === '' || strlen($clean) > 191 || preg_match('/[\x00-\x1F\x7F]/', $clean) === 1) {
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

    /** Fast O(1) check used by `Query` during `live(list_orders())` SSR read-tracking. */
    public static function isTrackingReads(): bool
    {
        return self::$trackDepth > 0;
    }

    /**
     * Records a table read (and simple `where` equality filters) during `Live::trackReads()`.
     *
     * @param array<string, mixed> $where
     */
    public static function recordRead(string $table, array $where = []): void
    {
        if (self::$trackDepth <= 0 || $table === self::EVENTS_TABLE) {
            return;
        }
        self::$trackedReads[self::$trackDepth - 1][] = ['table' => $table, 'where' => $where];
    }

    /**
     * Executes $fn while tracking every DB table queried via `Query::get()` / `Query::count()`,
     * returning `[$result, $inferredChannels]`.
     *
     * @template T
     * @param Closure(): T $fn
     * @return array{0: T, 1: list<string>}
     */
    public static function trackReads(Closure $fn): array
    {
        self::$trackedReads[self::$trackDepth] = [];
        self::$trackDepth++;
        try {
            $result = $fn();
        } finally {
            self::$trackDepth--;
            $reads = self::$trackedReads[self::$trackDepth] ?? [];
            unset(self::$trackedReads[self::$trackDepth]);
        }

        $channels = [];
        foreach ($reads as $read) {
            $table = $read['table'];
            $where = $read['where'];
            $specific = null;
            if (isset($where['id']) && (is_int($where['id']) || is_string($where['id']))) {
                $candidate = $table . ':' . $where['id'];
                if (self::hasChannelMatching($candidate)) {
                    $specific = $candidate;
                }
            }
            $ch = $specific ?? $table;
            if (!in_array($ch, $channels, true)) {
                $channels[] = $ch;
            }
        }

        return [$result, $channels];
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
        if ($mapper !== null) {
            $channels = $mapper($table, $action, $context);
        } else {
            $channels = [$table];
            $rowId = $context['id'] ?? ($context['where']['id'] ?? null);
            if ($rowId !== null && (is_int($rowId) || is_string($rowId))) {
                $rowChannel = $table . ':' . $rowId;
                if (self::hasChannelMatching($rowChannel)) {
                    $channels[] = $rowChannel;
                }
            }
        }
        if ($channels === null) {
            return;
        }
        $channelList = is_array($channels) ? $channels : [$channels];
        // Never leak arbitrary WHERE clause values (e.g. reset tokens, emails) into public event payloads
        $publicContext = $context;
        unset($publicContext['where']);
        $payload = ['table' => $table, 'action' => $action] + $publicContext;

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
        if ($clean === '' || strlen($clean) > 191 || preg_match('/[\x00-\x1F\x7F]/', $clean) === 1) {
            throw new InvalidArgumentException('Live channel must be a non-empty string without control characters (max 191 chars)');
        }
        if (self::$transport !== null) {
            $id = self::$transport->publish($clean, $event, $payload, $now);
            if (self::$hubUrl !== null) {
                self::notifyHub($id, $clean, $event, $payload);
            }
            return $id;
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
            if (self::$retentionSeconds > 0 && ($ts - self::$lastAutoPruneAt) >= 60) {
                self::$lastAutoPruneAt = $ts;
                Db::statement(
                    'DELETE FROM "' . self::EVENTS_TABLE . '" WHERE "created_at" <= ?',
                    [$ts - self::$retentionSeconds],
                    $conn,
                );
            }
        } finally {
            self::$suppressNotify = false;
        }

        self::cacheCursor($conn, $clean, $id);

        if (self::$hubUrl !== null) {
            self::notifyHub($id, $clean, $event, $payload);
        }

        return $id;
    }

    /**
     * Returns the current highest event cursor ID (0 if no events or table not yet created).
     * Uses APCu when available to avoid hitting the database; never creates tables eagerly.
     */
    public static function latestCursor(?string $connection = null): int
    {
        if (self::$transport !== null) {
            return self::$transport->latestCursor();
        }
        $conn = $connection ?? self::$connection;
        if (self::hasApcu()) {
            $ok = false;
            $cached = \apcu_fetch("lyn:live:{$conn}:cursor", $ok);
            if ($ok && is_int($cached)) {
                return $cached;
            }
        }
        if (!Db::hasConnection($conn) || !Schema::hasTable(self::EVENTS_TABLE, $conn)) {
            return 0;
        }
        $row = Db::selectOne('SELECT MAX("id") AS m FROM "' . self::EVENTS_TABLE . '"', [], $conn);
        $cursor = (int) ($row['m'] ?? 0);
        if (self::hasApcu()) {
            \apcu_store("lyn:live:{$conn}:cursor", $cursor, 3600);
        }
        return $cursor;
    }

    /**
     * Fetches events for $channels with `id > $afterId`.
     * When APCu is enabled, returns immediately with 0 DB queries if no requested channel changed since $afterId.
     *
     * @param list<string> $channels
     * @return array{cursor: int, events: list<array{id: int, channel: string, event: string, payload: mixed, createdAt: int}>}
     */
    public static function since(array $channels, int $afterId = 0, int $limit = 50, ?string $connection = null): array
    {
        $conn = $connection ?? self::$connection;
        $channels = array_values(array_unique(array_filter(array_map('trim', $channels), static fn (string $c): bool => $c !== '')));
        $after = max(0, $afterId);
        if ($channels === []) {
            return ['cursor' => $after, 'events' => []];
        }
        if (self::$transport !== null) {
            return self::$transport->since($channels, $after, max(1, min(200, $limit)));
        }

        // Fast path: if APCu knows the global cursor hasn't moved past $after, skip DB entirely
        if (self::hasApcu()) {
            $ok = false;
            $globalCursor = \apcu_fetch("lyn:live:{$conn}:cursor", $ok);
            if ($ok && is_int($globalCursor) && $globalCursor <= $after) {
                return ['cursor' => $after, 'events' => []];
            }
        }

        if (!Db::hasConnection($conn) || !Schema::hasTable(self::EVENTS_TABLE, $conn)) {
            return ['cursor' => $after, 'events' => []];
        }

        $placeholders = implode(', ', array_fill(0, count($channels), '?'));
        $limit = max(1, min(200, $limit));
        $rows = Db::select(
            'SELECT "id", "channel", "event", "payload", "created_at" FROM "' . self::EVENTS_TABLE . '"'
            . ' WHERE "id" > ? AND "channel" IN (' . $placeholders . ')'
            . ' ORDER BY "id" ASC LIMIT ' . $limit,
            array_merge([$after], $channels),
            $conn,
        );

        $cursor = $after;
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
        if (self::$transport !== null) {
            return self::$transport->prune($olderThanSeconds, $now);
        }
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
        self::$transport = null;
        self::$retentionSeconds = 3600;
        self::$lastAutoPruneAt = 0;
        self::$suppressNotify = false;
        self::$trackDepth = 0;
        self::$trackedReads = [];
    }

    private static function hasApcu(): bool
    {
        return function_exists('apcu_enabled') && \apcu_enabled();
    }

    private static function cacheCursor(string $conn, string $channel, int $id): void
    {
        if (!self::hasApcu()) {
            return;
        }
        \apcu_store("lyn:live:{$conn}:cursor", $id, 3600);
        \apcu_store("lyn:live:{$conn}:ch:{$channel}", $id, 3600);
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
