<?php

declare(strict_types=1);

namespace Lyn\Laravel\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Lyn\Integration\Islands;
use Lyn\Routing\Endpoints;

/**
 * A JSON endpoint (#[Route] on a plain function). Every endpoint is registered as its own Laravel route, behind
 * the middleware in config lyn.api.middleware (`api` by default), and shows up in `php artisan route:list`.
 */
final class EndpointController
{
    public function __invoke(Request $request, Islands $islands): Response
    {
        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $headers[strtolower((string) $name)] = is_array($values) ? (string) ($values[0] ?? '') : (string) $values;
        }
        $path = $request->path();
        $path = $path === '/' ? '/' : '/' . $path;

        $result = (new Endpoints($islands))->handle($request->getMethod(), $path, $request->query->all(), $headers, (string) $request->getContent())
            ?? \Lyn\Http\Response::json(['error' => 'Not Found'], 404);

        return new Response($result->body, $result->status, $result->headers);
    }
}
