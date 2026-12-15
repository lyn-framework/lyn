<?php

declare(strict_types=1);

namespace Lyn;

use Attribute;

/**
 * Rate-limits a page component, JSON endpoint, or server function.
 * Returns HTTP 429 Too Many Requests with Retry-After and X-RateLimit-* headers when exceeded.
 *
 *     #[RateLimit(max: 5, decaySeconds: 60)]                    // 5 a minute from each address
 *     #[RateLimit(max: 10, decaySeconds: 3600, by: 'email')]    // and 10 an hour for each email, from anywhere
 *     function login(string $email, string $password): bool { ... }
 *
 * $by is 'ip' (the visitor's address; see Request::trustProxies() behind a proxy) or the name of a parameter:
 * its value, trimmed and in lowercase, is the bucket, so guesses at one account spread over many addresses
 * still count together. $key names the bucket instead of the function, to share one between functions.
 */
#[Attribute(Attribute::TARGET_FUNCTION | Attribute::IS_REPEATABLE)]
final class RateLimit
{
    public function __construct(
        public readonly int $max = 60,
        public readonly int $decaySeconds = 60,
        public readonly ?string $key = null,
        public readonly string $by = 'ip',
    ) {
    }
}
