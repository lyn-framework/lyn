<?php

declare(strict_types=1);

namespace Lyn\Cache;

use InvalidArgumentException;
use Lyn\Redis\Connection;
use RuntimeException;

/**
 * Keeps values in Redis (or Valkey), for several servers to share. No extension is needed.
 *
 * Every key starts with $prefix, and flush() deletes only those: other things in the same database stay.
 */
final class RedisStore implements Store, Listing
{
    private readonly Connection $redis;

    /** @param string $dsn `redis://[user:password@]host[:port][/database]`; `rediss://` for an encrypted connection */
    public function __construct(
        string $dsn = 'redis://127.0.0.1:6379',
        private readonly string $prefix = 'lyn:cache:',
        float $timeout = 1.5,
    ) {
        if ($prefix === '') {
            throw new InvalidArgumentException('The cache needs a prefix in Redis, such as "shop:", or flush() could delete what others keep there');
        }
        Connection::parseDsn($dsn); // a wrong address is a mistake in the code: say so now, not at the first value
        $this->redis = new Connection($dsn, $timeout);
    }

    public function get(string $key): ?string
    {
        $value = $this->redis->cmd(['GET', $this->prefix . $key]);
        return is_string($value) ? $value : null;
    }

    public function put(string $key, string $value, ?int $seconds): void
    {
        $this->redis->cmd(['SET', $this->prefix . $key, $value, ...($seconds === null ? [] : ['EX', (string) $seconds])]);
    }

    public function forget(string $key): void
    {
        $this->redis->cmd(['DEL', $this->prefix . $key]);
    }

    public function flush(): void
    {
        foreach ($this->scan() as $keys) {
            $this->redis->cmd(['DEL', ...$keys]);
        }
    }

    public function increment(string $key, int $by, ?int $seconds): int
    {
        $full = $this->prefix . $key;
        if ($seconds !== null) {
            $this->redis->cmd(['SET', $full, '0', 'EX', (string) $seconds, 'NX']);
        }
        try {
            $new = (int) $this->redis->cmd(['INCRBY', $full, (string) $by]);
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), 'not an integer')) {
                throw Number::notANumber($key);
            }
            throw $e;
        }
        if ($seconds !== null && $new === $by) {
            // The value ended between the two commands, and INCRBY made one that would stay for ever
            $this->redis->cmd(['EXPIRE', $full, (string) $seconds]);
        }
        return $new;
    }

    public function entries(int $limit): array
    {
        $out = [];
        foreach ($this->scan() as $keys) {
            foreach ($keys as $full) {
                $left = (int) $this->redis->cmd(['TTL', $full]);
                if ($left !== -2) { // -2: gone meanwhile
                    $out[$full] = [ // SCAN may give a key more than once
                        'key' => substr($full, strlen($this->prefix)),
                        'bytes' => (int) $this->redis->cmd(['STRLEN', $full]),
                        'expiresAt' => $left < 0 ? null : time() + $left,
                    ];
                }
                if (count($out) >= $limit) {
                    return array_values($out);
                }
            }
        }
        return array_values($out);
    }

    /** @return iterable<non-empty-list<string>> the full names of this cache's keys, some at a time */
    private function scan(): iterable
    {
        $pattern = addcslashes($this->prefix, '*?[]\\') . '*';
        $cursor = '0';
        do {
            $reply = $this->redis->cmd(['SCAN', $cursor, 'MATCH', $pattern, 'COUNT', '500']);
            if (!is_array($reply) || !is_array($reply[1] ?? null)) {
                throw new RuntimeException('Redis gave an answer to SCAN that is not one');
            }
            $cursor = (string) $reply[0];
            $keys = array_values(array_filter($reply[1], fn (mixed $k): bool => is_string($k) && str_starts_with($k, $this->prefix)));
            if ($keys !== []) {
                yield $keys;
            }
        } while ($cursor !== '0');
    }
}
