<?php

declare(strict_types=1);

namespace Lyn\Service;

use Closure;
use Lyn\Auth;
use Lyn\Config\Env;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Runtime\RpcError;

/**
 * Hardened service-to-service authentication middleware and verifier.
 *
 * Verifies short-lived HMAC-SHA256 Bearer tokens signed with INTERNAL_SERVICE_KEY (distinct from user APP_KEY),
 * optionally restricts allowed caller services, and attaches the verified claims to the Request.
 */
final class ServiceAuth
{
    /**
     * @param list<string> $allowedServices empty = allow any service signed with the shared secret
     */
    public function __construct(
        private readonly ?string $secret = null,
        private readonly array $allowedServices = [],
    ) {
    }

    /**
     * Verifies a Bearer service token from $request and returns its claims, or null if invalid.
     *
     * @param list<string> $allowedServices
     * @return array<string, mixed>|null
     */
    public static function verify(Request $request, ?string $secret = null, array $allowedServices = []): ?array
    {
        $token = $request->bearerToken();
        if ($token === null || $token === '') {
            return null;
        }
        $key = self::resolveSecret($secret);
        if ($key === '') {
            return null;
        }
        $claims = Auth::verifyToken($token, $key);
        if ($claims === null || !isset($claims['svc']) || !is_string($claims['svc']) || $claims['svc'] === '') {
            return null;
        }
        if ($allowedServices !== [] && !in_array($claims['svc'], $allowedServices, true)) {
            return null;
        }
        return $claims;
    }

    /**
     * Enforces service-to-service authentication and returns verified claims, or throws RpcError (401/403).
     *
     * @param list<string> $allowedServices
     * @return array<string, mixed>
     * @throws RpcError
     */
    public static function requireService(Request $request, ?string $secret = null, array $allowedServices = []): array
    {
        $token = $request->bearerToken();
        if ($token === null || $token === '') {
            throw new RpcError('Missing service Bearer token', 401);
        }
        $key = self::resolveSecret($secret);
        if ($key === '') {
            throw new RpcError('Service signing secret is not configured', 500);
        }
        $claims = Auth::verifyToken($token, $key);
        if ($claims === null || !isset($claims['svc']) || !is_string($claims['svc']) || $claims['svc'] === '') {
            throw new RpcError('Invalid or expired service token', 401);
        }
        if ($allowedServices !== [] && !in_array($claims['svc'], $allowedServices, true)) {
            throw new RpcError("Service '{$claims['svc']}' is not authorized", 403);
        }
        return $claims;
    }

    public function __invoke(Request $request, Closure $next): Response
    {
        try {
            $claims = self::requireService($request, $this->secret, $this->allowedServices);
        } catch (RpcError $e) {
            return Response::json(['error' => $e->getMessage()], $e->status);
        }

        // Propagate authenticated user context from the trusted calling service if present
        $propagatedUser = isset($claims['user']) && is_array($claims['user']) ? $claims['user'] : null;
        if ($propagatedUser !== null) {
            Auth::setPropagatedUser($propagatedUser);
        }

        try {
            return $next($request->withAttribute('service', $claims['svc'])->withAttribute('service_claims', $claims));
        } finally {
            if ($propagatedUser !== null) {
                Auth::clearPropagatedUser();
            }
        }
    }

    private static function resolveSecret(?string $secret): string
    {
        if ($secret !== null && $secret !== '') {
            return $secret;
        }
        return (string) (Env::get('INTERNAL_SERVICE_KEY') ?? Env::get('APP_KEY', ''));
    }
}
