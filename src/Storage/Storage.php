<?php

declare(strict_types=1);

namespace Lyn\Storage;

use InvalidArgumentException;

/**
 * Multi-disk file storage manager supporting `LocalDisk` and S3-compatible `S3Disk` (AWS S3, R2, MinIO).
 *
 *     Storage::configure([
 *         'local' => new LocalDisk(__DIR__ . '/storage', '/storage', signingKey: env('APP_KEY')),
 *         's3'    => new S3Disk(bucket: 'uploads', region: 'auto', accessKey: ..., secretKey: ..., endpoint: ...),
 *     ], default: 'local');
 */
final class Storage
{
    /** @var array<string, DiskInterface> */
    private static array $disks = [];
    private static string $default = 'local';

    /** @param array<string, DiskInterface> $disks */
    public static function configure(array $disks, string $default = 'local'): void
    {
        foreach ($disks as $name => $disk) {
            self::$disks[$name] = $disk;
        }
        self::$default = $default;
    }

    public static function register(string $name, DiskInterface $disk, bool $makeDefault = false): void
    {
        self::$disks[$name] = $disk;
        if ($makeDefault) {
            self::$default = $name;
        }
    }

    /** Creates an isolated temporary `LocalDisk` for tests and sets it as active. */
    public static function fake(string $disk = 'local', string $signingKey = 'test-signing-key'): LocalDisk
    {
        $dir = sys_get_temp_dir() . '/lyn_storage_fake_' . bin2hex(random_bytes(5));
        @mkdir($dir, 0777, true);
        $d = new LocalDisk($dir, '/storage', $signingKey);
        self::$disks[$disk] = $d;
        self::$default = $disk;
        return $d;
    }

    public static function disk(?string $name = null): DiskInterface
    {
        $key = $name ?? self::$default;
        if (isset(self::$disks[$key])) {
            return self::$disks[$key];
        }
        if ($key === 'local') {
            return self::$disks['local'] = new LocalDisk(self::defaultRoot());
        }
        throw new InvalidArgumentException("Storage disk '{$key}' is not configured");
    }

    /** @param array<string, string> $metadata */
    public static function put(string $path, string $contents, array $metadata = [], ?string $disk = null): bool
    {
        return self::disk($disk)->put($path, $contents, $metadata);
    }

    public static function get(string $path, ?string $disk = null): ?string
    {
        return self::disk($disk)->get($path);
    }

    public static function exists(string $path, ?string $disk = null): bool
    {
        return self::disk($disk)->exists($path);
    }

    public static function size(string $path, ?string $disk = null): ?int
    {
        return self::disk($disk)->size($path);
    }

    public static function delete(string $path, ?string $disk = null): bool
    {
        return self::disk($disk)->delete($path);
    }

    /** @return list<string> */
    public static function list(string $prefix = '', ?string $disk = null): array
    {
        return self::disk($disk)->list($prefix);
    }

    public static function url(string $path, ?string $disk = null): string
    {
        return self::disk($disk)->url($path);
    }

    public static function temporaryUrl(string $path, int $ttlSeconds = 900, string $method = 'GET', ?string $disk = null): string
    {
        return self::disk($disk)->temporaryUrl($path, $ttlSeconds, $method);
    }

    /**
     * Where the 'local' disk keeps files when none is configured: <project>/storage, beside public/ and never
     * inside it. Under PHP-FPM or Apache the working directory is public/, and a folder there is served by the
     * web server as it is: an uploaded .php file would run. To serve uploads, configure a LocalDisk yourself.
     */
    public static function defaultRoot(): string
    {
        $source = \Lyn\Runtime\Loader::source();
        if ($source instanceof \Lyn\Project && $source->basePath() !== '') {
            return $source->basePath() . '/storage';
        }
        $cwd = getcwd() ?: '.';
        return (basename($cwd) === 'public' ? dirname($cwd) : $cwd) . '/storage';
    }

    public static function reset(): void
    {
        self::$disks = [];
        self::$default = 'local';
    }
}
