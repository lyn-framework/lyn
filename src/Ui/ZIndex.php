<?php

declare(strict_types=1);

namespace Lyn\Ui;

use InvalidArgumentException;

/**
 * Semantic Z-Index & stacking-layer manager for modals, drawers, dropdowns, popovers, toasts, and tooltips.
 *
 * Works identically on the server (PHP SSR via `ZIndex` / `z_index*()`) and in the browser (tree-shaken
 * `z_index()`, `z_index_next()`, `z_index_current()`, `z_index_release()` in `runtime/php.js`).
 */
final class ZIndex
{
    /** @var array<string, int> */
    public const DEFAULT_LAYERS = [
        'base' => 0,
        'sticky' => 100,
        'dropdown' => 200,
        'overlay' => 300,
        'drawer' => 400,
        'modal' => 500,
        'popover' => 600,
        'toast' => 700,
        'tooltip' => 800,
    ];

    /** @var array<string, int> */
    private static array $layers = self::DEFAULT_LAYERS;

    /** @var array<string, list<int>> active allocated z-index stacks per layer */
    private static array $stacks = [];

    /**
     * Merges (or replaces) named z-index layers.
     *
     * @param array<string, int> $layers
     */
    public static function configure(array $layers, bool $replace = false): void
    {
        $base = $replace ? [] : self::$layers;
        foreach ($layers as $name => $value) {
            $clean = strtolower(trim($name));
            if ($clean === '' || !preg_match('/^[a-z][a-z0-9_-]*$/', $clean)) {
                throw new InvalidArgumentException("Invalid z-index layer name: '{$name}'");
            }
            $base[$clean] = $value;
        }
        self::$layers = $base;
    }

    /** @return array<string, int> */
    public static function layers(): array
    {
        return self::$layers;
    }

    /**
     * Returns the base z-index for a named layer plus an optional offset.
     */
    public static function layer(string $name = 'base', int $offset = 0): int
    {
        $key = strtolower(trim($name));
        if (!array_key_exists($key, self::$layers)) {
            throw new InvalidArgumentException(
                "Unknown z-index layer '{$name}'. Known layers: " . implode(', ', array_keys(self::$layers))
            );
        }
        return self::$layers[$key] + $offset;
    }

    /**
     * Allocates and pushes the next top z-index for $layer (e.g. for nested modals/drawers).
     */
    public static function next(string $layer = 'modal'): int
    {
        $base = self::layer($layer);
        $key = strtolower(trim($layer));
        $stack = self::$stacks[$key] ?? [];
        $top = $stack === [] ? $base : max($stack);
        $next = $top + 1;
        $stack[] = $next;
        self::$stacks[$key] = $stack;
        return $next;
    }

    /**
     * Returns the current highest active z-index in $layer, or its base value when empty.
     */
    public static function current(string $layer = 'modal'): int
    {
        $base = self::layer($layer);
        $key = strtolower(trim($layer));
        $stack = self::$stacks[$key] ?? [];
        return $stack === [] ? $base : max($stack);
    }

    /**
     * Releases a previously allocated z-index from $layer's stack (returns true if removed).
     */
    public static function release(string $layer, int $value): bool
    {
        self::layer($layer); // validate layer name
        $key = strtolower(trim($layer));
        $stack = self::$stacks[$key] ?? [];
        $idx = array_search($value, $stack, true);
        if ($idx === false) {
            return false;
        }
        array_splice($stack, (int) $idx, 1);
        self::$stacks[$key] = $stack;
        return true;
    }

    /** @return list<int> */
    public static function stack(string $layer): array
    {
        self::layer($layer);
        return self::$stacks[strtolower(trim($layer))] ?? [];
    }

    /**
     * Emits CSS custom properties for all configured layers (e.g. `:root{--z-base:0;--z-modal:500;...}`).
     */
    public static function cssVars(string $selector = ':root'): string
    {
        $parts = [];
        foreach (self::$layers as $name => $val) {
            $parts[] = "--z-{$name}:{$val}";
        }
        return $selector . '{' . implode(';', $parts) . '}';
    }

    public static function reset(): void
    {
        self::$layers = self::DEFAULT_LAYERS;
        self::$stacks = [];
    }
}
