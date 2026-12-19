<?php

declare(strict_types=1);

namespace Lyn\Cache;

use APCUIterator;
use InvalidArgumentException;
use RuntimeException;

/**
 * Keeps values in the memory the PHP-FPM workers of one machine share (ext-apcu): the fastest for one server. They
 * are gone when PHP-FPM restarts, and the command line doesn't see them.
 */
final class ApcuStore implements Store, Listing
{
    public function __construct(private readonly string $prefix = 'lyn:cache:')
    {
        if ($prefix === '') {
            throw new InvalidArgumentException('The cache needs a prefix in APCu, such as "shop:", or flush() could delete what others keep there');
        }
        if (!function_exists('apcu_enabled') || !apcu_enabled()) {
            throw new RuntimeException('APCu is not available here: install ext-apcu (and set apc.enable_cli=1 to use it on the command line)');
        }
    }

    public function get(string $key): ?string
    {
        $value = apcu_fetch($this->prefix . $key, $found);
        return $found && (is_int($value) || is_string($value)) ? (string) $value : null;
    }

    public function put(string $key, string $value, ?int $seconds): void
    {
        // A whole number is kept as one, because apcu_inc() can't add to text
        $int = filter_var($value, FILTER_VALIDATE_INT);
        if (!apcu_store($this->prefix . $key, $int !== false && (string) $int === $value ? $int : $value, $seconds ?? 0)) {
            throw new RuntimeException('APCu has no room for the value (see apc.shm_size)');
        }
    }

    public function forget(string $key): void
    {
        apcu_delete($this->prefix . $key);
    }

    public function flush(): void
    {
        apcu_delete(new APCUIterator('/^' . preg_quote($this->prefix, '/') . '/', APC_ITER_KEY));
    }

    public function increment(string $key, int $by, ?int $seconds): int
    {
        $full = $this->prefix . $key;
        $old = apcu_fetch($full, $found);
        if ($found && !is_int($old)) {
            throw Number::notANumber($key);
        }
        $new = apcu_inc($full, $by, $ok, $seconds ?? 0);
        if (!$ok || !is_int($new)) {
            throw new RuntimeException("APCu couldn't add to the cache value '{$key}'");
        }
        return $new;
    }

    public function entries(int $limit): array
    {
        $out = [];
        $found = new APCUIterator('/^' . preg_quote($this->prefix, '/') . '/', APC_ITER_KEY | APC_ITER_VALUE | APC_ITER_TTL | APC_ITER_CTIME);
        foreach ($found as $item) {
            $ttl = (int) $item['ttl'];
            $ends = $ttl > 0 ? (int) $item['creation_time'] + $ttl : null;
            if ($ends === null || $ends > time()) {
                $out[] = [
                    'key' => substr((string) $item['key'], strlen($this->prefix)),
                    'bytes' => strlen((string) $item['value']),
                    'expiresAt' => $ends,
                ];
            }
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }
}
