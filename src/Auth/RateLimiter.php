<?php

declare(strict_types=1);

namespace Lyn\Auth;

use Closure;

/**
 * Fixed-window rate limiter with in-memory storage (and optional file persistence across PHP-FPM workers).
 */
final class RateLimiter
{
    /** @var array<string, array{hits: int, resetAt: int}> */
    private static array $buckets = [];

    private static ?string $storageDir = null;

    /** Enables file-backed rate-limit buckets (shared across PHP-FPM workers). */
    public static function useDirectory(?string $dir): void
    {
        self::$storageDir = $dir;
        if ($dir !== null && !is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
    }

    /**
     * Records a hit for $key and returns the new hit count (atomic under flock when file-backed).
     */
    public static function hit(string $key, int $decaySeconds = 60, ?int $now = null): int
    {
        $now ??= time();
        if (self::$storageDir !== null) {
            return self::withLockedBucket($key, $now, static function (?array $bucket) use ($now, $decaySeconds): array {
                if ($bucket === null || $bucket['resetAt'] <= $now) {
                    $bucket = ['hits' => 1, 'resetAt' => $now + max(1, $decaySeconds)];
                } else {
                    $bucket['hits']++;
                }
                return [$bucket, $bucket['hits']];
            });
        }

        $bucket = self::read($key, $now);
        if ($bucket === null || $bucket['resetAt'] <= $now) {
            $bucket = ['hits' => 1, 'resetAt' => $now + max(1, $decaySeconds)];
        } else {
            $bucket['hits']++;
        }
        self::$buckets[$key] = $bucket;
        return $bucket['hits'];
    }

    public static function tooManyAttempts(string $key, int $maxAttempts, ?int $now = null): bool
    {
        $now ??= time();
        $bucket = self::read($key, $now);
        if ($bucket === null || $bucket['resetAt'] <= $now) {
            return false;
        }
        return $bucket['hits'] >= $maxAttempts;
    }

    public static function remaining(string $key, int $maxAttempts, ?int $now = null): int
    {
        $now ??= time();
        $bucket = self::read($key, $now);
        if ($bucket === null || $bucket['resetAt'] <= $now) {
            return max(0, $maxAttempts);
        }
        return max(0, $maxAttempts - $bucket['hits']);
    }

    public static function availableIn(string $key, ?int $now = null): int
    {
        $now ??= time();
        $bucket = self::read($key, $now);
        if ($bucket === null || $bucket['resetAt'] <= $now) {
            return 0;
        }
        return max(0, $bucket['resetAt'] - $now);
    }

    /**
     * Atomically checks and hits (under flock when file-backed). Returns true if allowed, false if rate-limited.
     *
     * @param (Closure(): mixed)|null $callback executed only if allowed
     */
    public static function attempt(string $key, int $maxAttempts, int $decaySeconds = 60, ?Closure $callback = null, ?int $now = null): bool
    {
        $now ??= time();
        if (self::$storageDir !== null) {
            $allowed = self::withLockedBucket($key, $now, static function (?array $bucket) use ($now, $maxAttempts, $decaySeconds): array {
                if ($bucket !== null && $bucket['resetAt'] > $now && $bucket['hits'] >= $maxAttempts) {
                    return [$bucket, false];
                }
                if ($bucket === null || $bucket['resetAt'] <= $now) {
                    $bucket = ['hits' => 1, 'resetAt' => $now + max(1, $decaySeconds)];
                } else {
                    $bucket['hits']++;
                }
                return [$bucket, true];
            });
            if (!$allowed) {
                return false;
            }
            if ($callback !== null) {
                $callback();
            }
            return true;
        }

        if (self::tooManyAttempts($key, $maxAttempts, $now)) {
            return false;
        }
        self::hit($key, $decaySeconds, $now);
        if ($callback !== null) {
            $callback();
        }
        return true;
    }

    public static function clear(string $key): void
    {
        unset(self::$buckets[$key]);
        if (self::$storageDir !== null) {
            $file = self::bucketFile($key);
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    public static function reset(): void
    {
        self::$buckets = [];
        self::$storageDir = null;
    }

    /** @return array{hits: int, resetAt: int}|null */
    private static function read(string $key, int $now): ?array
    {
        if (self::$storageDir !== null) {
            $file = self::bucketFile($key);
            if (!is_file($file)) {
                return null;
            }
            $raw = @file_get_contents($file);
            if ($raw === false) {
                return null;
            }
            $data = json_decode($raw, true);
            if (!is_array($data) || !isset($data['hits'], $data['resetAt'])) {
                return null;
            }
            if ((int) $data['resetAt'] <= $now) {
                @unlink($file);
                return null;
            }
            return ['hits' => (int) $data['hits'], 'resetAt' => (int) $data['resetAt']];
        }

        $bucket = self::$buckets[$key] ?? null;
        if ($bucket !== null && $bucket['resetAt'] <= $now) {
            unset(self::$buckets[$key]);
            return null;
        }
        return $bucket;
    }

    /** @param array{hits: int, resetAt: int} $bucket */
    private static function write(string $key, array $bucket): void
    {
        if (self::$storageDir !== null) {
            file_put_contents(self::bucketFile($key), json_encode($bucket), LOCK_EX);
            return;
        }
        self::$buckets[$key] = $bucket;
    }

    /**
     * Performs an atomic read-modify-write on a file-backed bucket under an exclusive flock.
     *
     * @template T
     * @param Closure(?array{hits: int, resetAt: int}): array{0: array{hits: int, resetAt: int}, 1: T} $fn
     * @return T
     */
    private static function withLockedBucket(string $key, int $now, Closure $fn): mixed
    {
        $file = self::bucketFile($key);
        $fp = fopen($file, 'c+b');
        if ($fp === false) {
            throw new \RuntimeException("Could not open rate-limit bucket: {$file}");
        }
        try {
            flock($fp, LOCK_EX);
            $raw = stream_get_contents($fp);
            $bucket = null;
            if (is_string($raw) && $raw !== '') {
                $data = json_decode($raw, true);
                if (is_array($data) && isset($data['hits'], $data['resetAt']) && (int) $data['resetAt'] > $now) {
                    $bucket = ['hits' => (int) $data['hits'], 'resetAt' => (int) $data['resetAt']];
                }
            }
            [$nextBucket, $result] = $fn($bucket);
            rewind($fp);
            ftruncate($fp, 0);
            fwrite($fp, (string) json_encode($nextBucket));
            fflush($fp);
            return $result;
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    private static function bucketFile(string $key): string
    {
        return rtrim((string) self::$storageDir, '/\\') . DIRECTORY_SEPARATOR . 'rl_' . hash('sha256', $key) . '.json';
    }
}
