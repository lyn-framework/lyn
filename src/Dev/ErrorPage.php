<?php

declare(strict_types=1);

namespace Lyn\Dev;

use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Project;
use Lyn\Runtime\Html;
use Throwable;

/**
 * Ignition-style developer error page rendered only in dev mode (`App::hot()`).
 * Maps compiled cache paths back to `.lyn` source files and shows source snippets, stack trace,
 * redacted request info, and executed SQL queries.
 */
final class ErrorPage
{
    /**
     * Development (lyn serve): PHP's notices, warnings and deprecations go to the terminal, with the .lyn file and
     * line they came from, instead of into the response. Printed there (PHP's display_errors), they break a
     * server function's JSON (its call fails though the function worked) and put a page into quirks mode, in
     * development only. Errors the code silences (@, error_reporting) stay silent. $project maps compiled files.
     *
     * @param ?callable(string): ?string $sourceOf a compiled file's .lyn source, or null
     */
    public static function logNotices(?callable $sourceOf = null, ?callable $write = null): void
    {
        @ini_set('display_errors', '0');
        $write ??= static fn (string $line) => file_put_contents('php://stderr', $line);
        set_error_handler(static function (int $level, string $message, string $file = '', int $line = 0) use ($sourceOf, $write): bool {
            if ((error_reporting() & $level) === 0) {
                return true; // silenced
            }
            $kind = match ($level) {
                E_DEPRECATED, E_USER_DEPRECATED => 'Deprecated',
                E_NOTICE, E_USER_NOTICE => 'Notice',
                default => 'Warning',
            };
            $where = ($sourceOf !== null ? $sourceOf($file) : null) ?? $file;
            $write("[lyn] PHP {$kind}: {$message} in {$where}:{$line}\n");
            return true;
        });
    }

    /**
     * @param list<array{connection: string, sql: string, bindings: array<int|string, mixed>, durationMs: float, rows: int, time: float}> $queries
     */
    public static function render(Throwable $e, Project $project, Request $request, array $queries = []): Response
    {
        if ($request->expectsJson()) {
            $mappedFile = $project->sourceOfCompiled($e->getFile()) ?? $e->getFile();
            return Response::json([
                'error' => $e->getMessage(),
                'exception' => get_class($e),
                'file' => $mappedFile,
                'line' => $e->getLine(),
            ], 500);
        }

        $mappedFile = $project->sourceOfCompiled($e->getFile()) ?? $e->getFile();
        $sourcePath = is_file($mappedFile) ? $mappedFile : $e->getFile();
        $snippet = self::codeSnippet($sourcePath, $e->getLine(), 8);

        $framesHtml = '';
        foreach ($e->getTrace() as $i => $frame) {
            $fFile = isset($frame['file']) ? ($project->sourceOfCompiled((string) $frame['file']) ?? (string) $frame['file']) : '[internal]';
            $fLine = isset($frame['line']) ? ':' . $frame['line'] : '';
            $call = (isset($frame['class']) ? $frame['class'] . ($frame['type'] ?? '::') : '') . ($frame['function'] ?? '');
            $framesHtml .= '<div class="frame"><span class="idx">#' . $i . '</span>'
                . '<span class="fn">' . Html::escape($call) . '()</span>'
                . '<span class="loc">' . Html::escape($fFile . $fLine) . '</span></div>';
        }

        $headersHtml = '';
        foreach ($request->headers as $k => $v) {
            $val = in_array(strtolower($k), ['cookie', 'authorization', 'x-csrf-token'], true) ? '••••••••' : $v;
            $headersHtml .= '<tr><td>' . Html::escape($k) . '</td><td>' . Html::escape($val) . '</td></tr>';
        }

        $queriesHtml = '';
        foreach ($queries as $q) {
            $queriesHtml .= '<div class="q"><code>' . Html::escape($q['sql']) . '</code>'
                . '<span class="meta">' . $q['durationMs'] . ' ms · ' . $q['rows'] . ' rows</span></div>';
        }
        if ($queriesHtml === '') {
            $queriesHtml = '<p class="muted">No SQL queries executed.</p>';
        }

        $class = Html::escape(get_class($e));
        $msg = Html::escape($e->getMessage());
        $loc = Html::escape($mappedFile . ':' . $e->getLine());
        $reqLine = Html::escape($request->method . ' ' . $request->uri);

        $html = <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$class} — Lyn Dev Error</title>
<style>
  :root{--bg:#0b0e11;--card:#12161c;--border:#262e38;--text:#e6edf3;--muted:#8b949e;--accent:#f43f5e;--code:#0d1117;--hl:rgba(244,63,94,.18)}
  *{box-sizing:border-box} body{margin:0;background:var(--bg);color:var(--text);font:14px/1.5 ui-sans-serif,system-ui,-apple-system,sans-serif}
  .wrap{max-width:1080px;margin:0 auto;padding:28px 20px 60px}
  .top{display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;font-size:12px;color:var(--muted)}
  .badge{background:rgba(244,63,94,.15);color:#fda4af;border:1px solid rgba(244,63,94,.35);padding:3px 9px;border-radius:999px;font-weight:600}
  .studio-link{color:#93c5fd;text-decoration:none;font-weight:600} .studio-link:hover{text-decoration:underline}
  .hero{background:var(--card);border:1px solid var(--border);border-left:4px solid var(--accent);border-radius:10px;padding:20px 22px;margin-bottom:18px}
  .hero .cls{color:#fda4af;font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:13px}
  .hero h1{margin:6px 0 8px;font-size:21px;line-height:1.3;word-break:break-word}
  .hero .loc{color:var(--muted);font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12px}
  .card{background:var(--card);border:1px solid var(--border);border-radius:10px;margin-bottom:16px;overflow:hidden}
  .card h2{margin:0;padding:12px 16px;font-size:13px;text-transform:uppercase;letter-spacing:.06em;color:var(--muted);border-bottom:1px solid var(--border)}
  .code{background:var(--code);font:13px/1.6 ui-monospace,SFMono-Regular,Menlo,monospace;overflow-x:auto;padding:8px 0}
  .line{display:flex;padding:0 16px;white-space:pre}
  .line.active{background:var(--hl);border-left:3px solid var(--accent);padding-left:13px}
  .ln{width:48px;color:#5b6e8c;user-select:none;flex-shrink:0}
  .frame{display:grid;grid-template-columns:40px 1fr auto;gap:12px;padding:9px 16px;border-bottom:1px solid var(--border);font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12px}
  .frame:last-child{border-bottom:none}
  .idx{color:var(--muted)} .fn{color:#93c5fd} .loc{color:var(--muted)}
  table{width:100%;border-collapse:collapse;font-size:12px;font-family:ui-monospace,SFMono-Regular,Menlo,monospace}
  td{padding:8px 16px;border-bottom:1px solid var(--border);vertical-align:top} td:first-child{color:#93c5fd;width:220px}
  .q{display:flex;justify-content:space-between;gap:16px;padding:10px 16px;border-bottom:1px solid var(--border);font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12px}
  .q .meta{color:var(--muted);white-space:nowrap} .muted{color:var(--muted);padding:12px 16px;margin:0}
</style>
</head>
<body>
<div class="wrap">
  <div class="top">
    <div><span class="badge">500</span> &nbsp;<code>{$reqLine}</code></div>
    <a class="studio-link" href="/_lyn/studio">Open Lyn Studio →</a>
  </div>
  <div class="hero">
    <div class="cls">{$class}</div>
    <h1>{$msg}</h1>
    <div class="loc">{$loc}</div>
  </div>
  <div class="card">
    <h2>Source</h2>
    <div class="code">{$snippet}</div>
  </div>
  <div class="card">
    <h2>Stack Trace</h2>
    {$framesHtml}
  </div>
  <div class="card">
    <h2>SQL Queries</h2>
    {$queriesHtml}
  </div>
  <div class="card">
    <h2>Request Headers</h2>
    <table>{$headersHtml}</table>
  </div>
</div>
</body>
</html>
HTML;

        return new Response(500, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store'], $html);
    }

    private static function codeSnippet(string $file, int $line, int $radius): string
    {
        if (!is_file($file)) {
            return '<div class="line"><span class="ln">-</span><span>Source file unavailable</span></div>';
        }
        $lines = @file($file, FILE_IGNORE_NEW_LINES);
        if (!is_array($lines)) {
            return '';
        }
        $start = max(1, $line - $radius);
        $end = min(count($lines), $line + $radius);
        $out = '';
        for ($n = $start; $n <= $end; $n++) {
            $cls = $n === $line ? 'line active' : 'line';
            $out .= '<div class="' . $cls . '"><span class="ln">' . $n . '</span><span>' . Html::escape($lines[$n - 1] ?? '') . '</span></div>';
        }
        return $out;
    }
}
