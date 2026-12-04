<?php

declare(strict_types=1);

use Lyn\Runtime\ComponentRegistry;

if (!function_exists('state')) {
    /**
     * Declares a reactive state variable inside a capitalized Lyn component.
     */
    function state(mixed $initial = null, string $name = 'state'): mixed
    {
        $ctx = ComponentRegistry::currentContext();
        if ($ctx === null) {
            return $initial;
        }

        return $ctx->state($name, $initial);
    }
}

if (!function_exists('useState')) {
    function useState(mixed $initial = null, string $name = 'state'): mixed
    {
        return state($initial, $name);
    }
}
