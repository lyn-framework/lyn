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
        $headers = $response->headers;
        if ($allowOrigin !== null) {
            foreach ($this->corsHeaders($allowOrigin) as $name => $value) {
                if ($name !== 'Vary') {
                    $headers[$name] ??= $value;
                }
            }
        }
        // The answer depends on Origin whenever the allowed origins are a list: a cache must keep one copy per
        // Origin, or it serves one site's Access-Control-Allow-Origin to another (and to requests without one)
        if ($allowOrigin !== '*' && ($this->allowCredentials || !in_array('*', $this->allowedOrigins, true))) {
            $headers = self::addVary($headers, 'Origin');
        }
        return new Response($response->status, $headers, $response->body);
    }

    /**
     * Adds $field to the Vary header, keeping what is there ('X-Lyn-Navigate' becomes 'X-Lyn-Navigate, Origin').
     *
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    public static function addVary(array $headers, string $field): array
    {
        foreach ($headers as $name => $value) {
            if (strcasecmp((string) $name, 'Vary') === 0) {
                $fields = array_map('trim', explode(',', $value));
                foreach ($fields as $existing) {
                    if ($existing === '*' || strcasecmp($existing, $field) === 0) {
                        return $headers;
                    }
                }
                $headers[$name] = trim($value) === '' ? $field : $value . ', ' . $field;
                return $headers;
            }
        }
        $headers['Vary'] = $field;
        return $headers;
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
