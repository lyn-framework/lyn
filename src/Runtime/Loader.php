<?php

declare(strict_types=1);

namespace Lyn\Runtime;

use RuntimeException;

/**
 * The bridge between compiled files and the project that compiled them: compiled code calls
 * Loader::requireSymbols() for functions declared in other files, and the registries ask it for
 * components and server functions they haven't seen yet.
 */
final class Loader
{
    private static ?SymbolSource $source = null;

    public static function use(?SymbolSource $source): void
    {
        self::$source = $source;
    }

    public static function source(): ?SymbolSource
    {
        return self::$source;
    }

    /** @param list<string> $fqns */
    public static function requireSymbols(array $fqns): void
    {
        foreach ($fqns as $fqn) {
            if (function_exists($fqn)) {
                continue;
            }
            if (self::$source === null) {
                throw new RuntimeException("{$fqn}() is declared in another .lyn file, but no Lyn project is loaded to find it. Load the files through \\Lyn\\Project");
            }
            self::$source->requireSymbol($fqn);
        }
    }

    public static function loadComponent(string $fqn): bool
    {
        return self::$source !== null && self::$source->loadComponent($fqn);
    }

    public static function loadServerFunction(string $fqn): bool
    {
        return self::$source !== null && self::$source->loadServerFunction($fqn);
    }
}
