<?php

declare(strict_types=1);

namespace Lyn\Http;

use Closure;
use Lyn\Auth;
use Lyn\Auth\RateLimiter;
use Lyn\Middleware;
use Lyn\RateLimit;
use Lyn\Runtime\RpcError;
use ReflectionFunction;

/**
 * Inspects and enforces #[Auth], #[RateLimit], and #[Middleware] PHP 8 attributes on
 * page components, JSON endpoints, and server functions.
 */
final class Attributes
{
    /**
     * Checks #[Auth] and #[RateLimit] on a function for RPC / non-Response contexts.
     * Throws RpcError (401, 403, or 429) on failure.
     *
     * @throws RpcError
     */
    public static function enforceForRpc(ReflectionFunction $ref, string $clientKey = '127.0.0.1'): void
    {
        foreach ($ref->getAttributes(RateLimit::class) as $attr) {
            /** @var RateLimit $rl */
            $rl = $attr->newInstance();
            $bucketKey = ($rl->key ?? 'rpc:' . strtolower($ref->getName())) . ':' . $clientKey;
            if (!RateLimiter::attempt($bucketKey, $rl->max, $rl->decaySeconds)) {
                $retry = RateLimiter::availableIn($bucketKey);
                throw new RpcError("Too many requests. Try again in {$retry}s.", 429, null, ['retryAfter' => $retry]);
            }
        }

        foreach ($ref->getAttributes(Auth::class) as $attr) {
            /** @var Auth $auth */
            $auth = $attr->newInstance();
            Auth::authorize($auth->ability);
        }

        $middlewares = [];
        foreach ($ref->getAttributes(Middleware::class) as $attr) {
            /** @var Middleware $mw */
            $mw = $attr->newInstance();
            foreach ($mw->handlers as $h) {
                $middlewares[] = $h;
            }
        }
        if ($middlewares !== []) {
            $req = new Request('POST', '/_lyn/rpc', [], ['x-lyn-rpc' => '1'], '', [], $clientKey);
            $resp = Pipeline::run($req, $middlewares, static fn (): Response => new Response(200, [], ''));
            if ($resp->status >= 400) {
                $decoded = json_decode($resp->body, true);
                $msg = is_array($decoded) && isset($decoded['error']) && is_string($decoded['error'])
                    ? $decoded['error']
                    : ($resp->body !== '' ? $resp->body : 'Forbidden');
                throw new RpcError($msg, $resp->status);
            }
        }
    }

    /**
     * Wraps a Response-producing handler (page or JSON endpoint) with the function's
     * #[RateLimit], #[Auth], and #[Middleware] attributes.
     *
     * @param Closure(Request): Response $handler
     */
    public static function wrapHttp(
        ReflectionFunction $ref,
        Request $request,
        Closure $handler,
        bool $isPage = false,
    ): Response {
        $middlewares = [];

        foreach ($ref->getAttributes(RateLimit::class) as $attr) {
            /** @var RateLimit $rl */
            $rl = $attr->newInstance();
            $middlewares[] = static function (Request $req, Closure $next) use ($rl, $ref, $isPage): Response {
                $bucketKey = ($rl->key ?? 'http:' . strtolower($ref->getName())) . ':' . $req->ip;
                if (!RateLimiter::attempt($bucketKey, $rl->max, $rl->decaySeconds)) {
                    $retry = RateLimiter::availableIn($bucketKey);
                    $headers = [
                        'Retry-After' => (string) $retry,
                        'X-RateLimit-Limit' => (string) $rl->max,
                        'X-RateLimit-Remaining' => '0',
                    ];
                    if ($isPage && !$req->expectsJson()) {
                        return Response::text("Too Many Requests. Try again in {$retry} seconds.", 429, $headers);
                    }
                    return Response::json(['error' => "Too many requests. Try again in {$retry}s."], 429, $headers);
                }
                $resp = $next($req);
                $remaining = RateLimiter::remaining($bucketKey, $rl->max);
                return new Response($resp->status, $resp->headers + [
                    'X-RateLimit-Limit' => (string) $rl->max,
                    'X-RateLimit-Remaining' => (string) $remaining,
                ], $resp->body);
            };
        }

        foreach ($ref->getAttributes(Auth::class) as $attr) {
            /** @var Auth $auth */
            $auth = $attr->newInstance();
            $middlewares[] = static function (Request $req, Closure $next) use ($auth, $isPage): Response {
                if (Auth::guest()) {
                    if ($isPage && !$req->expectsJson()) {
                        $target = $auth->redirect ?? Auth::loginRedirect();
                        return new Response(302, ['Location' => $target], '');
                    }
                    return Response::json(['error' => 'Unauthenticated'], 401);
                }
                if ($auth->ability !== null && !Auth::can($auth->ability)) {
                    if ($isPage && !$req->expectsJson()) {
                        return Response::text('Forbidden', 403);
                    }
                    return Response::json(['error' => 'Forbidden'], 403);
                }
                return $next($req);
            };
        }

        foreach ($ref->getAttributes(Middleware::class) as $attr) {
            /** @var Middleware $mw */
            $mw = $attr->newInstance();
            foreach ($mw->handlers as $h) {
                $middlewares[] = $h;
            }
        }

        if ($middlewares === []) {
            return $handler($request);
        }

        return Pipeline::run($request, $middlewares, $handler);
    }

    /**
     * Returns metadata about attributes on a function (for Lyn Studio's Routes Explorer).
     *
     * @return list<string>
     */
    public static function describe(string $functionName): array
    {
        if (!function_exists($functionName)) {
            return [];
        }
        $ref = new ReflectionFunction($functionName);
        $badges = [];
        foreach ($ref->getAttributes(Auth::class) as $attr) {
            /** @var Auth $a */
            $a = $attr->newInstance();
            $badges[] = $a->ability !== null ? "#[Auth('{$a->ability}')]" : '#[Auth]';
        }
        foreach ($ref->getAttributes(RateLimit::class) as $attr) {
            /** @var RateLimit $r */
            $r = $attr->newInstance();
            $badges[] = "#[RateLimit({$r->max}/{$r->decaySeconds}s)]";
        }
        foreach ($ref->getAttributes(Middleware::class) as $attr) {
            /** @var Middleware $m */
            $m = $attr->newInstance();
            foreach ($m->handlers as $h) {
                $short = str_contains($h, '\\') ? substr($h, strrpos($h, '\\') + 1) : $h;
                $badges[] = "#[Middleware({$short})]";
            }
        }
        return $badges;
    }
}
