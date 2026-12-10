<?php

declare(strict_types=1);

namespace Lyn\Http;

use Closure;

/**
 * Configurable CORS middleware with preflight OPTIONS support.
 */
final class Cors
{
    /**
     * @param list<string> $allowedOrigins e.g. ['*'] or ['https://app.example.com']
     * @param list<string> $allowedMethods
     * @param list<string> $allowedHeaders
     */
    public function __construct(
        private readonly array $allowedOrigins = ['*'],
        private readonly array $allowedMethods = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
        private readonly array $allowedHeaders = ['Content-Type', 'Authorization', 'X-Lyn-Rpc', 'X-CSRF-Token'],
        private readonly bool $allowCredentials = false,
        private readonly int $maxAge = 600,
    ) {
        if ($allowCredentials && in_array('*', $allowedOrigins, true)) {
            throw new \InvalidArgumentException('CORS allowCredentials=true cannot be combined with wildcard "*" allowedOrigins; list explicit origins instead');
        }
    }

    public function __invoke(Request $request, Closure $next): Response
    {
        $origin = $request->header('origin');
        $allowOrigin = $this->matchOrigin($origin);

        if ($request->method === 'OPTIONS' && $origin !== null) {
            $headers = $this->corsHeaders($allowOrigin);
            $headers['Access-Control-Allow-Methods'] = implode(', ', $this->allowedMethods);
            $headers['Access-Control-Allow-Headers'] = implode(', ', $this->allowedHeaders);
            $headers['Access-Control-Max-Age'] = (string) $this->maxAge;
            return new Response(204, $headers, '');
        }

        $response = $next($request);
        if ($allowOrigin === null) {
            return $response;
        }
        return new Response($response->status, $response->headers + $this->corsHeaders($allowOrigin), $response->body);
    }

    private function matchOrigin(?string $origin): ?string
    {
        if ($origin === null || $origin === '') {
            return null;
        }
        if (in_array('*', $this->allowedOrigins, true)) {
            return $this->allowCredentials ? $origin : '*';
        }
        return in_array($origin, $this->allowedOrigins, true) ? $origin : null;
    }

    /** @return array<string, string> */
    private function corsHeaders(?string $allowOrigin): array
    {
        if ($allowOrigin === null) {
            return [];
        }
        $h = ['Access-Control-Allow-Origin' => $allowOrigin];
        if ($allowOrigin !== '*') {
            $h['Vary'] = 'Origin';
        }
        if ($this->allowCredentials) {
            $h['Access-Control-Allow-Credentials'] = 'true';
        }
        return $h;
    }
}
