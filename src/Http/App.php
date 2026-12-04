<?php

declare(strict_types=1);

namespace Lyn\Http;

use Lyn\Dev\Hmr;
use Lyn\Integration\Islands;
use Lyn\Runtime\BrowserRuntime;
use Lyn\Project;
use Lyn\Routing\Endpoints;
use Lyn\Routing\Pages;
use Lyn\Runtime\RpcRequest;
use Lyn\Runtime\ServerRegistry;

/**
 * A whole Lyn app without a framework: pages, JSON endpoints, server functions and the browser runtime.
 *
 *     // public/index.php
 *     require __DIR__ . '/../vendor/autoload.php';
 *     \Lyn\Http\App::fromConfig(__DIR__ . '/../lyn.json')->run();
 */
final class App
{
    private readonly Islands $islands;
    private readonly Pages $pages;
    private readonly Endpoints $endpoints;
    private ?Hmr $hmr = null;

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
     * Development: hot reloading. Saving a .lyn file updates open pages in place, keeping island state;
     * saving a stylesheet in $publicDir reloads just the stylesheets. `lyn serve` turns it on.
     */
    public function hot(?string $publicDir = null): self
    {
        $this->hmr = new Hmr($this->project, $publicDir);
        $this->islands->hmr(Hmr::PATH);
        return $this;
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
        if (parse_url($uri, PHP_URL_PATH) === $this->rpcPath) {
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
        if ($path === $this->rpcPath) {
            return $this->rpc(new RpcRequest(strtoupper($method), $headers, $body));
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
