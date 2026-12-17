<?php

declare(strict_types=1);

namespace Lyn\Cli;

use Lyn\Compiler\CompileError;
use Lyn\Project;

/**
 * Output of `check` and `list`, shared by the lyn command and the Laravel Artisan commands.
 */
final class Reports
{
    /**
     * @param list<CompileError> $problems
     * @return array{0: string, 1: string, 2: int} standard output, summary for standard error, exit code
     */
    public static function check(array $problems, string $format, int $fileCount, ?Project $project): array
    {
        $out = '';
        if ($format === 'json') {
            $out = json_encode(array_map(static fn (CompileError $e): array => [
                'file' => $e->sourcePath,
                'line' => $e->sourceLine,
                'column' => $e->sourceColumn,
                'message' => $e->reason,
            ], $problems), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
            return [$out, '', $problems === [] ? 0 : 1];
        }

        foreach ($problems as $e) {
            $out .= $format === 'github'
                ? sprintf(
                    "::error file=%s,line=%d,col=%d,title=Lyn::%s\n",
                    $e->sourcePath ?? '',
                    $e->sourceLine ?? 1,
                    $e->sourceColumn ?? 1,
                    str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $e->reason),
                )
                : $e->getMessage() . "\n";
        }

        if ($problems === []) {
            $detail = $project !== null
                ? sprintf(' (%s, %s%s)', self::plural(count($project->components()), 'component'), self::plural(count($project->serverFunctions()), 'server function'),
                    ($n = count($project->routes()->endpoints())) > 0 ? ', ' . self::plural($n, 'endpoint') : '')
                : '';
            return [$out, "No problems in {$fileCount} file" . ($fileCount === 1 ? '' : 's') . "{$detail}.\n", 0];
        }
        $files = count(array_unique(array_map(static fn (CompileError $e): string => (string) $e->sourcePath, $problems)));
        $summary = sprintf("%d problem%s in %d file%s.\n", count($problems), count($problems) === 1 ? '' : 's', $files, $files === 1 ? '' : 's');
        return [$out, $summary, 1];
    }

    public static function list(Project $project, bool $json): string
    {
        $components = $project->components();
        $functions = $project->serverFunctions();
        $pages = [];
        foreach ($project->routes()->all() as $route) {
            $pages[] = [
                'path' => $route->path,
                'component' => $route->component,
                'layouts' => $route->layouts,
                'query' => array_values(array_map(
                    static fn (array $p): string => $p['name'],
                    array_filter($route->params, static fn (array $p): bool => !str_contains($route->path, '{' . $p['name'] . '}')),
                )),
                'file' => $project->display($route->file),
            ];
        }

        $endpoints = [];
        foreach ($project->routes()->endpoints() as $endpoint) {
            $endpoints[] = [
                'method' => $endpoint->method,
                'path' => $endpoint->path,
                'function' => $endpoint->function,
                // What the client sends: not the path's placeholders, nor a Request parameter (the request itself)
                ($endpoint->takesBody() ? 'body' : 'query') => array_values(array_map(
                    static fn (array $p): string => $p['name'],
                    array_filter($endpoint->params, static fn (array $p): bool => !in_array($p['name'], $endpoint->placeholders, true)
                        && !in_array(strtolower(ltrim(trim($p['type']), '?\\')), ['request', 'lyn\\http\\request'], true)),
                )),
                'file' => $project->display($endpoint->file),
            ];
        }

        if ($json) {
            return json_encode(['pages' => $pages, 'endpoints' => $endpoints, 'navigation' => $project->navigation(), 'components' => $components, 'serverFunctions' => $functions], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        }

        $out = '';
        if ($pages !== []) {
            $out .= 'Pages (' . count($pages) . ', navigation: ' . $project->navigation() . ")\n";
            $width = max([4, ...array_map(static fn (array $p): int => strlen($p['path']), $pages)]);
            foreach ($pages as $page) {
                $out .= sprintf(
                    "  %-{$width}s  %s%s%s\n",
                    $page['path'],
                    $page['component'],
                    $page['query'] === [] ? '' : '  ?' . implode('&', $page['query']),
                    $page['layouts'] === [] ? '' : '  in ' . implode(' > ', $page['layouts']),
                );
            }
            if (($notFound = $project->routes()->notFound()) !== null) {
                $out .= sprintf("  %-{$width}s  %s\n", '404', $notFound);
            }
            $out .= "\n";
        }
        if ($endpoints !== []) {
            $out .= 'Endpoints (' . count($endpoints) . ")\n";
            $width = max([4, ...array_map(static fn (array $e): int => strlen($e['path']), $endpoints)]);
            foreach ($endpoints as $endpoint) {
                $from = isset($endpoint['body']) ? ($endpoint['body'] === [] ? '' : '  {' . implode(', ', $endpoint['body']) . '}')
                    : ($endpoint['query'] === [] ? '' : '  ?' . implode('&', $endpoint['query']));
                $out .= sprintf("  %-6s %-{$width}s  %s()%s\n", $endpoint['method'], $endpoint['path'], $endpoint['function'], $from);
            }
            $out .= "\n";
        }
        $out .= 'Components (' . count($components) . ")\n";
        $width = max([10, ...array_map('strlen', array_keys($components))]);
        foreach ($components as $fqn => $info) {
            $props = array_map(static fn (array $p): string => $p['name'] . ($p['optional'] ? '?' : ''), $info['props']);
            $out .= sprintf(
                "  %-{$width}s  %-7s %s:%d%s\n",
                $fqn,
                $info['interactive'] ? 'island' : 'static',
                $info['path'],
                $info['line'],
                $props === [] ? '' : '  (' . implode(', ', $props) . ')',
            );
        }

        $out .= "\nServer functions (" . count($functions) . ") - reachable from the browser by anyone who can load your pages\n";
        if ($functions === []) {
            $out .= "  (none)\n";
        }
        foreach ($functions as $fqn => $info) {
            $out .= "  {$fqn}()  {$info['path']}:{$info['line']}\n";
            foreach ($info['callers'] as $caller) {
                $out .= "      called from {$caller}\n";
            }
            if (isset($info['why'])) {
                $out .= "      on the server, as the browser can't run it: {$info['why']}\n";
            }
        }
        return $out;
    }

    private static function plural(int $n, string $word): string
    {
        return $n . ' ' . $word . ($n === 1 ? '' : 's');
    }
}
