<?php

declare(strict_types=1);

namespace Lyn\Routing;

use Closure;
use Lyn\Http\Response;
use Lyn\Integration\Islands;
use Lyn\Page;
use Lyn\Runtime\Html;
use Lyn\Runtime\RawHtml;

/**
 * Renders the project's pages: matches the URL, renders the page component inside its layouts, and wraps it
 * in an HTML document with the scripts it needs.
 *
 * Each layout's $children is wrapped in <lyn-slot data-pe-slot="Layout\Name">, and the document lists its
 * layouts in <meta name="lyn-layouts">. When the browser navigates (navigation 'spa'), it fetches the next
 * page and swaps only what is inside the deepest layout both pages share, so that layout's islands keep their
 * state. Server responses are the same full documents either way: every URL also works with JavaScript off.
 */
final class Pages
{
    /**
     * @param (Closure(): string)|null $head extra HTML for every page's <head> (Laravel's CSRF meta tag)
     */
    public function __construct(
        private readonly Islands $islands,
        private readonly string $lang = 'en',
        private readonly ?Closure $head = null,
    ) {
    }

    /**
     * @param string $uri the request's path and query: '/blog/post/hello?page=2'
     * @param array<string, mixed>|null $query the parsed query (default: parsed from $uri)
     */
    public function handle(string $method, string $uri, ?array $query = null): Response
    {
        $method = strtoupper($method);
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?? '/');
        $path = $path === '' ? '/' : $path;
        if ($query === null) {
            parse_str((string) (parse_url($uri, PHP_URL_QUERY) ?? ''), $query);
        }
        if ($method !== 'GET' && $method !== 'HEAD') {
            return new Response(405, ['Allow' => 'GET, HEAD', 'Content-Type' => 'text/plain; charset=utf-8'], 'Method Not Allowed');
        }
        if ($path !== '/' && str_ends_with($path, '/')) {
            // One URL per page: /about/ redirects to /about
            $qs = parse_url($uri, PHP_URL_QUERY);
            return self::redirect(rtrim($path, '/') . ($qs !== null && $qs !== false && $qs !== '' ? '?' . $qs : ''), 308);
        }

        $project = $this->islands->project();
        $this->islands->reset('pe-' . bin2hex(random_bytes(3)) . '-');
        $this->islands->boot();
        $routes = $project->routes();

        $match = $routes->match($path, $query);
        if ($match === null && $this->islands->hmrUrl() !== null && ($broken = $project->brokenFiles()) !== []) {
            // Development: the page may be in a file that doesn't compile; say so instead of "not found"
            $file = array_key_first($broken);
            throw new \Lyn\Compiler\CompileError("{$file}: {$broken[$file]}");
        }
        $response = $match === null
            ? $this->renderNotFound($routes, $path)
            : $this->render($routes, $path, $match[0]->component, $match[1], $match[0]->layouts);
        if ($method === 'HEAD') {
            return new Response($response->status, $response->headers, '');
        }
        return $response;
    }

    /**
     * Renders one page component inside the given layouts.
     *
     * @param array<string, mixed> $props
     * @param list<string> $layouts outermost first
     */
    public function render(RouteTable $routes, string $path, string $component, array $props, array $layouts, int $status = 200): Response
    {
        // Enforce #[Auth], #[RateLimit], and #[Middleware] on the page component before rendering
        if (!function_exists($component)) {
            $this->islands->project()->requireSymbol($component);
        }
        if (function_exists($component)) {
            $ref = new \ReflectionFunction($component);
            $req = new \Lyn\Http\Request('GET', $path, [], [], '', [], (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
            return \Lyn\Http\Attributes::wrapHttp($ref, $req, fn (): Response => $this->renderDocument($routes, $path, $component, $props, $layouts, $status), isPage: true);
        }
        return $this->renderDocument($routes, $path, $component, $props, $layouts, $status);
    }

    /**
     * @param array<string, mixed> $props
     * @param list<string> $layouts outermost first
     */
    private function renderDocument(RouteTable $routes, string $path, string $component, array $props, array $layouts, int $status = 200): Response
    {
        Page::begin($routes, $path);
        if ($status !== 200) {
            Page::status($status);
        }
        try {
            Page::layer(0);
            $content = $this->islands->render($component, $props);
            $layer = 1;
            foreach (array_reverse($layouts) as $layout) {
                Page::layer($layer++);
                $content = $this->islands->render($layout, [], self::slot($layout, $content->html));
            }
        } catch (Redirect $r) {
            Page::end();
            return self::redirect($r->url, $r->status);
        } catch (NotFound) {
            Page::end();
            if ($status === 404) {
                return self::plainNotFound(); // the NotFound page itself called Page::notFound()
            }
            $this->islands->reset('pe-' . bin2hex(random_bytes(3)) . '-');
            return $this->renderNotFound($routes, $path);
        }
        $meta = Page::end();

        return new Response($meta['status'], [
            'Content-Type' => 'text/html; charset=utf-8',
            'Vary' => 'X-Lyn-Navigate',
        ], $this->document(self::slot('', $content->html)->html, $layouts, $meta));
    }

    private function renderNotFound(RouteTable $routes, string $path): Response
    {
        $component = $routes->notFound();
        if ($component === null) {
            return self::plainNotFound();
        }
        return $this->render($routes, $path, $component, [], $routes->notFoundLayouts(), 404);
    }

    /**
     * @param list<string> $layouts
     * @param array{title: string|null, status: int, head: list<string>} $meta
     */
    private function document(string $body, array $layouts, array $meta): string
    {
        $project = $this->islands->project();
        $navigation = $project->navigation();
        $nonce = $this->islands->nonce();
        $nonceAttr = $nonce !== null ? ' nonce="' . Html::escape($nonce) . '"' : '';
        // The runtime is needed on every page when the browser navigates, even pages without islands
        $hmr = $this->islands->hmrUrl();
        $scripts = $this->islands->scripts(null, $navigation === 'spa' || $hmr !== null, $navigation === 'spa');

        $head = [
            '<meta charset="utf-8">',
            '<meta name="viewport" content="width=device-width, initial-scale=1">',
            '<title>' . Html::escape($meta['title'] ?? '') . '</title>',
            '<meta name="lyn-navigation" content="' . $navigation . '">',
            '<meta name="lyn-layouts" content="' . Html::escape(implode(',', $layouts)) . '">',
            '<meta name="lyn-version" content="' . Html::escape(Islands::runtimeVersion($project->cacheDir())) . '">',
            '<meta name="lyn-rpc" content="' . Html::escape($this->islands->rpcPath()) . '">',
            '<style' . $nonceAttr . '>lyn-slot{display:contents}</style>',
        ];
        if ($hmr !== null) {
            $head[] = '<meta name="lyn-hmr" content="' . Html::escape($hmr) . '">';
        }
        if ($this->head !== null) {
            $head[] = ($this->head)();
        }
        foreach ($meta['head'] as $html) {
            $head[] = $html;
        }

        return "<!DOCTYPE html>\n<html lang=\"" . Html::escape($this->lang) . "\">\n<head>\n" . implode("\n", $head)
            . "\n</head>\n<body>\n" . $body . "\n" . $scripts . "</body>\n</html>\n";
    }

    private static function slot(string $layout, string $html): RawHtml
    {
        return new RawHtml('<lyn-slot data-pe-slot="' . Html::escape($layout) . '">' . $html . '</lyn-slot>');
    }

    private static function redirect(string $url, int $status): Response
    {
        return new Response($status, ['Location' => $url, 'Content-Type' => 'text/plain; charset=utf-8'], 'Redirecting to ' . $url);
    }

    private static function plainNotFound(): Response
    {
        return new Response(404, ['Content-Type' => 'text/plain; charset=utf-8'], 'Not Found');
    }
}
