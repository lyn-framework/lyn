<?php

declare(strict_types=1);

namespace Lyn;

use Attribute;

/**
 * Gives a component or a function a URL.
 *
 * On a component, it makes a page: #[Route('/blog/{slug}')]. Each {param} fills the component's parameter of
 * the same name; optional parameters not in the path are read from the query string. Components in the pages
 * folder get a URL from their file's place without this; use it to choose another.
 *
 * On a plain (lowercase) function, it makes a JSON endpoint: #[Route('/api/loans/{id}')] answers GET,
 * #[Route('/api/loans', method: 'POST')] answers POST. {param}s fill parameters from the path; the others come
 * from the query string (GET, DELETE) or from the keys of the JSON body (POST, PUT, PATCH). What the function
 * returns is sent as JSON.
 */
#[Attribute(Attribute::TARGET_FUNCTION)]
final class Route
{
    public const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    public function __construct(
        public readonly string $path,
        public readonly string $method = 'GET',
    ) {
    }
}
