<?php

declare(strict_types=1);

namespace Lyn\Laravel\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Lyn\Integration\Islands;
use Lyn\Laravel\LynServiceProvider;
use Lyn\Routing\Pages;

/**
 * GET /any/page/path: renders a page from the pages folder (or a component with #[Route]) inside its layouts.
 * Every page is registered as its own Laravel route, so pages run behind the middleware you configure
 * (`web` by default: session, auth(), CSRF) and show up in `php artisan route:list`.
 */
final class PageController
{
    public function __invoke(Request $request, Islands $islands): Response
    {
        $hasSession = $request->hasSession();
        $pages = new Pages(
            $islands,
            str_replace('_', '-', (string) LynServiceProvider::container()->getLocale()),
            // Server functions send it back as X-CSRF-TOKEN
            static fn (): string => $hasSession ? '<meta name="csrf-token" content="' . e(csrf_token()) . '">' : '',
        );

        // Laravel's path() has no trailing slash and no base folder: 'blog/hello' or '/'
        $path = $request->path();
        $path = $path === '/' ? '/' : '/' . $path;
        $result = $pages->handle($request->getMethod(), $path, $request->query->all());

        return new Response($result->body, $result->status, $result->headers);
    }
}
