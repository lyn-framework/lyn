<?php

declare(strict_types=1);

namespace Lyn;

use Attribute;
use InvalidArgumentException;

/**
 * Declares and optionally enforces a granular Permission Object on a Lyn component,
 * page component, HTTP endpoint (#[Route]), or server function (RPC).
 *
 * On a component:
 *     #[Permission('analytics.view', label: 'View Sprint Analytics', group: 'Analytics')]
 *     function AnalyticsWidget(): mixed { ... }
 *
 * On an endpoint or RPC:
 *     #[Permission('tasks.delete')]
 *     #[Route('/api/tasks/{id}', method: 'DELETE')]
 *     function delete_task(int $id): array { ... }
 *
 * Set `enforce: false` to register a permission option on a component without blocking render
 * (for example when using `isAllowed('key')` or `<div permission="key">` inside the body).
 */
#[Attribute(Attribute::TARGET_FUNCTION | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class Permission
{
    public readonly string $key;

    public function __construct(
        string $key,
        public readonly string $label = '',
        public readonly string $group = '',
        public readonly string $description = '',
        public readonly string $fallback = '',
        public readonly bool $enforce = true,
    ) {
        $clean = trim($key);
        if ($clean === '') {
            throw new InvalidArgumentException('#[Permission] key cannot be empty');
        }
        $this->key = $clean;
    }
}
