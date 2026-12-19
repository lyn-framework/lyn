<?php

declare(strict_types=1);

namespace Lyn\Cache;

use Closure;
use InvalidArgumentException;

/**
 * Keeps values in this process: for tests, scripts and workers. Under PHP-FPM, mod_php and `php -S` every request
 * starts with nothing in memory, so there it only saves work within one request.
 */
final class ArrayStore implements Store, Listing
{
    /** @var array<string, array{0: string, 1: ?int}> text and the time it ends */
    private array $items = [];

    /** @var Closure(): int */
    private readonly Closure $clock;

    /** @param ?Closure(): int $clock the time now, in seconds (for tests) */
    public function __construct(private readonly int $maxItems = 10_000, ?Closure $clock = null)
    {
        if ($maxItems < 1) {
            throw new InvalidArgumentException('maxItems must be >= 1');
        }
        $this->clock = $clock ?? time(...);
    }

    public function get(string $key): ?string
    {
        $item = $this->items[$key] ?? null;
        if ($item === null) {
            return null;
        }
        if ($item[1] !== null && $item[1] <= ($this->clock)()) {
            unset($this->items[$key]);
            return null;
        }
        return $item[0];
    }

    public function put(string $key, string $value, ?int $seconds): void
    {
        unset($this->items[$key]); // to the end: the first ones are the oldest
        if (count($this->items) >= $this->maxItems) {
            $this->makeRoom();
        }
        $this->items[$key] = [$value, $seconds === null ? null : ($this->clock)() + $seconds];
    }

    public function forget(string $key): void
    {
        unset($this->items[$key]);
    }

    public function flush(): void
    {
        $this->items = [];
    }

    public function increment(string $key, int $by, ?int $seconds): int
    {
        $old = $this->get($key);
        if ($old === null) {
            $this->put($key, (string) $by, $seconds);
            return $by;
        }
        $new = Number::add($old, $by, $key);
        $this->items[$key][0] = (string) $new;
        return $new;
    }

    public function entries(int $limit): array
    {
        $out = [];
        foreach (array_keys($this->items) as $key) {
            $key = (string) $key;
            $text = $this->get($key);
            if ($text !== null) {
                $out[] = ['key' => $key, 'bytes' => strlen($text), 'expiresAt' => $this->items[$key][1]];
            }
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /** Drops what is over, and when that isn't enough the tenth that was put first. */
    private function makeRoom(): void
    {
        $now = ($this->clock)();
        $this->items = array_filter($this->items, static fn (array $i): bool => $i[1] === null || $i[1] > $now);
        if (count($this->items) >= $this->maxItems) {
            $this->items = array_slice($this->items, max(1, intdiv($this->maxItems, 10)), null, true);
        }
    }
}
