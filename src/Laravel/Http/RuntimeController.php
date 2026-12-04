<?php

declare(strict_types=1);

namespace Lyn\Laravel\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Lyn\Integration\Islands;

/**
 * GET /_lyn/lyn.js: the browser runtime. Cached for a year when requested with the current ?v=.
 */
final class RuntimeController
{
    public function __invoke(Request $request): Response
    {
        $current = $request->query('v') === Islands::runtimeVersion();

        return new Response(Islands::runtimeSource(), 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => $current ? 'public, max-age=31536000, immutable' : 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
