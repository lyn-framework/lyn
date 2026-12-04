<?php

declare(strict_types=1);

namespace Lyn\Routing;

/** Thrown by Page::redirect(): stops rendering and sends the browser elsewhere. */
final class Redirect extends \RuntimeException
{
    public function __construct(public readonly string $url, public readonly int $status = 302)
    {
        parent::__construct("Redirect to {$url}");
    }
}
