<?php

declare(strict_types=1);

namespace Lyn;

use Attribute;

/**
 * Attaches one or more middleware classes (invokable: `__invoke(Request $req, callable $next): Response`)
 * or function names to a page component, JSON endpoint, or server function.
 *
 *     #[Middleware(AuditLog::class)]
 *     #[Route('/api/admin/stats')]
 *     function adminStats(): array { ... }
 */
#[Attribute(Attribute::TARGET_FUNCTION | Attribute::IS_REPEATABLE)]
final class Middleware
{
    /** @var list<string> */
    public readonly array $handlers;

    public function __construct(string ...$handlers)
    {
        if ($handlers === []) {
            throw new \InvalidArgumentException('#[Middleware] names no middleware, so it guards nothing');
        }
        $this->handlers = array_values($handlers);
    }
}
