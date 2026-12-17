<?php

declare(strict_types=1);

namespace Lyn\Laravel\Http;

use Closure;
use Illuminate\Http\Request;
use Lyn\Auth;
use Lyn\Auth\Session;
use Lyn\Context;
use Lyn\Integration\Islands;
use Lyn\Permissions;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds the scripts of the interactive components a page rendered before </body>, unless the page
 * already printed them with @lynScripts. Also starts each request with a clean render state, which
 * long-running servers (Octane) need.
 */
final class InjectAssets
{
    public function __construct(private readonly Islands $islands)
    {
    }

    public function handle(Request $request, Closure $next): mixed
    {
        $this->islands->reset();
        Auth::clearCache();
        Session::endRequest(); // (nor for someone signed in while the worker started)
        try {
            $response = Permissions::forRequest(static fn (): mixed => $next($request));
        } finally {
            // Values are per request; long-running workers (Octane) keep the classes, and the next visitor must not
            // be taken for this one
            Context::reset();
            Auth::clearCache();
            Session::endRequest();
        }

        if (!config('lyn.assets.inject', true) || !$response instanceof Response || !$this->islands->needsScripts()) {
            return $response;
        }
        if ($response instanceof \Symfony\Component\HttpFoundation\StreamedResponse
            || $response instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse) {
            return $response;
        }
        $type = (string) $response->headers->get('Content-Type', '');
        $content = $response->getContent();
        if (!is_string($content) || ($type !== '' && !str_contains(strtolower($type), 'text/html'))) {
            return $response;
        }
        $response->setContent($this->islands->inject($content));
        return $response;
    }
}
