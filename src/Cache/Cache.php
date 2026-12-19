<?php

declare(strict_types=1);

namespace Lyn\Cache;

use Closure;
use InvalidArgumentException;
use JsonException;
use Lyn\Runtime\PrivateDir;
use Throwable;

/**
 * Keeps the results of slow work for a while.
 *
 *     $rates = Cache::remember('fx:usd', 300, fn () => fetch_rates());
 *     Cache::forget('fx:usd');
 *
 * Values are kept as JSON: strings, numbers, booleans and arrays of them. You get arrays and not objects back, on the
 * first call too. The default store is files in the project's cache folder; in Laravel, the app's own cache.
 *
 * A key names one value for every visitor: put what the value depends on (the user's id, the language) in the key.
 */
final class Cache
{
    private static ?Store $store = null;

    /** Whether a use...() call or fake() chose the store */
    private static bool $chosen = false;

    /** @var (Closure(): Store)|null */
    private static ?Closure $default = null;

    /** Whether this process has written to the error log that the store fails */
    private static bool $reported = false;

    /**
     * What is kept under $key, or the result of $make, which is then kept for $seconds (null: until it is forgotten).
     *
     * An exception in $make goes to the caller and nothing is kept; nor is null. When the store can't be reached,
     * $make runs every time.
     *
     * @param callable(): mixed $make
     */
    public static function remember(string $key, ?int $seconds, callable $make): mixed
    {
        $kept = self::get($key);
        if ($kept !== null) {
            return $kept;
        }
        $value = $make();
        if ($value === null) {
            return null;
        }
        $text = self::encode($key, $value);
        self::write($key, $text, $seconds);
        return self::decode($text); // what the next call gets too
    }

    /** What is kept under $key, or $default when there is nothing or the store can't be reached. */
    public static function get(string $key, mixed $default = null): mixed
    {
        $text = self::attempt(static fn (): ?string => self::store()->get($key), null);
        return ($text === null ? null : self::decode($text)) ?? $default;
    }

    public static function has(string $key): bool
    {
        return self::get($key) !== null;
    }

    /**
     * Keeps $value under $key for $seconds, or until it is forgotten when $seconds is null. 0 seconds or fewer forgets
     * it, and so does the value null.
     *
     * @return bool false when the store couldn't take it
     */
    public static function put(string $key, mixed $value, ?int $seconds = null): bool
    {
        return $value === null ? self::forget($key) : self::write($key, self::encode($key, $value), $seconds);
    }

    /**
     * Deletes what is under $key: call it after the change that makes the value old.
     *
     * @return bool false when the store couldn't be reached, so the old value may still be there
     */
    public static function forget(string $key): bool
    {
        return self::attempt(static function () use ($key): bool {
            self::store()->forget($key);
            return true;
        }, false);
    }

    /** Deletes everything this cache keeps; false when the store couldn't be reached. */
    public static function flush(): bool
    {
        return self::attempt(static function (): bool {
            self::store()->flush();
            return true;
        }, false);
    }

    /**
     * Adds $by to the whole number under $key and gives the new one. It counts right when many requests add at once.
     * A new number gets $seconds; one that is there keeps its time.
     *
     * @throws Throwable when the store can't be reached: a count nobody kept must not look like one
     */
    public static function increment(string $key, int $by = 1, ?int $seconds = null): int
    {
        if ($seconds !== null && $seconds < 1) {
            throw new InvalidArgumentException('seconds must be >= 1, or null');
        }
        return self::store()->increment($key, $by, $seconds);
    }

    /** Files in $dir, which only this account can read. Keep it out of the web root. */
    public static function useFiles(string $dir): FileStore
    {
        return self::useStore(new FileStore($dir));
    }

    /** Redis or Valkey, for several servers: `redis://:password@10.0.0.5:6379/0`, `rediss://` for TLS. */
    public static function useRedis(string $dsn = 'redis://127.0.0.1:6379', string $prefix = 'lyn:cache:'): RedisStore
    {
        return self::useStore(new RedisStore($dsn, $prefix));
    }

    /** The memory PHP-FPM's workers share (ext-apcu), for one server. */
    public static function useApcu(string $prefix = 'lyn:cache:'): ApcuStore
    {
        return self::useStore(new ApcuStore($prefix));
    }

    /**
     * Any store, such as one of your own.
     *
     * @template T of Store
     * @param T $store
     * @return T
     */
    public static function useStore(Store $store): Store
    {
        self::$store = $store;
        self::$chosen = true;
        return $store;
    }

    /** An empty cache in memory, for a test. */
    public static function fake(): ArrayStore
    {
        return self::useStore(new ArrayStore());
    }

    /**
     * The store to use when none was chosen.
     *
     * @internal App and Laravel's service provider set it
     * @param (Closure(): Store)|null $make
     */
    public static function useDefault(?Closure $make): void
    {
        self::$default = $make;
        if (!self::$chosen) {
            self::$store = null;
        }
    }

    public static function store(): Store
    {
        return self::$store ??= self::$default !== null
            ? (self::$default)()
            : new FileStore(PrivateDir::temp('cache') . '/' . substr(hash('sha256', (string) getcwd()), 0, 16));
    }

    /** Back to the default store (its values stay). */
    public static function reset(): void
    {
        self::$store = null;
        self::$chosen = false;
        self::$reported = false;
    }

    private static function write(string $key, string $text, ?int $seconds): bool
    {
        if ($seconds !== null && $seconds < 1) {
            return self::forget($key);
        }
        return self::attempt(static function () use ($key, $text, $seconds): bool {
            self::store()->put($key, $text, $seconds);
            return true;
        }, false);
    }

    private static function encode(string $key, mixed $value): string
    {
        self::refuseObjects($key, $value);
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $e) {
            throw new InvalidArgumentException("The value for the cache key '{$key}' can't be kept as JSON: {$e->getMessage()}", 0, $e);
        }
    }

    private static function decode(string $text): mixed
    {
        return json_decode($text, true);
    }

    private static function refuseObjects(string $key, mixed $value): void
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (!is_scalar($item)) {
                    self::refuseObjects($key, $item);
                }
            }
        } elseif (!is_scalar($value) && $value !== null) {
            throw new InvalidArgumentException("The value for the cache key '{$key}' holds " . get_debug_type($value)
                . ', but the cache keeps strings, numbers, booleans and arrays: give it the data, such as $model->toArray()');
        }
    }

    /**
     * Runs $fn; a store that fails makes pages slower, not broken. The error log says so once per process.
     *
     * @template T
     * @param Closure(): T $fn
     * @param T $otherwise
     * @return T
     */
    private static function attempt(Closure $fn, mixed $otherwise): mixed
    {
        try {
            return $fn();
        } catch (Throwable $e) {
            if (!self::$reported) {
                self::$reported = true;
                error_log('Lyn cache: ' . $e->getMessage());
            }
            return $otherwise;
        }
    }
}
