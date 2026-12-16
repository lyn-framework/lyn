<?php

declare(strict_types=1);

namespace Lyn\Live;

use Closure;
use InvalidArgumentException;
use RuntimeException;

/**
 * Zero-dependency pure-PHP Mercure Hub transport for `Lyn\Live\Live`.
 *
 * Publishes updates to any Mercure-compatible hub (Mercure standalone, Caddy, FrankenPHP)
 * using HS256 JWT authorization and issues scoped subscriber JWTs so browsers connect
 * directly via native `EventSource` with zero PHP worker blocking.
 *
 * Browsers get events from the hub, and the hub's own history serves `Last-Event-ID` when they reconnect.
 * This class keeps no shared state, so under PHP-FPM:
 *  - Cursor ids are time-based (milliseconds * 1000 plus a random step), so ids from different requests and
 *    workers still increase over time and can be compared, and each update gets a unique Mercure id.
 *  - `since()` and `prune()` only see events published by the current PHP process. The `/_lyn/live`
 *    polling fallback therefore returns the hub URL but no events; if you need polling to work without the
 *    hub, use `RedisTransport`.
 */
final class MercureTransport implements TransportInterface
{
    private readonly string $hubUrl;
    private readonly string $topicPrefix;

    /** @var ?Closure(string, array<string, string>, string): array{status: int, body: string} */
    private ?Closure $httpSender;

    /** The last cursor id this process handed out, so ids from one process always increase */
    private int $seq = 0;

    /** @var list<array{id: int, channel: string, event: string, payload: mixed, createdAt: int}> */
    private array $recent = [];

    /**
     * @param string $hubUrl Full Mercure hub endpoint (e.g. `https://hub.example.com/.well-known/mercure`)
     * @param string $publisherJwtKey HS256 secret used to sign publisher JWTs
     * @param ?string $subscriberJwtKey HS256 secret used to sign subscriber JWTs (defaults to $publisherJwtKey)
     * @param string $topicPrefix URI prefix prepended to channel names (e.g. `https://lyn.local/live/`)
     * @param ?callable(string, array<string, string>, string): array{status: int, body: string} $httpSender Optional custom HTTP sender for testing
     */
    public function __construct(
        string $hubUrl,
        private readonly string $publisherJwtKey,
        ?string $subscriberJwtKey = null,
        string $topicPrefix = 'https://lyn.local/live/',
        private readonly bool $privateUpdates = true,
        private readonly float $timeout = 1.5,
        ?callable $httpSender = null,
    ) {
        $clean = rtrim(trim($hubUrl), '/');
        if (preg_match('#^https?://#i', $clean) !== 1) {
            throw new InvalidArgumentException('Mercure hub URL must use http:// or https:// scheme');
        }
        if ($publisherJwtKey === '') {
            throw new InvalidArgumentException('Mercure publisherJwtKey cannot be empty');
        }
        $this->hubUrl = $clean;
        $this->topicPrefix = rtrim($topicPrefix, '/') . '/';
        $this->httpSender = $httpSender !== null ? Closure::fromCallable($httpSender) : null;
        $this->subscriberKey = ($subscriberJwtKey !== null && $subscriberJwtKey !== '') ? $subscriberJwtKey : $publisherJwtKey;
    }

    private readonly string $subscriberKey;

    public function topicFor(string $channel): string
    {
        return $this->topicPrefix . rawurlencode($channel);
    }

    public function publish(string $channel, string $event, mixed $payload = null, ?int $now = null): int
    {
        $ts = $now ?? time();
        $id = $this->nextId();
        $record = [
            'id' => $id,
            'channel' => $channel,
            'event' => $event,
            'payload' => $payload,
            'createdAt' => $ts,
        ];
        $this->recent[] = $record;
        if (count($this->recent) > 250) {
            array_shift($this->recent);
        }

        $topic = $this->topicFor($channel);
        $jwt = self::signJwt([
            'mercure' => ['publish' => [$topic]],
            'exp' => $ts + 60,
        ], $this->publisherJwtKey);

        $fields = [
            'topic' => $topic,
            'data' => json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            // The SSE id the hub sends and resumes from: the cursor plus random bits, so two workers that
            // publish in the same millisecond still give the hub distinct ids
            'id' => $id . '-' . bin2hex(random_bytes(4)),
        ];
        if ($this->privateUpdates) {
            $fields['private'] = 'on';
        }
        $body = http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
        $headers = [
            'Authorization' => 'Bearer ' . $jwt,
            'Content-Type' => 'application/x-www-form-urlencoded',
        ];

        $res = $this->post($this->hubUrl, $headers, $body);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new RuntimeException("Mercure publish failed (HTTP {$res['status']}): " . substr($res['body'], 0, 200));
        }

        return $id;
    }

    /**
     * Time-based, like the ids: an event published from now on, in any process, gets a higher id. A page
     * rendered with this cursor therefore doesn't replay older events.
     */
    public function latestCursor(): int
    {
        // Minus one: an event published later in this same millisecond gets exactly clockId()
        return max($this->seq, self::clockId() - 1);
    }

    private function nextId(): int
    {
        // A random step within the millisecond, so two workers publishing in the same millisecond rarely
        // hand out the same cursor
        $this->seq = max($this->seq + 1, self::clockId() + random_int(0, 999));
        return $this->seq;
    }

    /** Milliseconds since the epoch * 1000: room for 1000 ids per millisecond, and below 2^53 (JS numbers) until 2255 */
    private static function clockId(): int
    {
        return (int) floor(microtime(true) * 1000) * 1000;
    }

    public function since(array $channels, int $afterId = 0, int $limit = 50): array
    {
        $wanted = array_flip($channels);
        $out = [];
        $cursor = max(0, $afterId);
        foreach ($this->recent as $ev) {
            if ($ev['id'] > $afterId && isset($wanted[$ev['channel']])) {
                $out[] = $ev;
                if ($ev['id'] > $cursor) {
                    $cursor = $ev['id'];
                }
                if (count($out) >= $limit) {
                    break;
                }
            }
        }
        return ['cursor' => $cursor, 'events' => $out];
    }

    public function hubConnectionFor(array $channels, int $ttlSeconds = 300): ?array
    {
        $topics = array_map($this->topicFor(...), array_values($channels));
        $token = self::signJwt([
            'mercure' => ['subscribe' => $topics],
            'exp' => time() + max(10, $ttlSeconds),
        ], $this->subscriberKey);

        $qs = [];
        foreach ($topics as $t) {
            $qs[] = 'topic=' . rawurlencode($t);
        }
        $qs[] = 'authorization=' . rawurlencode($token);

        return [
            'hub' => $this->hubUrl,
            'token' => $token,
            'hubUrl' => $this->hubUrl . '?' . implode('&', $qs),
        ];
    }

    public function prune(int $olderThanSeconds = 3600, ?int $now = null): int
    {
        $cutoff = ($now ?? time()) - max(0, $olderThanSeconds);
        $before = count($this->recent);
        $this->recent = array_values(array_filter($this->recent, static fn (array $e): bool => $e['createdAt'] > $cutoff));
        return $before - count($this->recent);
    }

    /**
     * Signs a standard RFC 7519 HS256 JWT without external libraries.
     *
     * @param array<string, mixed> $claims
     */
    public static function signJwt(array $claims, string $secret): string
    {
        $header = self::b64url(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $payload = self::b64url(json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $sig = self::b64url(hash_hmac('sha256', "{$header}.{$payload}", $secret, true));
        return "{$header}.{$payload}.{$sig}";
    }

    /**
     * Verifies an HS256 JWT and returns decoded claims (or null if invalid/expired).
     *
     * @return array<string, mixed>|null
     */
    public static function verifyJwt(string $jwt, string $secret, ?int $now = null): ?array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }
        $expected = self::b64url(hash_hmac('sha256', "{$parts[0]}.{$parts[1]}", $secret, true));
        if (!hash_equals($expected, $parts[2])) {
            return null;
        }
        $raw = base64_decode(strtr($parts[1], '-_', '+/'), true);
        if (!is_string($raw)) {
            return null;
        }
        $claims = json_decode($raw, true);
        if (!is_array($claims)) {
            return null;
        }
        if (isset($claims['exp']) && is_numeric($claims['exp']) && (int) $claims['exp'] < ($now ?? time())) {
            return null;
        }
        return $claims;
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    private function post(string $url, array $headers, string $body): array
    {
        if ($this->httpSender !== null) {
            return ($this->httpSender)($url, $headers, $body);
        }
        $headerLines = [];
        foreach ($headers as $k => $v) {
            $headerLines[] = "{$k}: {$v}";
        }
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $headerLines) . "\r\n",
                'content' => $body,
                'timeout' => $this->timeout,
                'ignore_errors' => true,
            ],
        ]);
        $fp = @fopen($url, 'rb', false, $ctx);
        $resBody = '';
        $status = 0;
        if (is_resource($fp)) {
            $meta = stream_get_meta_data($fp);
            $resBody = (string) stream_get_contents($fp);
            fclose($fp);
            $wrapperData = $meta['wrapper_data'] ?? [];
            if (is_array($wrapperData)) {
                foreach ($wrapperData as $line) {
                    if (is_string($line) && preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                        $status = (int) $m[1];
                    }
                }
            }
        }
        return ['status' => $status, 'body' => $resBody];
    }

    private static function b64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
