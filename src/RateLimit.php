<?php

declare(strict_types=1);

namespace Lyn;

use Attribute;

/**
 * Rate-limits a page component, JSON endpoint, or server function.
 * Returns HTTP 429 Too Many Requests with Retry-After and X-RateLimit-* headers when exceeded.
 *
 *     #[RateLimit(max: 5, decaySeconds: 60)]
 *     function login(string $email, string $password): bool { ... }
 */
#[Attribute(Attribute::TARGET_FUNCTION)]
final class RateLimit
{
    public function __construct(
        public readonly int $max = 60,
        public readonly int $decaySeconds = 60,
        public readonly ?string $key = null,
    ) {
    }
}
