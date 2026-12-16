<?php

declare(strict_types=1);

namespace Lyn\Http;

use Closure;

/**
 * Adds hardened security headers to every HTTP response without clobbering headers already set (by name, in any
 * case). Pass a header with the value '' to leave it out.
 *
 * App adds it by default, after the app's own middleware; registering one with use() (with overrides) takes its
 * place, and App::withoutSecurityHeaders() leaves them all out.
 *
 * - A baseline Content-Security-Policy that can't break a page: no `<base>` pointing elsewhere, no plugins
 *   (`<object>`, `<embed>`), and framing only by this site. It leaves scripts and styles alone: Lyn pages use
 *   inline scripts, so a script policy needs nonces. Set your own policy to go further.
 * - Strict-Transport-Security on HTTPS requests only (Request::isSecure()), for a year. Not includeSubDomains or
 *   preload, which commit every subdomain: add them yourself when that is what you want. Never on plain HTTP,
 *   so development servers keep working.
 */
final class SecurityHeaders
{
    /** @param array<string, string> $overrides */
    public function __construct(
        private readonly array $overrides = [],
    ) {
    }

    public const HSTS = 'max-age=31536000';

    public function __invoke(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = $response->headers;
        $present = array_change_key_case($headers, CASE_LOWER);
        $add = $this->overrides + self::defaults();
        if ($request->isSecure()) {
            $add += ['Strict-Transport-Security' => self::HSTS];
        }
        foreach ($add as $name => $value) {
            if ($value !== '' && !isset($present[strtolower($name)])) {
                $headers[$name] = $value;
            }
        }
        return new Response($response->status, $headers, $response->body);
    }

    /** @return array<string, string> the headers added when a response doesn't set them */
    public static function defaults(): array
    {
        return [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            // Pages another site opens with window.open() get no handle on this one (an OAuth or payment popup
            // that must talk back to its opener needs 'same-origin-allow-popups' or '')
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
            'Content-Security-Policy' => "base-uri 'self'; object-src 'none'; frame-ancestors 'self'",
        ];
    }
}
