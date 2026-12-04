<?php

declare(strict_types=1);

namespace Lyn;

use Attribute;

/**
 * Makes a component a page at a URL: #[Route('/blog/{slug}')]. Each {param} fills the component's parameter of
 * the same name; optional parameters not in the path are read from the query string.
 *
 * Components in the pages folder get a URL from their file's place without this; use it to choose another.
 */
#[Attribute(Attribute::TARGET_FUNCTION)]
final class Route
{
    public function __construct(public readonly string $path)
    {
    }
}
