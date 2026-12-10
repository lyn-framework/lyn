<?php

declare(strict_types=1);

namespace Lyn;

use Attribute;

/**
 * Marks a server function as owned by a named microservice (resolved via Lyn\Service\Mesh).
 *
 *     #[Service('billing')]
 *     function charge(int $orderId, float $amount): array { ... }
 */
#[Attribute(Attribute::TARGET_FUNCTION)]
final class Service
{
    public function __construct(
        public readonly string $name,
    ) {
    }
}
