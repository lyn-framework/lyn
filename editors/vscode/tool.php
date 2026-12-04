<?php

/**
 * The editor's bridge to the Lyn compiler. Reads the document's current text on stdin and prints JSON.
 *
 *   php tool.php <autoloader> check  <file path>          diagnostics, compiled output
 *   php tool.php <autoloader> lookup <file path> <name>   where a component or function is declared
 *
 * A file inside a project (lyn.json, or a Laravel app with resources/lyn) is compiled against the
 * whole project, so names from other files resolve. The project's own cache is never touched: the editor
 * keeps its own cache in the system temp directory. Anything else is compiled on its own.
 */

declare(strict_types=1);

[, $autoloader, $mode, $path] = $argv + [null, null, null, null];
$written = $argv[4] ?? '';
if (!is_string($autoloader) || !is_string($mode) || !is_string($path)) {
    fwrite(STDERR, "usage: php tool.php <autoloader> check|lookup <file> [name]\n");
    exit(2);
}

require_once $autoloader;
\Lyn\Autoloader::register();

$src = (string) stream_get_contents(STDIN);

function lyn_tool_project(string $path): ?\Lyn\Project
{
    if ($path === '' || !file_exists($path)) {
        return null;
    }
    $probe = \Lyn\Project::locate($path, true);
    if ($probe === null) {
        return null;
    }
    $cache = sys_get_temp_dir() . '/lyn-tooling-' . substr(sha1($probe->cacheDir()), 0, 12);
    return \Lyn\Project::locate($path, true, $cache);
}

function lyn_tool_lint(string $php): array
{
    $proc = proc_open([PHP_BINARY, '-l'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        return [null, null];
    }
    fwrite($pipes[0], $php);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($proc) === 0) {
        return [null, null];
    }
    return [trim($out), preg_match('/on line (\d+)/', $out, $m) ? (int) $m[1] : null];
}

try {
    $project = lyn_tool_project($path);

    if ($mode === 'lookup') {
        $found = $project?->lookup($path, $src, $written);
        echo json_encode(['ok' => true, 'project' => $project !== null, 'symbol' => $found], JSON_UNESCAPED_SLASHES);
        exit(0);
    }

    $compiled = $project !== null ? $project->compileFile($path, $src) : \Lyn\Lyn::compileSource($src);
    [$lintError, $lintLine] = lyn_tool_lint($compiled->phpCode);
    echo json_encode([
        'ok' => $lintError === null,
        'project' => $project !== null,
        'lintError' => $lintError,
        'lintLine' => $lintLine,
        'components' => $compiled->componentNames,
        'serverFunctions' => $compiled->serverFunctions,
        'phpCode' => $compiled->phpCode,
        'jsCode' => $compiled->jsCode,
    ], JSON_UNESCAPED_SLASHES);
} catch (\Lyn\Compiler\CompileError $e) {
    echo json_encode(['ok' => false, 'error' => $e->reason, 'offset' => $e->offset], JSON_UNESCAPED_SLASHES);
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'error' => $e->getMessage(), 'offset' => null], JSON_UNESCAPED_SLASHES);
}
