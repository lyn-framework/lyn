<?php

use Illuminate\Support\HtmlString;
use Lyn\Integration\Islands;

if (!function_exists('lyn')) {
    /**
     * Renders a Lyn component, for Blade ({{ lyn('App\Ui\Cart\Cart', ['items' => $items]) }}) or controllers.
     */
    function lyn(string $component, array $props = []): HtmlString
    {
        return new HtmlString((string) app(Islands::class)->render($component, $props));
    }
}
