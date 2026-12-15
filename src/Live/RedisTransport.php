<?php

declare(strict_types=1);

namespace Lyn\Live;

use Closure;
use InvalidArgumentException;
use RuntimeException;

/**
 * Zero-dependency pure-PHP Redis transport for `Lyn\Live\Live` (no `ext-redis` required).
 *
 * Uses raw RESP2 over `stream_socket_client` (TCP or Unix socket):
 * - Monotonic cursor via `INCR <prefix>:seq`
 * - Instant fan-out via `PUBLISH <prefix>:pubsub:<channel> <json>` (for external SSE/WS gateways)
 * - Rolling per-channel sorted-set buffer (`ZADD` + `ZREMRANGEBYRANK` + `EXPIRE`) so `since()`
 *   serves cursor polling with O(log N) Redis reads and zero SQL database queries.
 */
final class RedisTransport implements TransportInterface
{
    /** @var resource|null */
    private $socket = null;

    /** @var ?Closure(list<string>): mixed */
    private ?Closure $commandHandler;

    private ?string $hubUrl = null;
    private ?string $hubSecret = null;

    /**
     * @param string $dsn e.g. `redis://127.0.0.1:6379`, `redis://:secret@127.0.0.1:6379/2`, `unix:///var/run/redis/redis.sock`
     * @param ?callable(list<string>): mixed $commandHandler Optional custom RESP executor (for testing / custom clients)
     */
    public function __construct(
        private readonly string $dsn = 'redis://127.0.0.1:6379',
        private readonly string $prefix = 'lyn:live',
        private readonly int $maxEventsPerChannel = 500,
        private readonly int $ttlSeconds = 3600,
        private readonly float $timeout = 1.5,
        ?callable $commandHandler = null,
    ) {
        if ($this->maxEventsPerChannel < 1) {
            throw new InvalidArgumentException('maxEventsPerChannel must be >= 1');
        }
        $this->commandHandler = $commandHandler !== null ? Closure::fromCallable($commandHandler) : null;
    }

    /** Optional external SSE/WebSocket gateway that subscribes to Redis Pub/Sub. */
    public function withHub(string $url, string $secret): self
    {
        $clean = rtrim(trim($url), '/');
        if (preg_match('#^https?://#i', $clean) !== 1) {
            throw new InvalidArgumentException('Hub URL must use http:// or https:// scheme');
        }
        $this->hubUrl = $clean;
        $this->hubSecret = $secret;
        return $this;
    }

    public function publish(string $channel, string $event, mixed $payload = null, ?int $now = null): int
    {
        $ts = $now ?? time();
        $id = (int) $this->cmd(['INCR', "{$this->prefix}:seq"]);
        $record = [
            'id' => $id,
            'channel' => $channel,
            'event' => $event,
            'payload' => $payload,
            'createdAt' => $ts,
        ];
        $json = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $chKey = "{$this->prefix}:ch:{$channel}";
        $this->cmd(['ZADD', $chKey, (string) $id, $json]);
        // Trim oldest entries beyond $maxEventsPerChannel
        $trimStop = -($this->maxEventsPerChannel + 1);
        $this->cmd(['ZREMRANGEBYRANK', $chKey, '0', (string) $trimStop]);
        if ($this->ttlSeconds > 0) {
            $this->cmd(['EXPIRE', $chKey, (string) $this->ttlSeconds]);
        }

        // Instant Pub/Sub broadcast for any connected SSE/WebSocket fan-out gateways
        $this->cmd(['PUBLISH', "{$this->prefix}:pubsub:{$channel}", $json]);

        return $id;
    }

    public function latestCursor(): int
    {
        $val = $this->cmd(['GET', "{$this->prefix}:seq"]);
        return is_numeric($val) ? (int) $val : 0;
    }

    public function since(array $channels, int $afterId = 0, int $limit = 50): array
    {
        $after = max(0, $afterId);
        $limit = max(1, min(200, $limit));
        $minScore = '(' . $after;

        $events = [];
        foreach ($channels as $ch) {
            $rows = $this->cmd([
                'ZRANGEBYSCORE',
                "{$this->prefix}:ch:{$ch}",
                $minScore,
                '+inf',
                'LIMIT',
                '0',
                (string) $limit,
            ]);
            if (!is_array($rows)) {
                continue;
            }
            foreach ($rows as $raw) {
                if (!is_string($raw)) {
                    continue;
                }
                $decoded = json_decode($raw, true);
                if (is_array($decoded) && isset($decoded['id'], $decoded['channel'], $decoded['event'])) {
                    $events[] = [
                        'id' => (int) $decoded['id'],
                        'channel' => (string) $decoded['channel'],
                        'event' => (string) $decoded['event'],
                        'payload' => $decoded['payload'] ?? null,
                        'createdAt' => (int) ($decoded['createdAt'] ?? 0),
                    ];
                }
            }
        }

        usort($events, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
        if (count($events) > $limit) {
            $events = array_slice($events, 0, $limit);
        }

        $cursor = $after;
        foreach ($events as $ev) {
            if ($ev['id'] > $cursor) {
                $cursor = $ev['id'];
            }
        }

        return ['cursor' => $cursor, 'events' => $events];
    }

    public function hubConnectionFor(array $channels, int $ttlSeconds = 300): ?array
    {
        if ($this->hubUrl === null || $this->hubSecret === null || $this->hubSecret === '') {
            return null;
        }
        $payload = json_encode([
            'channels' => array_values($channels),
            'exp' => time() + max(10, $ttlSeconds),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $b64 = rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
        $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', $b64, $this->hubSecret, true)), '+/', '-_'), '=');
        return [
            'hub' => $this->hubUrl,
            'token' => $b64 . '.' . $sig,
        ];
    }

    public function prune(int $olderThanSeconds = 3600, ?int $now = null): int
    {
        // Redis channel keys self-expire via TTL + ZREMRANGEBYRANK cap.
        return 0;
    }

    /** Encodes a Redis command array into a RESP2 wire payload. */
    public static function encodeResp(array $args): string
    {
        $out = '*' . count($args) . "\r\n";
        foreach ($args as $arg) {
            $str = (string) $arg;
            $out .= '$' . strlen($str) . "\r\n" . $str . "\r\n";
        }
        return $out;
    }

    /**
     * Reads one RESP2 reply from a stream resource.
     *
     * @param resource $stream
     */
    public static function readResp($stream): mixed
    {
        $line = fgets($stream);
        if ($line === false) {
            throw new RuntimeException('Redis connection closed unexpectedly');
        }
        $prefix = $line[0] ?? '';
        $body = rtrim(substr($line, 1), "\r\n");

        return match ($prefix) {
            '+' => $body,
            '-' => throw new RuntimeException('Redis error: ' . $body),
            ':' => (int) $body,
            '$' => self::readBulkString($stream, (int) $body),
            '*' => self::readArray($stream, (int) $body),
            default => throw new RuntimeException('Invalid RESP reply prefix: ' . $prefix),
        };
    }

    /** @param list<string> $args */
    public function cmd(array $args): mixed
    {
        if ($this->commandHandler !== null) {
            return ($this->commandHandler)($args);
        }
        $sock = $this->connect();
        return $this->roundTrip($sock, $args);
    }

    /**
     * Sends one command and reads its reply. Any failure closes the socket: after a timeout or a reply read
     * halfway, the rest of that reply is still on its way, and the next command on the same socket would
     * read it as its own answer.
     *
     * @param resource $sock
     * @param list<string> $args
     */
    private function roundTrip($sock, array $args): mixed
    {
        $payload = self::encodeResp($args);
        $written = @fwrite($sock, $payload);
        if ($written === false || $written < strlen($payload)) {
            $this->close();
            throw new RuntimeException('Failed to write command to Redis');
        }
        try {
            return self::readResp($sock);
        } catch (\Throwable $e) {
            $timedOut = !empty(stream_get_meta_data($sock)['timed_out']);
            $this->close();
            if ($timedOut) {
                throw new RuntimeException('Redis read timed out', 0, $e);
            }
            throw $e;
        }
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            @fclose($this->socket);
        }
        $this->socket = null;
    }

    public function __destruct()
    {
        $this->close();
    }

    /** @return resource */
    private function connect()
    {
        if (is_resource($this->socket) && !feof($this->socket)) {
            return $this->socket;
        }
        $parsed = $this->parseDsn($this->dsn);
        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client($parsed['target'], $errno, $errstr, $this->timeout);
        if (!is_resource($sock)) {
            throw new RuntimeException("Redis connection failed ({$parsed['target']}): {$errstr} ({$errno})");
        }
        stream_set_timeout($sock, (int) $this->timeout, (int) (($this->timeout - floor($this->timeout)) * 1_000_000));
        $this->socket = $sock;

        // roundTrip() closes the socket if AUTH or SELECT fails, so the next command reconnects instead of
        // running unauthenticated or against database 0
        if ($parsed['pass'] !== null && $parsed['pass'] !== '') {
            $authCmd = $parsed['user'] !== null && $parsed['user'] !== ''
                ? ['AUTH', $parsed['user'], $parsed['pass']]
                : ['AUTH', $parsed['pass']];
            $this->roundTrip($sock, $authCmd);
        }
        if ($parsed['db'] > 0) {
            $this->roundTrip($sock, ['SELECT', (string) $parsed['db']]);
        }
        return $sock;
    }

    /** @return array{target: string, user: ?string, pass: ?string, db: int} */
    public static function parseDsn(string $dsn): array
    {
        if (str_starts_with($dsn, 'unix://')) {
            return ['target' => $dsn, 'user' => null, 'pass' => null, 'db' => 0];
        }
        $parts = parse_url($dsn);
        if (!is_array($parts) || !isset($parts['host'])) {
            throw new InvalidArgumentException("Invalid Redis DSN: {$dsn}");
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? 'redis'));
        $proto = ($scheme === 'rediss' || $scheme === 'tls') ? 'tls' : 'tcp';
        $host = (string) $parts['host'];
        $port = (int) ($parts['port'] ?? 6379);
        $user = isset($parts['user']) && $parts['user'] !== '' ? rawurldecode((string) $parts['user']) : null;
        $pass = isset($parts['pass']) ? rawurldecode((string) $parts['pass']) : null;
        $db = isset($parts['path']) ? (int) ltrim((string) $parts['path'], '/') : 0;

        return [
            'target' => "{$proto}://{$host}:{$port}",
            'user' => $user,
            'pass' => $pass,
            'db' => max(0, $db),
        ];
    }

    /** @param resource $stream */
    private static function readBulkString($stream, int $len): ?string
    {
        if ($len < 0) {
            return null;
        }
        $buf = '';
        $need = $len + 2; // trailing \r\n
        while (strlen($buf) < $need) {
            $chunk = fread($stream, $need - strlen($buf));
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('Unexpected EOF reading Redis bulk string');
            }
            $buf .= $chunk;
        }
        return substr($buf, 0, $len);
    }

    /**
     * @param resource $stream
     * @return list<mixed>|null
     */
    private static function readArray($stream, int $count): ?array
    {
        if ($count < 0) {
            return null;
        }
        $items = [];
        for ($i = 0; $i < $count; $i++) {
            $items[] = self::readResp($stream);
        }
        return $items;
    }
}
