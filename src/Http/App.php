<?php

declare(strict_types=1);

namespace Lyn\Http;

use Closure;
use Lyn\Db\Db;
use Lyn\Dev\ErrorPage;
use Lyn\Dev\Hmr;
use Lyn\Dev\Profiler;
use Lyn\Dev\Studio;
use Lyn\Integration\Islands;
use Lyn\Live\Live;
use Lyn\Runtime\BrowserRuntime;
use Lyn\Project;
use Lyn\Routing\Endpoints;
use Lyn\Routing\Pages;
use Lyn\Runtime\RpcRequest;
use Lyn\Runtime\ServerRegistry;
use Throwable;

/**
 * A whole Lyn app without a framework: pages, JSON endpoints, server functions and the browser runtime.
 *
 *     // public/index.php
 *     require __DIR__ . '/../vendor/autoload.php';
 *     \Lyn\Http\App::fromConfig(__DIR__ . '/../lyn.json')
 *         ->use(new \Lyn\Http\SecurityHeaders())
 *         ->run();
 */
final class App
{
    private readonly Islands $islands;
    private readonly Pages $pages;
    private readonly Endpoints $endpoints;
    private ?Hmr $hmr = null;
    private ?Studio $studio = null;
    private ?Profiler $profiler = null;

    /** @var list<callable|string> */
    private array $middlewares = [];

    public function __construct(
        private readonly Project $project,
        private readonly string $rpcPath = '/_lyn/rpc',
        private readonly string $runtimePath = '/_lyn/lyn.js',
        string $lang = 'en',
    ) {
        $project->runBootstrap();
        $this->islands = new Islands($project, $rpcPath, $runtimePath);
        $this->pages = new Pages($this->islands, $lang);
        $this->endpoints = new Endpoints($this->islands);
    }

    public static function fromConfig(string $lynJson): self
    {
        return new self(Project::fromConfigFile($lynJson));
    }

    /**
     * Registers one or more global HTTP middlewares:
     *     $app->use(new SecurityHeaders(), fn(Request $req, Closure $next) => $next($req));
     */
    public function use(callable|string ...$middlewares): self
    {
        foreach ($middlewares as $mw) {
            $this->middlewares[] = $mw;
        }
        return $this;
    }

    /**
     * Development: hot reloading + Lyn Studio UI (/_lyn/studio) + SQL/Request profiler + pretty error page.
     * `lyn serve` turns this on automatically.
     */
    public function hot(?string $publicDir = null): self
    {
        $this->hmr = new Hmr($this->project, $publicDir);
        $this->islands->hmr(Hmr::PATH);
        $this->studio();
        return $this;
    }

    /**
     * Enables the Lyn Studio developer management UI at `/_lyn/studio`.
     * Never enabled in production by default; pass a $guard callable to restrict access if enabled manually.
     *
     * @param (callable(Request): bool)|null $guard
     */
    public function studio(?callable $guard = null, ?string $migrationsDir = null): self
    {
        $this->profiler ??= new Profiler($this->project->cacheDir());
        $this->studio = new Studio(
            $this->project,
            $this->profiler,
            $migrationsDir,
            $guard !== null ? Closure::fromCallable($guard) : null,
            fn (): array => $this->describeMiddlewares(),
        );
        Db::enableQueryLog(true);
        return $this;
    }

    /** @return list<string> human-readable names of registered global middlewares */
    public function describeMiddlewares(): array
    {
        $out = [];
        foreach ($this->middlewares as $mw) {
            if (is_string($mw)) {
                $out[] = $mw;
            } elseif (is_object($mw)) {
                $out[] = $mw instanceof Closure ? 'Closure' : get_class($mw);
            } else {
                $out[] = 'callable';
            }
        }
        return $out;
    }

    public function project(): Project
    {
        return $this->project;
    }

    /** Handles the current request from PHP's globals and sends the response. */
    public function run(): void
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        if ($this->middlewares === [] && $this->profiler === null && parse_url($uri, PHP_URL_PATH) === $this->rpcPath) {
            $this->rpc(RpcRequest::fromGlobals(ServerRegistry::maxBodyBytes()))->send();
            return;
        }
        $request = RpcRequest::fromGlobals(ServerRegistry::maxBodyBytes());
        $this->handle($method, $uri, $request->headers, $request->body)->send();
    }

    /**
     * @param array<string, string> $headers lowercase names, for server functions and JSON endpoints
     */
    public function handle(string $method, string $uri, array $headers = [], string $body = ''): Response
    {
        $path = (string) parse_url($uri, PHP_URL_PATH);
        if ($this->studio !== null && $this->studio->handles($path)) {
            parse_str((string) (parse_url($uri, PHP_URL_QUERY) ?? ''), $query);
            $req = new Request($method, $uri, $query, $headers, $body, [], (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
            return $this->studio->handle($req);
        }

        if ($this->middlewares === [] && $this->profiler === null) {
            return $this->dispatchCore($method, $uri, $headers, $body);
        }

        parse_str((string) (parse_url($uri, PHP_URL_QUERY) ?? ''), $query);
        $request = new Request($method, $uri, $query, $headers, $body, [], (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));

        $start = hrtime(true);
        if ($this->profiler !== null) {
            Db::flushQueryLog();
        }

        try {
            $response = $this->middlewares !== []
                ? Pipeline::run($request, $this->middlewares, fn (Request $req): Response => $this->dispatchCore($req->method, $req->uri, $req->headers, $req->body))
                : $this->dispatchCore($method, $uri, $headers, $body);

            if ($this->profiler !== null && $path !== Hmr::PATH && $path !== $this->runtimePath) {
                $ms = (hrtime(true) - $start) / 1e6;
                $this->profiler->recordRequest($request, $response, $ms, Db::queryLog(), $this->resolveRouteInfo($request));
            }
            return $response;
        } catch (Throwable $e) {
            if ($this->profiler !== null) {
                $ms = (hrtime(true) - $start) / 1e6;
                $this->profiler->recordException($e, $this->project, $request, $ms, Db::queryLog(), $this->resolveRouteInfo($request));
            }
            if ($this->hmr !== null && !$e instanceof \Lyn\Compiler\CompileError) {
                return ErrorPage::render($e, $this->project, $request, Db::queryLog());
            }
            throw $e;
        }
    }

    /** @param array<string, string> $headers lowercase names */
    private function handleLive(string $method, string $uri, array $headers = []): Response
    {
        if (strtoupper($method) !== 'GET') {
            return Response::json(['error' => 'Method Not Allowed'], 405, ['Allow' => 'GET']);
        }
        $this->project->boot();
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
        $rawChannels = isset($query['channels']) && is_string($query['channels']) ? $query['channels'] : '';
        $channels = array_values(array_unique(array_filter(
            array_map('trim', explode(',', $rawChannels)),
            static fn (string $c): bool => $c !== '',
        )));
        if ($channels === []) {
            return Response::json(['error' => 'Specify at least one channel'], 400);
        }
        if (count($channels) > 32) {
            return Response::json(['error' => 'Too many channels (max 32)'], 400);
        }

        $user = \Lyn\Auth::user();
        foreach ($channels as $ch) {
            if (!Live::canSubscribe($ch, $user)) {
                return Response::json(['error' => "Forbidden channel: {$ch}"], 403);
            }
        }

        $since = isset($query['since']) && is_numeric($query['since']) ? max(0, (int) $query['since']) : 0;
        if ($since === 0 && isset($headers['last-event-id']) && is_numeric($headers['last-event-id'])) {
            $since = max(0, (int) $headers['last-event-id']);
        }
        $data = Live::since($channels, $since);
        $hub = Live::hubConnectionFor($channels);

        // Native SSE response mode (`GET /_lyn/live?stream=1&channels=...` or `Accept: text/event-stream`)
        $wantsSse = (($query['stream'] ?? '') === '1')
            || str_contains(strtolower((string) ($headers['accept'] ?? '')), 'text/event-stream');
        if ($wantsSse) {
            $sse = "retry: 1500\n";
            foreach ($data['events'] as $ev) {
                $sse .= "id: {$ev['id']}\n";
                $sse .= 'data: ' . json_encode($ev, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n\n";
            }
            if ($data['events'] === []) {
                $sse .= ": cursor {$data['cursor']}\n\n";
            }
            return new Response(200, [
                'Content-Type' => 'text/event-stream; charset=utf-8',
                'Cache-Control' => 'no-cache, no-store',
                'X-Accel-Buffering' => 'no',
            ], $sse);
        }

        $etag = 'W/"live-' . $data['cursor'] . '"';

        if ($hub === null && $data['events'] === [] && ($headers['if-none-match'] ?? null) === $etag) {
            return new Response(304, [
                'ETag' => $etag,
                'Cache-Control' => 'no-store',
            ], '');
        }

        if ($hub !== null) {
            $data['hub'] = $hub['hub'];
            if (isset($hub['token'])) {
                $data['token'] = $hub['token'];
            }
            if (isset($hub['hubUrl'])) {
                $data['hubUrl'] = $hub['hubUrl'];
            }
        }

        return Response::json($data, 200, ['ETag' => $etag]);
    }

    /** @return array<string, mixed>|null */
    private function resolveRouteInfo(Request $request): ?array
    {
        if ($request->path === $this->rpcPath) {
            $json = $request->json();
            return [
                'kind' => 'rpc',
                'handler' => is_array($json) && isset($json['fn']) ? (string) $json['fn'] : 'batch',
                'params' => [],
            ];
        }
        try {
            $routes = $this->project->routes();
            $epMatches = $routes->matchEndpoints($request->path);
            $wanted = $request->method === 'HEAD' ? 'GET' : $request->method;
            if (isset($epMatches[$wanted])) {
                [$ep, $params] = $epMatches[$wanted];
                return [
                    'kind' => 'endpoint',
                    'pattern' => $ep->path,
                    'handler' => $ep->function,
                    'params' => $params,
                ];
            }
            $pageMatch = $routes->match($request->path, $request->query);
            if ($pageMatch !== null) {
                [$page, $params] = $pageMatch;
                return [
                    'kind' => 'page',
                    'pattern' => $page->path,
                    'handler' => $page->component,
                    'params' => $params,
                ];
            }
        } catch (Throwable) {
            // ignore route inspection errors during profiling
        }
        return null;
    }

    /**
     * @param array<string, string> $headers lowercase names
     */
    private function dispatchCore(string $method, string $uri, array $headers = [], string $body = ''): Response
    {
        \Lyn\Service\Mesh::bootFromEnv();
        $path = (string) parse_url($uri, PHP_URL_PATH);
        if ($path === $this->rpcPath) {
            return $this->rpc(new RpcRequest(strtoupper($method), $headers, $body));
        }
        if ($path === Live::PATH) {
            return $this->handleLive($method, $uri, $headers);
        }
        if ($this->hmr !== null && $path === Hmr::PATH) {
            return $this->hmr->response();
        }
        if ($path === $this->runtimePath) {
            parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
            $part = isset($query['part']) && is_string($query['part']) ? $query['part'] : null;
            if (!BrowserRuntime::isPart($part)) {
                return new Response(404, ['Content-Type' => 'text/plain; charset=utf-8'], 'Not Found');
            }
            $current = ($query['v'] ?? null) === Islands::runtimeVersion($this->project->cacheDir());
            return new Response(200, [
                'Content-Type' => 'application/javascript; charset=utf-8',
                'Cache-Control' => $current ? 'public, max-age=31536000, immutable' : 'no-cache',
                'X-Content-Type-Options' => 'nosniff',
            ], Islands::runtimeSource($part));
        }
        if ($this->hmr === null) {
            return $this->route($method, $uri, $headers, $body);
        }
        // Development: say where the time went (bringing the cache up to date, then rendering), in a
        // Server-Timing header the browser's dev tools and the hot reloader read
        $start = hrtime(true);
        $this->project->refresh();
        $compiled = count($this->project->recompiled());
        $refreshed = hrtime(true);
        if ($this->profiler !== null && ($compiled > 0 || $this->profiler->lastCompile() === null)) {
            $this->profiler->recordCompile(($refreshed - $start) / 1e6, $compiled, count($this->project->files()));
        }
        $response = $this->route($method, $uri, $headers, $body);
        $done = hrtime(true);
        $ms = static fn (int $ns): string => number_format($ns / 1e6, 1, '.', '');
        return new Response($response->status, $response->headers + [
            'Server-Timing' => sprintf('lyn-compile;dur=%s;desc="%d file%s", lyn-render;dur=%s',
                $ms($refreshed - $start), $compiled, $compiled === 1 ? '' : 's', $ms($done - $refreshed)),
        ], $response->body);
    }

    /** A JSON endpoint if one answers, otherwise a page. */
    private function route(string $method, string $uri, array $headers, string $body): Response
    {
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?? '/');
        parse_str((string) (parse_url($uri, PHP_URL_QUERY) ?? ''), $query);
        return $this->endpoints->handle($method, $path === '' ? '/' : $path, $query, $headers, $body)
            ?? $this->pages->handle($method, $uri, $query);
    }

    private function rpc(RpcRequest $request): Response
    {
        $this->project->boot();
        $response = ServerRegistry::handle($request);
        return new Response($response['status'], [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ] + $response['headers'], ServerRegistry::encodeBody($response));
    }
}
