<?php

declare(strict_types=1);

namespace Lyn\Cli;

use Lyn\Compiler\CompileError;
use Lyn\Dev\Hmr;
use Lyn\Dev\HmrBinary;
use Lyn\Lyn;
use Lyn\Project;
use RuntimeException;
use Throwable;

final class Application
{
    public function run(array $argv): int
    {
        $args = array_slice($argv, 1);
        $command = $args[0] ?? 'help';
        $rest = array_slice($args, 1);

        try {
            return match ($command) {
                'compile' => $this->handleCompile($rest),
                'build' => $this->handleBuild($rest),
                'serve' => $this->handleServe($rest),
                'check' => $this->handleCheck($rest),
                'list' => $this->handleList($rest),
                'cache' => $this->handleCache($rest),
                'clear' => $this->handleClear($rest),
                'make' => $this->handleMake($rest),
                'hmr' => $this->handleHmr($rest),
                'help', '--help', '-h' => $this->handleHelp(),
                default => $this->handleUnknown($command),
            };
        } catch (CompileError $e) {
            fwrite(STDERR, "[lyn] Compile error: {$e->getMessage()}\n");
            return 1;
        } catch (Throwable $e) {
            fwrite(STDERR, "[lyn] Error: {$e->getMessage()}\n");
            return 1;
        }
    }

    private function handleCompile(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        $file = $positional[0] ?? null;
        if ($file === null) {
            fwrite(STDERR, "Usage: lyn compile <file.lyn> [--out-php=path] [--out-js=path]\n");
            return 1;
        }
        if (!is_file($file)) {
            fwrite(STDERR, "File not found: {$file}\n");
            return 1;
        }

        [$project] = $this->open($file);
        if ($project !== null) {
            $compiled = $project->compileFile($file);
        } else {
            try {
                // (with its path: the browser code's source map points at the file)
                $compiled = Lyn::compileSource((string) file_get_contents($file), realpath($file) ?: $file);
            } catch (CompileError $e) {
                throw $e->withPath($file);
            }
        }

        if (isset($flags['out-php'])) {
            file_put_contents($flags['out-php'], $compiled->phpCode);
            echo "Wrote compiled PHP -> {$flags['out-php']}\n";
        }
        if (isset($flags['out-js'])) {
            file_put_contents($flags['out-js'], $compiled->jsCode);
            echo "Wrote compiled JS  -> {$flags['out-js']}\n";
        }

        if (!isset($flags['out-php']) && !isset($flags['out-js'])) {
            echo "=== Components ===\n";
            echo implode(', ', $compiled->componentNames) ?: '(none)';
            echo "\n\n=== Server Functions (called from event handlers) ===\n";
            echo implode(', ', $compiled->serverFunctions) ?: '(none)';
            echo "\n\n=== Compiled PHP ===\n{$compiled->phpCode}\n";
            echo "\n=== Compiled JS ===\n" . ($compiled->jsCode !== '' ? $compiled->jsCode : '(static, zero JS)') . "\n";
        }

        return 0;
    }

    private function handleBuild(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        [$project, $file] = $this->open($positional[0] ?? null, preferProject: true);

        $outDir = $flags['out'] ?? 'dist';
        $root = $flags['root'] ?? 'App';
        $title = $flags['title'] ?? 'Lyn App';

        $artifacts = Lyn::build(
            sourcePath: $project ?? $file,
            outDir: $outDir,
            rootComponent: $root,
            title: $title,
        );

        echo "Built Lyn app into {$outDir}/:\n";
        echo "  HTML:    {$artifacts['html']}\n";
        echo "  JS:      {$artifacts['js']}\n";
        echo "  Runtime: {$artifacts['runtime']}\n";

        if ($artifacts['serverFunctions'] !== []) {
            $list = implode('(), ', $artifacts['serverFunctions']) . '()';
            $target = $project !== null ? 'your Lyn\\Project' : "'{$file}'";
            fwrite(STDERR, "\n[lyn] Warning: event handlers call server functions ({$list}).\n"
                . "  A static build has no PHP backend, so these calls will fail unless the page is served by PHP\n"
                . "  and POST /_lyn/rpc is routed to \\Lyn\\Lyn::serveRpc({$target}).\n");
        }

        return 0;
    }

    private function handleCheck(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        [$project, $file] = $this->open($positional[0] ?? null, preferProject: true);
        $format = $flags['format'] ?? 'text';

        if ($project === null) {
            try {
                Lyn::compileSource((string) file_get_contents($file));
                $problems = [];
            } catch (CompileError $e) {
                $problems = [$e->withPath($file)];
            }
            $fileCount = 1;
        } else {
            $problems = $project->check();
            $fileCount = count($project->files());
        }

        [$out, $summary, $code] = Reports::check($problems, $format, $fileCount, $project);
        echo $out;
        fwrite(STDERR, $summary);
        return $code;
    }

    private function handleList(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        [$project] = $this->open($positional[0] ?? null, preferProject: true, requireProject: true);
        $project->refresh();
        echo Reports::list($project, isset($flags['json']));

        $problems = $project->problems();
        if ($problems !== []) {
            fwrite(STDERR, "\n" . count($problems) . " file(s) have problems; run `lyn check` to see them.\n");
        }
        return 0;
    }

    private function handleCache(array $args): int
    {
        [$positional] = $this->parseArgs($args);
        [$project] = $this->open($positional[0] ?? null, preferProject: true, requireProject: true);
        $problems = $project->freeze();
        foreach ($problems as $e) {
            fwrite(STDERR, $e->getMessage() . "\n");
        }
        if ($problems !== []) {
            fwrite(STDERR, "Not cached: fix the problems above first.\n");
            return 1;
        }
        $n = count($project->files());
        echo "Compiled {$n} file" . ($n === 1 ? '' : 's') . " into {$project->cacheDir()} (frozen: sources are no longer checked for changes; run `lyn clear` to undo).\n";
        return 0;
    }

    private function handleClear(array $args): int
    {
        [$positional] = $this->parseArgs($args);
        [$project] = $this->open($positional[0] ?? null, preferProject: true, requireProject: true);
        $project->clear();
        echo "Cleared {$project->cacheDir()}.\n";
        return 0;
    }

    private function handleMake(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        $name = $positional[0] ?? null;
        if ($name === null) {
            fwrite(STDERR, "Usage: lyn make <Folder/ComponentName> [target] [--island]\n");
            return 1;
        }
        [$project] = $this->open($positional[1] ?? null, preferProject: true, requireProject: true);
        $sources = $project->sources();
        $dir = array_key_first($sources);
        $path = Scaffold::component($name, $dir, $sources[$dir], isset($flags['island']));
        echo 'Created ' . $project->display($path) . "\n";
        return 0;
    }

    private function handleServe(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        $host = $flags['host'] ?? '127.0.0.1';
        $port = $flags['port'] ?? '8080';
        $rootComponent = $flags['root'] ?? 'App';
        $title = $flags['title'] ?? 'Lyn Dev Server';
        $hot = !isset($flags['no-hot']);

        $target = $positional[0] ?? (Project::findConfig((string) getcwd()) !== null ? null : 'examples/app.lyn');
        [$project, $file, $projectCode] = $this->open($target, preferProject: true);
        if ($project !== null) {
            $project->refresh();
            $sourceCode = $projectCode;
            $label = "project {$project->cacheDir()}";
        } else {
            $sourceCode = var_export((string) realpath($file), true);
            $label = "entry: {$file}";
        }

        $frameworkRoot = dirname(__DIR__, 2);
        $routerPath = sys_get_temp_dir() . '/lyn_dev_router_' . getmypid() . '.php';
        $docRoot = null;

        if ($project !== null && ($project->routes()->all() !== [] || $project->routes()->endpoints() !== [])) {
            // A project with pages or endpoints: serve the whole app, the way public/index.php with \Lyn\Http\App does
            $public = $project->basePath() . '/public';
            $docRoot = is_dir($public) ? $public : null;
            $routerCode = $this->pagesRouter($frameworkRoot, $projectCode, $docRoot, $hot);
            $pages = count($project->routes()->all());
            $endpoints = count($project->routes()->endpoints());
            $label = "{$pages} page" . ($pages === 1 ? '' : 's')
                . ($endpoints > 0 ? ", {$endpoints} endpoint" . ($endpoints === 1 ? '' : 's') : '')
                . ", navigation: {$project->navigation()}"
                . ($docRoot !== null ? ', static files from ' . $project->display($docRoot) : '');
            $rootComponent = null;
        } else {
            if ($project !== null) {
                $rootComponent = $project->resolveComponentName($rootComponent);
            }
            $routerCode = $this->componentRouter($frameworkRoot, $sourceCode, $rootComponent, $title, $hot);
        }

        file_put_contents($routerPath, $routerCode);
        register_shutdown_function(static fn () => @unlink($routerPath));

        // Pushed hot reloading: the lyn-hmr binary takes the port and runs PHP behind it
        $binary = $hot && !isset($flags['poll']) ? HmrBinary::find() : null;
        $reload = !$hot ? '' : ($binary !== null ? ', hot reloading: push' : ', hot reloading: polling');

        echo "Lyn dev server running at http://{$host}:{$port} ({$label}"
            . ($rootComponent !== null ? ", root: <{$rootComponent} />" : '') . $reload . ")\n";
        if ($hot && $binary === null && !isset($flags['poll'])) {
            echo "Run `lyn hmr install` to push changes to the browser the moment you save, instead of polling.\n";
        }
        echo "Press Ctrl+C to stop.\n";

        if ($binary !== null) {
            $internal = '127.0.0.1:' . HmrBinary::freePort();
            $server = [self::php(), '-S', $internal];
            if ($docRoot !== null) {
                array_push($server, '-t', $docRoot);
            }
            $server[] = $routerPath;
            $hmr = new Hmr($project ?? (string) realpath((string) $file), $docRoot);
            $exitCode = HmrBinary::run(HmrBinary::command($binary, $hmr, "{$host}:{$port}", $internal, $server));
            @unlink($routerPath);
            return $exitCode;
        }

        $server = [self::php(), '-S', "{$host}:{$port}"];
        if ($docRoot !== null) {
            array_push($server, '-t', $docRoot);
        }
        $server[] = $routerPath;
        // Waits so the router file is removed after Ctrl+C, and passes a SIGTERM on to the server
        $exitCode = HmrBinary::run($server);
        @unlink($routerPath);

        return $exitCode;
    }

    /**
     * The php binary that runs the dev server: the one running lyn, unless that is phpdbg (`phpdbg bin/lyn serve`),
     * whose -S sets the SAPI name instead of starting a server; then the php CLI installed next to it.
     */
    private static function php(): string
    {
        $cli = PHP_BINDIR . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php');
        return PHP_SAPI === 'phpdbg' && is_file($cli) ? $cli : PHP_BINARY;
    }

    /** The dev server's router for a project with pages: every URL goes to \Lyn\Http\App. */
    private function pagesRouter(string $frameworkRoot, string $projectCode, ?string $docRoot, bool $hot): string
    {
        return sprintf(
            <<<'PHP'
<?php
require_once %s;
\Lyn\Autoloader::register();

// Files in public/ (images, CSS) are served as they are
if (%s && ($_SERVER['REQUEST_URI'] ?? '/') !== '/') {
    $file = realpath($_SERVER['DOCUMENT_ROOT'] . (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/'));
    if ($file !== false && is_file($file) && str_starts_with($file, realpath($_SERVER['DOCUMENT_ROOT']) . DIRECTORY_SEPARATOR)) {
        return false;
    }
}

// Development: show exception messages in the browser, and send components' code readable, with source maps
// to the .lyn files. Never enable debug in production.
\Lyn\Runtime\ServerRegistry::configure(debug: true);
\Lyn\Runtime\ComponentRegistry::debug();
try {
    $app = new \Lyn\Http\App(%s);
    if (%s) {
        $app->hot(%s); // saving a .lyn file updates open pages, keeping their state
    }
    $app->run();
} catch (\Throwable $e) {
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    $kind = $e instanceof \Lyn\Compiler\CompileError ? 'Compile error' : get_class($e);
    echo '<!DOCTYPE html><meta charset="utf-8"><title>Lyn error</title>'
        . '<pre style="white-space:pre-wrap;font:14px/1.5 ui-monospace,monospace;padding:1.5rem;color:#b91c1c">'
        . htmlspecialchars($kind . ': ' . $e->getMessage() . "\n\n" . $e->getFile() . ':' . $e->getLine(), ENT_QUOTES) . '</pre>';
    file_put_contents('php://stderr', "[lyn] {$kind}: {$e->getMessage()}\n");
}
return true;
PHP,
            var_export($frameworkRoot . '/src/Autoloader.php', true),
            $docRoot !== null ? 'true' : 'false',
            $projectCode,
            $hot ? 'true' : 'false',
            var_export($docRoot, true),
        );
    }

    /** The dev server's router for one root component at /. */
    private function componentRouter(string $frameworkRoot, string $sourceCode, string $rootComponent, string $title, bool $hot): string
    {
        return sprintf(
            <<<'PHP'
<?php
require_once %s;
\Lyn\Autoloader::register();

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
// Development: components' code readable, each its own script with a source map to its .lyn file
\Lyn\Runtime\ComponentRegistry::debug();
$source = %s;
if ($source instanceof \Lyn\Project) {
    $source->runBootstrap();
}

if ($uri === '/lyn.js') {
    $part = isset($_GET['part']) && is_string($_GET['part']) ? $_GET['part'] : null;
    if (!\Lyn\Runtime\BrowserRuntime::isPart($part)) {
        http_response_code(404);
        return true;
    }
    header('Content-Type: application/javascript; charset=utf-8');
    echo \Lyn\Runtime\BrowserRuntime::source($part);
    return true;
}

if ($uri === '/_lyn/rpc') {
    // Development: show exception messages in the browser. Never enable debug in production.
    \Lyn\Runtime\ServerRegistry::configure(debug: true);
    \Lyn\Lyn::serveRpc($source);
    return true;
}

$hot = %s;
if ($hot && $uri === \Lyn\Dev\Hmr::PATH) {
    (new \Lyn\Dev\Hmr($source))->response()->send();
    return true;
}

if ($uri === '/' || $uri === '/index.html') {
    header('Content-Type: text/html; charset=utf-8');
    try {
        echo \Lyn\Lyn::renderPage(
            sourcePath: $source,
            rootComponent: %s,
            title: %s,
            runtimePath: '/lyn.js',
            headExtra: $hot ? '<meta name="lyn-hmr" content="' . \Lyn\Dev\Hmr::PATH . '">' : '',
            runtimeParts: \Lyn\Runtime\BrowserRuntime::parts(false, $hot),
        );
    } catch (\Throwable $e) {
        http_response_code(500);
        $kind = $e instanceof \Lyn\Compiler\CompileError ? 'Compile error' : get_class($e);
        echo '<!DOCTYPE html><meta charset="utf-8"><title>Lyn error</title>'
            . '<pre style="white-space:pre-wrap;font:14px/1.5 ui-monospace,monospace;padding:1.5rem;color:#b91c1c">'
            . htmlspecialchars($kind . ': ' . $e->getMessage(), ENT_QUOTES) . '</pre>';
        file_put_contents('php://stderr', "[lyn] {$kind}: {$e->getMessage()}\n");
    }
    return true;
}

http_response_code(404);
echo 'Not Found';
return true;
PHP,
            var_export($frameworkRoot . '/src/Autoloader.php', true),
            $sourceCode,
            $hot ? 'true' : 'false',
            var_export($rootComponent, true),
            var_export($title, true),
        );
    }

    /**
     * Opens what a command was pointed at: a lyn.json, a directory (with or without lyn.json), or a
     * .lyn file (which belongs to a project if a lyn.json above it lists its folder).
     *
     * @return array{0: Project|null, 1: string|null, 2: string} the project, the single file, and PHP code that
     *         recreates the project (for the dev server's router)
     */
    private function open(?string $target, bool $preferProject = false, bool $requireProject = false): array
    {
        if ($target === null) {
            $config = Project::findConfig((string) getcwd());
            if ($config === null) {
                throw new RuntimeException('No lyn.json found here or above. Pass a directory, a lyn.json or a .lyn file');
            }
            return $this->openConfig($config);
        }
        if (str_ends_with($target, '.json') && is_file($target)) {
            return $this->openConfig((string) realpath($target));
        }
        if (is_dir($target)) {
            $dir = (string) realpath($target);
            if (is_file($dir . '/lyn.json')) {
                return $this->openConfig($dir . '/lyn.json');
            }
            $cache = sys_get_temp_dir() . '/lyn-cache-' . substr(sha1($dir), 0, 12);
            $project = new Project([$dir], $cache, (string) getcwd());
            $code = 'new \Lyn\Project([' . var_export($dir, true) . '], ' . var_export($cache, true) . ', ' . var_export((string) getcwd(), true) . ')';
            return [$project, null, $code];
        }
        if (!is_file($target)) {
            throw new RuntimeException("Not found: {$target}");
        }
        $config = Project::findConfig($target);
        if ($config !== null) {
            [$project, , $code] = $this->openConfig($config);
            if ($project->contains($target)) {
                return [$project, $target, $code];
            }
        }
        if ($requireProject) {
            throw new RuntimeException("{$target} is a single file; this command works on a project (a directory or lyn.json)");
        }
        return [null, $target, ''];
    }

    /** @return array{0: Project, 1: null, 2: string} */
    private function openConfig(string $config): array
    {
        return [Project::fromConfigFile($config), null, '\Lyn\Project::fromConfigFile(' . var_export($config, true) . ')'];
    }

    private function handleHmr(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        $action = $positional[0] ?? 'status';
        if ($action === 'install') {
            $release = $flags['release'] ?? null;
            $name = HmrBinary::fileName($flags['os'] ?? null, $flags['arch'] ?? null);
            echo 'Downloading ' . $name . ' from ' . HmrBinary::RELEASES . ($release !== null ? " ({$release})" : ' (latest)') . "...\n";
            $path = HmrBinary::install($release, $flags['to'] ?? null, $flags['os'] ?? null, $flags['arch'] ?? null);
            $version = HmrBinary::version($path);
            echo "Installed {$path}" . ($version !== null ? " ({$version})" : '') . "\n";
            echo "`lyn serve` now pushes changes to the browser.\n";
            return 0;
        }
        if ($action !== 'status') {
            fwrite(STDERR, "Usage: lyn hmr [status] | lyn hmr install [--release=v1.0.0] [--to=dir]\n");
            return 1;
        }
        $binary = HmrBinary::find();
        if ($binary === null) {
            echo 'No lyn-hmr binary for this machine (' . HmrBinary::fileName() . "): pages poll for changes.\n";
            echo "Install it with `lyn hmr install`, or set LYN_HMR_BIN to its path.\n";
            return 1;
        }
        $version = HmrBinary::version($binary);
        if ($version === null) {
            echo "{$binary} doesn't run on this machine. Run `lyn hmr install` for this machine's build.\n";
            return 1;
        }
        echo "{$binary}\n{$version}\n";
        return 0;
    }

    private function handleHelp(): int
    {
        echo <<<TEXT
Lyn - PHP components with JSX, rendered on the server and updated in the browser

A project is a directory of .lyn files (or a lyn.json listing them). Commands that take [target]
use the lyn.json in the current directory when no target is given.

Usage:
  lyn check [target] [--format=text|github|json]
      Compile every file and report every problem with file:line:column. Exit code 1 if any (for CI).

  lyn list [target] [--json]
      List pages and their URLs, components, and the server functions the browser can call with the
      handlers that call them.

  lyn serve [target] [--host=127.0.0.1] [--port=8080] [--root=App] [--no-hot] [--poll]
      Development server; recompiles changed files on each request. A project with pages is served
      whole (static files from its public/ folder); otherwise the --root component is rendered at /.
      Saving a file updates open pages in place and keeps their state (--no-hot to turn that off).
      Components' code comes readable, with source maps to the .lyn files, for DevTools.
      With the lyn-hmr binary installed, changes are pushed the moment you save (--poll: don't).

  lyn hmr [install] [--release=v1.0.0] [--to=dir]
      Show the lyn-hmr binary in use, or download this machine's build (macOS, Linux, Windows).

  lyn build [target] [--out=dist] [--root=App] [--title="My App"]
      Static HTML + JS output (index.html, app.js, lyn.js).

  lyn cache [target]
      Compile everything for production and freeze the cache (sources are no longer checked).

  lyn clear [target]
      Delete the compiled cache.

  lyn make <Folder/Name> [target] [--island]
      Create a component file in the first source directory, with the namespace its folder maps to.

  lyn compile <file.lyn> [--out-php=file] [--out-js=file]
      Show the PHP and JavaScript one file compiles to.

TEXT;
        return 0;
    }

    private function handleUnknown(string $command): int
    {
        fwrite(STDERR, "Unknown command: {$command}\n\n");
        $this->handleHelp();
        return 1;
    }

    /**
     * @return array{0: string[], 1: array<string, string>}
     */
    private function parseArgs(array $args): array
    {
        $positional = [];
        $flags = [];
        foreach ($args as $arg) {
            if (str_starts_with($arg, '--')) {
                $eq = strpos($arg, '=');
                if ($eq !== false) {
                    $flags[substr($arg, 2, $eq - 2)] = substr($arg, $eq + 1);
                } else {
                    $flags[substr($arg, 2)] = '1';
                }
            } else {
                $positional[] = $arg;
            }
        }
        return [$positional, $flags];
    }
}
