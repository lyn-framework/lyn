<?php

declare(strict_types=1);

namespace Lyn\Storage;

/**
 * Common storage disk interface implemented by `LocalDisk` and `S3Disk` (AWS S3, Cloudflare R2, MinIO).
 */
interface DiskInterface
{
    /**
     * Stores raw `$contents` at `$path`.
     *
     * @param array<string, string> $metadata Optional headers/metadata (e.g. `Content-Type`, `Cache-Control`)
     */
    public function put(string $path, string $contents, array $metadata = []): bool;

    /** Returns raw file contents, or `null` if not found. */
    public function get(string $path): ?string;

    /** Checks whether a file exists at `$path`. */
    public function exists(string $path): bool;

    /** Returns file size in bytes, or `null` if not found. */
    public function size(string $path): ?int;

    /** Deletes `$path` and returns `true` if deleted or already absent. */
    public function delete(string $path): bool;

    /**
     * Lists relative file paths under `$prefix`.
     *
     * @return list<string>
     */
    public function list(string $prefix = ''): array;

    /** Returns the public URL for `$path`. */
    public function url(string $path): string;

    /**
     * Returns a time-limited signed URL for `$path` (`GET` download or `PUT` direct browser upload).
     */
    public function temporaryUrl(string $path, int $ttlSeconds = 900, string $method = 'GET'): string;
}
