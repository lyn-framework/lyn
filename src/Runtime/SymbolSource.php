<?php

declare(strict_types=1);

namespace Lyn\Runtime;

/**
 * Loads the compiled files that declare components and functions, on demand (PHP can't autoload functions).
 */
interface SymbolSource
{
    /** Loads the file declaring $fqn, or throws if no file declares it (or that file has a compile error). */
    public function requireSymbol(string $fqn): void;

    /** Loads the file declaring the component $fqn; false if there is no such component. */
    public function loadComponent(string $fqn): bool;

    /**
     * Loads and registers $fqn as a server function if, and only if, an event handler calls it.
     * Returns false for functions no handler calls, so they stay unreachable from the browser.
     */
    public function loadServerFunction(string $fqn): bool;
}
