<?php

declare(strict_types=1);

namespace Lyn\Auth;

use Closure;

/**
 * Fixed-window rate limiter.
 *
 * Buckets are files under a folder, so that they outlive the request: PHP-FPM, mod_php and `php -S` start every
 * request with nothing in memory, and a limit kept there would never be reached. The folder is the one given
 * to useDirectory(), else the project's cache folder (App sets it), else one in the system's temp folder. Only
 * the command line (tests, scripts, a single long-running worker) keeps buckets in memory by default.
 */
final class RateLimiter
{
    /** @var array<string, array{hits: int, resetAt: int}> */
    private static array $buckets = [];

    private static ?string $storageDir = null;

    /** The most buckets kept in memory (see evictMemory()) */
    public const MAX_MEMORY_BUCKETS = 10000;

    /** Whether useDirectory() chose where buckets live (null there: in memory) */
    private static bool $configured = false;

    private static ?string $defaultDir = null;

    /**
     * Keeps buckets as files in $dir, shared by every PHP process on this machine; null keeps them in memory,
     * which only works when one process answers every request. Several machines need a shared folder.
     */
    public static function useDirectory(?string $dir): void
    {
        self::$storageDir = $dir;
        self::$configured = true;
        if ($dir !== null && !is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
    }

    /** The folder to use when useDirectory() wasn't called (App passes the project's cache folder). */
    public static function useDefaultDirectory(?string $dir): void
    {
        self::$defaultDir = $dir;
    }

    /** Where buckets live: a folder, or null for memory. */
    public static function directory(): ?string
    {
        if (self::$configured) {
            return self::$storageDir;
        }
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            return null;
        }
        $dir = self::$defaultDir ?? \Lyn\Runtime\PrivateDir::temp('ratelimit') . '/'
            . substr(hash('sha256', (string) ($_SERVER['DOCUMENT_ROOT'] ?? getcwd())), 0, 16);
        if (!is_dir($dir)) {
            // Only this user: in a shared temp folder, another account could otherwise reset or fill the counts
            @mkdir($dir, 0700, true);
        }
        return $dir;
    }

    /**
     * The part of an address to count by: an IPv6 visitor has a /64 network, 2^64 addresses to send each request
     * from, so it counts as one. An IPv4 address, also written as ::ffff:1.2.3.4, as it is.
     */
    public static function addressKey(string $ip): string
    {
        $bytes = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? inet_pton($ip) : false;
        if ($bytes === false) {
            return $ip;
        }
        if (str_starts_with($bytes, str_repeat("\0", 10) . "\xFF\xFF")) {
            return (string) inet_ntop(substr($bytes, 12));
        }
        return $bytes === inet_pton('::1') ? '::1' : inet_ntop(substr($bytes, 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    /**
     * Records a hit for $key and returns the new hit count (atomic under flock when file-backed).
     */
    public static function hit(string $key, int $decaySeconds = 60, ?int $now = null): int
    {
        $now ??= time();
        if (self::directory() !== null) {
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
        if (count(self::$buckets) > self::MAX_MEMORY_BUCKETS) {
            self::evictMemory($now);
        }
        return $bucket['hits'];
    }

    /**
     * Keeps the in-memory store (a long-running worker) bounded: one bucket per visitor would otherwise grow
     * without end. Expired buckets go first; if that isn't enough, the oldest, which only resets their counts.
     */
    private static function evictMemory(int $now): void
    {
        foreach (self::$buckets as $k => $b) {
            if ($b['resetAt'] <= $now) {
                unset(self::$buckets[$k]);
            }
        }
        $over = count(self::$buckets) - self::MAX_MEMORY_BUCKETS;
        if ($over > 0) {
            // Arrays keep insertion order: the first keys are the buckets made longest ago
            self::$buckets = array_slice(self::$buckets, $over, null, true);
        }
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
        if (self::directory() !== null) {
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
        if (self::directory() !== null) {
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
        self::$configured = false;
        self::$defaultDir = null;
    }

    /** @return array{hits: int, resetAt: int}|null */
    private static function read(string $key, int $now): ?array
    {
        if (self::directory() !== null) {
            $file = self::bucketFile($key);
            if (!is_file($file)) {
                return null;
            }
            // Under a shared lock: a hit being recorded empties the file first, and an empty one reads as no hits at all
            $fp = @fopen($file, 'rb');
            if ($fp === false) {
                return null;
            }
            flock($fp, LOCK_SH);
            $data = json_decode((string) stream_get_contents($fp), true);
            fclose($fp);
            if (!is_array($data) || !isset($data['hits'], $data['resetAt'])) {
                return null;
            }
            if ((int) $data['resetAt'] <= $now) {
                return null; // (removeExpired() deletes it: by now the file may hold a new window's count)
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
        if (self::directory() !== null) {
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
        if (random_int(1, 1000) === 1) {
            self::removeExpired($now);
        }
        $file = self::bucketFile($key);
        $fp = self::openLocked($file);
        try {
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

    /**
     * Opens a bucket and locks it. While this waited for the lock the file may have been deleted (clear(), an ended
     * window): a hit written to the old one would be lost, so then it starts over with the file that has the name now.
     *
     * @return resource
     */
    private static function openLocked(string $file)
    {
        for ($try = 0; $try < 100; $try++) {
            $fp = fopen($file, 'c+b');
            if ($fp === false || !flock($fp, LOCK_EX)) {
                break;
            }
            if (DIRECTORY_SEPARATOR === '\\') {
                return $fp; // Windows doesn't delete a file that is open
            }
            clearstatcache(true, $file);
            $named = @stat($file);
            $open = fstat($fp);
            if ($named !== false && $open !== false && $named['ino'] === $open['ino'] && $named['dev'] === $open['dev']) {
                return $fp;
            }
            fclose($fp);
        }
        throw new \RuntimeException("Could not open rate-limit bucket: {$file}");
    }

    /** Deletes buckets whose window has ended, now and then: one file per visitor would otherwise pile up. */
    private static function removeExpired(int $now): void
    {
        foreach (glob(rtrim((string) self::directory(), '/\\') . DIRECTORY_SEPARATOR . 'rl_*.json') ?: [] as $file) {
            // Read and deleted under its lock: one that is locked now is in use, and may be empty for a moment
            $fp = @fopen($file, 'rb');
            if ($fp === false) {
                continue;
            }
            if (flock($fp, LOCK_EX | LOCK_NB)) {
                $data = json_decode((string) stream_get_contents($fp), true);
                if (!is_array($data) || (int) ($data['resetAt'] ?? 0) <= $now) {
                    @unlink($file);
                }
            }
            fclose($fp);
        }
    }

    private static function bucketFile(string $key): string
    {
        return rtrim((string) self::directory(), '/\\') . DIRECTORY_SEPARATOR . 'rl_' . hash('sha256', $key) . '.json';
    }
}
