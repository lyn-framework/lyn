<?php

declare(strict_types=1);

use Lyn\Runtime\ComponentRegistry;
use Lyn\Runtime\Html;
use Lyn\Runtime\RawHtml;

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

if (!function_exists('lyn_render')) {
    function lyn_render(string $componentName, array $props = [], mixed $children = null): RawHtml
    {
        return ComponentRegistry::render($componentName, $props, $children);
    }
}

if (!function_exists('lyn_raw')) {
    function lyn_raw(string $html): RawHtml
    {
        return new RawHtml($html);
    }
}

if (!function_exists('lyn_el')) {
    function lyn_el(string $tag, array $attrs = [], mixed ...$children): RawHtml
    {
        return Html::element($tag, $attrs, ...$children);
    }
}

if (!function_exists('lyn_frag')) {
    function lyn_frag(mixed ...$children): RawHtml
    {
        return Html::fragment(...$children);
    }
}
