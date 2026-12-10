<?php

declare(strict_types=1);

namespace Lyn\Http;

use Closure;

/**
 * Adds hardened security headers to every HTTP response without clobbering headers already set.
 */
final class SecurityHeaders
{
    /** @param array<string, string> $overrides */
    public function __construct(
        private readonly array $overrides = [],
    ) {
    }

    public function __invoke(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $defaults = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
        ];
        $headers = $response->headers;
        foreach ($this->overrides + $defaults as $name => $value) {
            if (!isset($headers[$name])) {
                $headers[$name] = $value;
            }
        }
        return new Response($response->status, $headers, $response->body);
    }
}
