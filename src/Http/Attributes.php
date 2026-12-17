<?php

declare(strict_types=1);

namespace Lyn\Http;

use Closure;
use Lyn\Admin;
use Lyn\Auth;
use Lyn\Auth\RateLimiter;
use Lyn\Middleware;
use Lyn\Permission;
use Lyn\Permissions;
use Lyn\RateLimit;
use Lyn\Runtime\RpcError;
use Lyn\Runtime\ServerRegistry;
use LogicException;
use ReflectionFunction;
use Throwable;

/**
 * Inspects and enforces #[Auth], #[RateLimit], and #[Middleware] PHP 8 attributes on
 * page components, JSON endpoints, and server functions.
 */
final class Attributes
{
    /** The request server-function middleware sees, set by App around each call (else read from PHP's globals) */
    private static ?Request $request = null;

    /**
     * Runs $fn with $request as the request that server functions' #[Middleware] see.
     *
     * @template T
     * @param Closure(): T $fn
     * @return T
     */
    public static function withRequest(Request $request, Closure $fn): mixed
    {
        $previous = self::$request;
        self::$request = $request;
        try {
            return $fn();
        } finally {
            self::$request = $previous;
        }
    }

    /**
     * Calls a server function the way its attributes say: #[RateLimit] and #[Auth] first, then $call inside its
     * #[Middleware]. The middleware sees the real request (cookies, Authorization, body) and wraps the call, so
     * a transaction or a lock covers it and a log sees how it went: an exception reaches the middleware as an
     * error response (the RpcError's status, else 500), as it does for JSON endpoints, and is then thrown
     * again. A middleware's error response refuses the call with that status and message.
     *
     * @param array<int|string, mixed> $args the arguments as the browser sent them, for #[RateLimit(by: ...)]
     * @param Closure(): mixed $call
     * @param string|null $peer the address connected to PHP (default REMOTE_ADDR); see Request::clientIp()
     * @throws RpcError
     */
    public static function callForRpc(ReflectionFunction $ref, array $args, Closure $call, ?string $peer = null): mixed
    {
        self::limitAndAuthorizeRpc($ref, Request::clientIp($peer), $args);
        $middlewares = self::middlewaresOf($ref);
        if ($middlewares === []) {
            return $call();
        }

        $result = null;
        $thrown = null;
        $called = false;
        $response = Pipeline::run(self::currentRequest(), $middlewares, static function () use ($call, &$result, &$thrown, &$called): Response {
            $called = true;
            try {
                $result = $call();
                return new Response(200, ['Content-Type' => 'application/json; charset=utf-8'], '');
            } catch (Throwable $e) {
                $thrown = $e;
                $known = $e instanceof RpcError ? $e : ServerRegistry::mapException($e);
                return Response::json(['error' => $known?->getMessage() ?? 'Internal Server Error'], $known?->status ?? 500);
            }
        });
        if ($thrown !== null) {
            throw $thrown;
        }
        if ($response->status >= 400) {
            throw self::refusal($response);
        }
        if (!$called) {
            // The middleware answered for the function (a cache): its JSON body is the result
            return $response->body === '' ? null : json_decode($response->body, true);
        }
        return $result;
    }

    /**
     * Checks #[RateLimit] and #[Auth] on a server function, and runs its #[Middleware] on the request, before
     * the call: callForRpc() also wraps the call itself, and should be used instead.
     * Throws RpcError (401, 403, or 429) on failure.
     *
     * @param array<int|string, mixed>|null $args the arguments as the browser sent them, for
     *     #[RateLimit(by: ...)]; without them such a limit counts per address, never in one bucket for everyone
     * @throws RpcError
     */
    public static function enforceForRpc(ReflectionFunction $ref, string $clientKey = '127.0.0.1', ?array $args = null): void
    {
        self::limitAndAuthorizeRpc($ref, Request::clientIp($clientKey), $args);
        $middlewares = self::middlewaresOf($ref);
        if ($middlewares !== []) {
            $resp = Pipeline::run(self::currentRequest(), $middlewares, static fn (): Response => new Response(200, [], ''));
            if ($resp->status >= 400) {
                throw self::refusal($resp);
            }
        }
    }

    /**
     * Wraps a Response-producing handler (page or JSON endpoint) with the function's
     * #[RateLimit], #[Auth], and #[Middleware] attributes.
     *
     * @param Closure(Request): Response $handler
     * @param array<string, mixed> $args the handler's arguments by name, for #[RateLimit(by: ...)] (else the
     *     request's input of that name)
     */
    public static function wrapHttp(
        ReflectionFunction $ref,
        Request $request,
        Closure $handler,
        bool $isPage = false,
        array $args = [],
    ): Response {
        $middlewares = [];

        $limits = $ref->getAttributes(RateLimit::class);
        foreach ($limits as $attr) {
            /** @var RateLimit $rl */
            $rl = $attr->newInstance();
            $several = count($limits) > 1;
            $middlewares[] = static function (Request $req, Closure $next) use ($rl, $ref, $isPage, $args, $several): Response {
                $bucketKey = self::bucketKey($rl, 'http', $ref, $req->ip, $args, $req, $several);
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

        foreach ($ref->getAttributes(Permission::class) as $attr) {
            /** @var Permission $perm */
            $perm = $attr->newInstance();
            if (!$perm->enforce) {
                continue;
            }
            $middlewares[] = static function (Request $req, Closure $next) use ($perm, $isPage): Response {
                if (!Permissions::allowed($perm->key)) {
                    if (Auth::guest()) {
                        if ($isPage && !$req->expectsJson()) {
                            return new Response(302, ['Location' => Auth::loginRedirect()], '');
                        }
                        return Response::json(['error' => 'Unauthenticated'], 401);
                    }
                    if ($isPage && !$req->expectsJson()) {
                        return Response::text('Forbidden', 403);
                    }
                    return Response::json(['error' => "Missing permission '{$perm->key}'"], 403);
                }
                return $next($req);
            };
        }

        foreach (self::middlewaresOf($ref) as $h) {
            $middlewares[] = $h;
        }

        if ($middlewares === []) {
            return $handler($request);
        }

        return Pipeline::run($request, $middlewares, $handler);
    }

    /**
     * @param array<int|string, mixed>|null $args null: not known
     * @throws RpcError
     */
    private static function limitAndAuthorizeRpc(ReflectionFunction $ref, string $ip, ?array $args): void
    {
        $limits = $ref->getAttributes(RateLimit::class);
        foreach ($limits as $attr) {
            /** @var RateLimit $rl */
            $rl = $attr->newInstance();
            $bucketKey = self::bucketKey($rl, 'rpc', $ref, $ip, $args, null, count($limits) > 1);
            if (!RateLimiter::attempt($bucketKey, $rl->max, $rl->decaySeconds)) {
                $retry = RateLimiter::availableIn($bucketKey);
                throw new RpcError("Too many requests. Try again in {$retry}s.", 429, null, ['retryAfter' => $retry], [
                    'Retry-After' => (string) $retry,
                    'X-RateLimit-Limit' => (string) $rl->max,
                    'X-RateLimit-Remaining' => '0',
                ]);
            }
        }

        foreach ($ref->getAttributes(Auth::class) as $attr) {
            /** @var Auth $auth */
            $auth = $attr->newInstance();
            Auth::authorize($auth->ability);
        }

        foreach ($ref->getAttributes(Permission::class) as $attr) {
            /** @var Permission $perm */
            $perm = $attr->newInstance();
            if (!$perm->enforce) {
                continue;
            }
            if (!Permissions::allowed($perm->key)) {
                if (Auth::guest()) {
                    throw new RpcError('Unauthenticated', 401);
                }
                throw new RpcError("Missing permission '{$perm->key}'", 403);
            }
        }
    }

    /**
     * Refuses a visitor who isn't signed in if the function has #[Auth], before a gateway signs and sends the call to
     * the service that owns it. That service checks the attributes in full (a #[Permission] may be given to guests).
     *
     * @throws RpcError 401
     */
    public static function refuseGuest(ReflectionFunction $ref): void
    {
        if ($ref->getAttributes(Auth::class) !== [] && Auth::guest()) {
            throw new RpcError('Unauthenticated', 401);
        }
    }

    /** @return list<string> */
    private static function middlewaresOf(ReflectionFunction $ref): array
    {
        $middlewares = [];
        foreach ($ref->getAttributes(Middleware::class) as $attr) {
            /** @var Middleware $mw */
            $mw = $attr->newInstance();
            foreach ($mw->handlers as $h) {
                $middlewares[] = $h;
            }
        }
        return $middlewares;
    }

    private static function currentRequest(): Request
    {
        return self::$request ?? Request::fromGlobals(ServerRegistry::maxBodyBytes());
    }

    private static function refusal(Response $resp): RpcError
    {
        $decoded = json_decode($resp->body, true);
        $msg = is_array($decoded) && isset($decoded['error']) && is_string($decoded['error'])
            ? $decoded['error']
            : ($resp->body !== '' ? $resp->body : 'Forbidden');
        return new RpcError($msg, $resp->status >= 400 && $resp->status <= 599 ? $resp->status : 403);
    }

    /**
     * The bucket of one #[RateLimit]: '<key or rpc:function>:<address>', or ':email=<value>' with by: 'email'.
     * With several limits on one function, each window has its own bucket.
     *
     * @param array<int|string, mixed>|null $args null: not known
     */
    private static function bucketKey(RateLimit $rl, string $scope, ReflectionFunction $ref, string $ip, ?array $args, ?Request $req, bool $several): string
    {
        $ip = RateLimiter::addressKey($ip);
        $base = ($rl->key ?? $scope . ':' . strtolower($ref->getName())) . ($several ? ":{$rl->decaySeconds}s" : '');
        if ($rl->by === 'ip' || $rl->by === '') {
            return $base . ':' . $ip;
        }
        if ($args === null && $req === null) {
            return $base . ':' . $rl->by . '@' . $ip;
        }
        return $base . ':' . $rl->by . '=' . self::argument($ref, $rl->by, $args, $req);
    }

    /**
     * The value of parameter $name, as one bucket name: trimmed and in lowercase, so 'Ann@x.test ' and
     * 'ann@x.test' share a bucket.
     *
     * @param array<int|string, mixed> $args named, or a list in the parameters' order
     */
    private static function argument(ReflectionFunction $ref, string $name, ?array $args, ?Request $req): string
    {
        $position = null;
        foreach ($ref->getParameters() as $param) {
            if ($param->getName() === $name) {
                $position = $param->getPosition();
                break;
            }
        }
        if ($position === null) {
            throw new LogicException("#[RateLimit(by: '{$name}')] on {$ref->getName()}(): it has no parameter \${$name}");
        }
        $args ??= [];
        $value = array_key_exists($name, $args) ? $args[$name] : ($args[$position] ?? $req?->input($name));
        if (is_array($value) || is_object($value)) {
            return hash('sha256', (string) json_encode($value));
        }
        $text = trim((string) (is_bool($value) ? (int) $value : $value));
        return function_exists('mb_strtolower') ? mb_strtolower($text) : strtolower($text);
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
            /** @var Middleware $mw */
            $mw = $attr->newInstance();
            foreach ($mw->handlers as $h) {
                $short = str_contains($h, '\\') ? substr($h, strrpos($h, '\\') + 1) : $h;
                $badges[] = "#[Middleware({$short})]";
            }
        }
        foreach ($ref->getAttributes(Admin::class) as $attr) {
            /** @var Admin $adm */
            $adm = $attr->newInstance();
            if (!$adm->hidden) {
                $badges[] = "#[Admin({$adm->group}:{$adm->type})]";
            }
        }
        foreach ($ref->getAttributes(Permission::class) as $attr) {
            /** @var Permission $perm */
            $perm = $attr->newInstance();
            $badges[] = "#[Permission('{$perm->key}')]";
        }
        return $badges;
    }
}
