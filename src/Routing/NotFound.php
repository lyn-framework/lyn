<?php

declare(strict_types=1);

namespace Lyn\Routing;

/** Thrown by Page::notFound(): renders the NotFound page (or a plain 404) instead. */
final class NotFound extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Not found');
    }
}
