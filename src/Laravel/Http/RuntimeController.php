<?php

declare(strict_types=1);

namespace Lyn\Laravel\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Lyn\Integration\Islands;
use Lyn\Runtime\BrowserRuntime;

/**
 * GET /_lyn/lyn.js: the browser runtime, or one of its parts with ?part=nav or ?part=hmr. Cached for a year
 * when requested with the current ?v=.
 */
final class RuntimeController
{
    public function __invoke(Request $request): Response
    {
        $part = $request->query('part');
        $part = is_string($part) ? $part : null;
        if (!BrowserRuntime::isPart($part)) {
            return new Response('Not Found', 404, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        $current = $request->query('v') === Islands::runtimeVersion();

        return new Response(Islands::runtimeSource($part), 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => $current ? 'public, max-age=31536000, immutable' : 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
