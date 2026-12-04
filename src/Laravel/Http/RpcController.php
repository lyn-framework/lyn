<?php

declare(strict_types=1);

namespace Lyn\Laravel\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Lyn\Project;
use Lyn\Runtime\RpcRequest;
use Lyn\Runtime\ServerRegistry;

/**
 * POST /_lyn/rpc: calls the server function an event handler asked for. Runs behind the `web`
 * middleware (session, auth, CSRF) and Lyn's own checks (JSON only, X-Lyn-Rpc header, same origin).
 */
final class RpcController
{
    public function __invoke(Request $request, Project $project): Response
    {
        $project->boot();

        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $headers[strtolower((string) $name)] = is_array($values) ? (string) ($values[0] ?? '') : (string) $values;
        }
        // The host as Laravel sees it, which honours trusted proxies (X-Forwarded-Host)
        $headers['host'] = $request->getHttpHost();

        $result = ServerRegistry::handle(new RpcRequest($request->getMethod(), $headers, (string) $request->getContent()));

        return new Response(ServerRegistry::encodeBody($result), $result['status'], $result['headers'] + [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
