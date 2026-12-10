<?php

declare(strict_types=1);

namespace Lyn\Http;

use Closure;
use RuntimeException;

/**
 * Onion-style HTTP middleware pipeline.
 *
 * Each middleware is a callable with signature:
 *     function (Request $request, Closure $next): Response
 */
final class Pipeline
{
    /**
     * Runs $request through $middlewares in order and finally invokes $destination.
     *
     * @param list<callable|string> $middlewares
     * @param Closure(Request): Response $destination
     */
    public static function run(Request $request, array $middlewares, Closure $destination): Response
    {
        $next = $destination;
        foreach (array_reverse($middlewares) as $mw) {
            $callable = self::resolve($mw);
            $prev = $next;
            $next = static fn (Request $req): Response => $callable($req, $prev);
        }
        return $next($request);
    }

    private static function resolve(callable|string $mw): Closure
    {
        if (is_string($mw)) {
            if (class_exists($mw)) {
                $instance = new $mw();
                if (!is_callable($instance)) {
                    throw new RuntimeException("Middleware class '{$mw}' must implement __invoke(Request, Closure): Response");
                }
                return Closure::fromCallable($instance);
            }
            if (function_exists($mw)) {
                return Closure::fromCallable($mw);
            }
            throw new RuntimeException("Middleware '{$mw}' not found");
        }
        return Closure::fromCallable($mw);
    }
}
