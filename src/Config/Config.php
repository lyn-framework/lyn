<?php

declare(strict_types=1);

namespace Lyn\Config;

/**
 * Lightweight dot-notation configuration repository.
 *
 *     Config::set('app.name', 'Acme');
 *     Config::get('app.name'); // 'Acme'
 */
final class Config
{
    /** @var array<string, mixed> */
    private static array $items = [];

    /**
     * Loads a PHP config file (returning an array) or a directory of PHP config files
     * where each filename becomes the top-level key (e.g. config/db.php => 'db.*').
     */
    public static function load(string $path, ?string $prefix = null): void
    {
        if (is_dir($path)) {
            $files = glob(rtrim($path, '/\\') . '/*.php') ?: [];
            sort($files);
            foreach ($files as $file) {
                $name = basename($file, '.php');
                $data = require $file;
                if (is_array($data)) {
                    $key = $prefix !== null ? "{$prefix}.{$name}" : $name;
                    self::set($key, $data);
                }
            }
            return;
        }
        if (is_file($path)) {
            $data = require $path;
            if (is_array($data)) {
                if ($prefix !== null) {
                    self::set($prefix, $data);
                } else {
                    self::merge($data);
                }
            }
        }
    }

    /** @param array<string, mixed> $values */
    public static function merge(array $values): void
    {
        self::$items = array_replace_recursive(self::$items, $values);
    }

    public static function set(string $key, mixed $value): void
    {
        $segments = explode('.', $key);
        $ref = &self::$items;
        foreach ($segments as $i => $segment) {
            if ($i === count($segments) - 1) {
                $ref[$segment] = $value;
            } else {
                if (!isset($ref[$segment]) || !is_array($ref[$segment])) {
                    $ref[$segment] = [];
                }
                $ref = &$ref[$segment];
            }
        }
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $segments = explode('.', $key);
        $cur = self::$items;
        foreach ($segments as $segment) {
            if (!is_array($cur) || !array_key_exists($segment, $cur)) {
                return $default;
            }
            $cur = $cur[$segment];
        }
        return $cur;
    }

    public static function has(string $key): bool
    {
        $segments = explode('.', $key);
        $cur = self::$items;
        foreach ($segments as $segment) {
            if (!is_array($cur) || !array_key_exists($segment, $cur)) {
                return false;
            }
            $cur = $cur[$segment];
        }
        return true;
    }

    /** @return array<string, mixed> */
    public static function all(): array
    {
        return self::$items;
    }

    public static function reset(): void
    {
        self::$items = [];
    }
}
