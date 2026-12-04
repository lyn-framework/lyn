<?php

/**
 * The editor's bridge to the Lyn compiler. Reads the document's current text on stdin and prints JSON.
 *
 *   php tool.php <autoloader> check  <file path> [no-undefined]   diagnostics, compiled output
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
require_once __DIR__ . '/undefined-variables.php';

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

/**
 * Variables a function reads but nothing sets, found in the compiled PHP (which keeps the source's line
 * numbers) and placed on the same variable in the source.
 *
 * @return list<array{message: string, offset: int, length: int}>
 */
function lyn_tool_undefined(string $php, string $src, string $path, ?\Lyn\Project $project): array
{
    $lookup = static function (string $name) use ($project, $path, $src): ?array {
        $found = $project?->lookup($path, $src, $name);
        if ($found === null) {
            return null;
        }
        $refs = [];
        foreach ($found['params'] as $i => $p) {
            if (!empty($p['byRef'])) {
                $refs[] = $i;
                if (!empty($p['variadic'])) {
                    $refs[] = -1;
                }
            }
        }
        return $refs;
    };
    $lines = explode("\n", $src);
    $lineStart = [0];
    foreach ($lines as $i => $line) {
        $lineStart[$i + 1] = $lineStart[$i] + strlen($line) + 1;
    }

    $out = [];
    foreach ((new LynUndefinedVariables($lookup))->find($php) as $hit) {
        $pattern = '/' . preg_quote($hit['name'], '/') . '(?![A-Za-z0-9_\x80-\xff])/';
        $offset = null;
        // The same line first, then the nearest line that has it
        for ($d = 0; $d < count($lines) && $offset === null; $d++) {
            foreach (array_unique([$hit['line'] - 1 - $d, $hit['line'] - 1 + $d]) as $idx) {
                if (isset($lines[$idx]) && preg_match($pattern, $lines[$idx], $m, PREG_OFFSET_CAPTURE)) {
                    $offset = $lineStart[$idx] + $m[0][1];
                    break;
                }
            }
        }
        if ($offset === null) {
            continue; // made by the compiler, not written in the source
        }
        $out[] = [
            'message' => "Undefined variable {$hit['name']}" . ($hit['suggestion'] !== null ? ". Did you mean {$hit['suggestion']}?" : ''),
            'offset' => $offset,
            'length' => strlen($hit['name']),
            'suggestion' => $hit['suggestion'],
        ];
    }
    return $out;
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
        'warnings' => $lintError === null && ($argv[4] ?? '') !== 'no-undefined' ? lyn_tool_undefined($compiled->phpCode, $src, $path, $project) : [],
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
