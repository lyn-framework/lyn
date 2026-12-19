<?php

declare(strict_types=1);

namespace Lyn\Cache;

use Closure;

/**
 * Keeps values in the Laravel app's own cache (config/cache.php). Lyn uses it by itself inside Laravel.
 *
 * Laravel's stores can only delete everything or one key, so the keys hold a word that flush() changes: the app's
 * other values stay, and Lyn's old ones are never read again and end with their time.
 */
final class LaravelStore implements Store
{
    private const VERSION = 'lyn:cache:version';

    /** @param Closure(): \Illuminate\Contracts\Cache\Repository $cache asked for at each use (Octane replaces it) */
    public function __construct(private readonly Closure $cache)
    {
    }

    public function get(string $key): ?string
    {
        $value = ($this->cache)()->get($this->key($key));
        return is_string($value) || is_int($value) ? (string) $value : null;
    }

    public function put(string $key, string $value, ?int $seconds): void
    {
        // A whole number is kept as one: some of Laravel's stores can't add to text
        $int = filter_var($value, FILTER_VALIDATE_INT);
        $kept = $int !== false && (string) $int === $value ? $int : $value;
        $cache = ($this->cache)();
        $seconds === null ? $cache->forever($this->key($key), $kept) : $cache->put($this->key($key), $kept, $seconds);
    }

    public function forget(string $key): void
    {
        ($this->cache)()->forget($this->key($key));
    }

    public function flush(): void
    {
        $cache = ($this->cache)();
        $cache->forever(self::VERSION, bin2hex(random_bytes(8)));
    }

    public function increment(string $key, int $by, ?int $seconds): int
    {
        $cache = ($this->cache)();
        $full = $this->key($key);
        if ($seconds === null) {
            $cache->add($full, 0);
        } else {
            $cache->add($full, 0, $seconds);
        }
        $old = $cache->get($full);
        if ($old !== null && filter_var($old, FILTER_VALIDATE_INT) === false) {
            throw Number::notANumber($key);
        }
        return (int) $cache->increment($full, $by);
    }

    private function key(string $key): string
    {
        $version = ($this->cache)()->get(self::VERSION);
        return 'lyn:cache:' . (is_string($version) ? $version : '0') . ':' . $key;
    }
}
