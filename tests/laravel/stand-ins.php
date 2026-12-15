<?php

// Stand-ins for the few Laravel and Symfony classes and functions Lyn's Laravel adapter uses (Laravel itself is
// not a dependency): just enough of them, recording what the adapter asks of them. Used by tests/laravel/app.php.

namespace Symfony\Component\HttpFoundation {
    class HeaderBag
    {
        public function __construct(public array $h = []) {}
        public function all(): array { return $this->h; }
        public function get($k, $d = null) { return $this->h[strtolower($k)][0] ?? $d; }
    }
    class Response
    {
        public HeaderBag $headers;
        public function __construct(public string $content = '', public int $status = 200, array $headers = [])
        {
            $this->headers = new HeaderBag(array_change_key_case(array_map(fn ($v) => [$v], $headers)));
        }
        public function getContent() { return $this->content; }
        public function setContent($c) { $this->content = $c; return $this; }
    }
    class StreamedResponse extends Response {}
    class BinaryFileResponse extends Response {}
}

namespace Illuminate\Http {
    class Response extends \Symfony\Component\HttpFoundation\Response {}
    class Request
    {
        public \Symfony\Component\HttpFoundation\HeaderBag $headers;
        public \Symfony\Component\HttpFoundation\HeaderBag $query;
        public function __construct(private string $method, private string $path = '/', array $q = [], private bool $session = false)
        {
            $this->headers = new \Symfony\Component\HttpFoundation\HeaderBag([]);
            $this->query = new \Symfony\Component\HttpFoundation\HeaderBag($q);
        }
        public function path(): string { return $this->path; }
        public function getMethod(): string { return $this->method; }
        public function getContent(): string { return ''; }
        public function query($k) { return $this->query->h[$k] ?? null; }
        public function hasSession(): bool { return $this->session; }
    }
}

namespace Illuminate\Contracts\Http {
    interface Kernel {}
}

namespace Illuminate\Foundation {
    /** The container: services, paths, the environment. */
    class Application implements \ArrayAccess
    {
        public array $bindings = [];
        public array $instances = [];
        public bool $console = true;
        public string $env = 'local';
        public bool $unitTests = false;
        public function __construct(public string $base) { $this->instances['config'] = new Config(); }
        public function singleton($id, $make) { $this->bindings[$id] = $make; unset($this->instances[$id]); }
        public function instance($id, $object) { $this->instances[$id] = $object; }
        public function make($id) { return $this->instances[$id] ??= ($this->bindings[$id] ?? fn () => new $id())($this); }
        public function basePath($p = '') { return $this->base . ($p === '' ? '' : '/' . $p); }
        public function configPath($p = '') { return $this->basePath('config/' . $p); }
        public function storagePath($p = '') { return $this->basePath('storage' . ($p === '' ? '' : '/' . $p)); }
        public function publicPath() { return $this->basePath('public'); }
        public function resourcePath($p = '') { return $this->basePath('resources/' . $p); }
        public function runningInConsole() { return $this->console; }
        public function environment($e) { return $this->env === $e; }
        public function runningUnitTests() { return $this->unitTests; }
        public function getLocale() { return 'en_US'; }
        public function offsetExists($k): bool { return true; }
        public function offsetGet($k): mixed { return $this->make($k); }
        public function offsetSet($k, $v): void { $this->instances[$k] = $v; }
        public function offsetUnset($k): void {}
    }
    class Config implements \ArrayAccess
    {
        public array $items = [];
        public function get($key, $default = null)
        {
            $value = $this->items;
            foreach (explode('.', $key) as $part) {
                if (!is_array($value) || !array_key_exists($part, $value)) {
                    return $default;
                }
                $value = $value[$part];
            }
            return $value;
        }
        public function set($key, $value)
        {
            $at = &$this->items;
            foreach (explode('.', $key) as $part) {
                $at = &$at[$part];
            }
            $at = $value;
        }
        public function offsetExists($k): bool { return isset($this->items[$k]); }
        public function offsetGet($k): mixed { return $this->items[$k] ?? null; }
        public function offsetSet($k, $v): void { $this->items[$k] = $v; }
        public function offsetUnset($k): void { unset($this->items[$k]); }
    }
    class Kernel implements \Illuminate\Contracts\Http\Kernel
    {
        public array $middleware = [];
        public function pushMiddleware($m) { $this->middleware[] = $m; }
    }
}

namespace Illuminate\Support {
    abstract class ServiceProvider
    {
        public array $published = [];
        public array $commands = [];
        public array $optimizes = [];
        public function __construct(public $app) {}
        protected function mergeConfigFrom($path, $key)
        {
            $config = $this->app['config'];
            $config[$key] = array_merge(require $path, $config[$key] ?? []);
        }
        protected function publishes(array $paths, $group) { $this->published[$group] = $paths; }
        protected function loadRoutesFrom($path) { require $path; }
        protected function commands(array $commands) { $this->commands = $commands; }
        protected function optimizes(...$args) { $this->optimizes = $args; }
    }
    class HtmlString
    {
        public function __construct(public string $html) {}
        public function toHtml() { return $this->html; }
    }
}

namespace Illuminate\Support\Facades {
    class Route
    {
        public static array $added = [];
        public static function __callStatic($verb, $args)
        {
            self::$added[] = [$verb, ...array_map(fn ($a) => is_array($a) ? implode(',', $a) : $a, $args)];
            return new static();
        }
        public function middleware($m) { self::$added[count(self::$added) - 1][] = implode(',', (array) $m); return $this; }
        public function name($n) { self::$added[count(self::$added) - 1][] = 'name:' . $n; return $this; }
    }
    class Blade
    {
        public static array $directives = [];
        public static function directive($name, $compile) { self::$directives[$name] = $compile; }
    }
}

namespace Illuminate\Console {
    class Components
    {
        public array $lines = [];
        public function info($s) { $this->lines[] = 'info: ' . $s; }
        public function error($s) { $this->lines[] = 'error: ' . $s; }
        public function warn($s) { $this->lines[] = 'warn: ' . $s; }
    }
    class Output
    {
        public string $text = '';
        public function write($s) { $this->text .= $s; }
    }
    abstract class Command
    {
        public const SUCCESS = 0;
        public const FAILURE = 1;
        public Components $components;
        public Output $output;
        public $laravel;
        public array $options = [];
        public array $arguments = [];
        public array $calls = [];
        public function __construct() { $this->components = new Components(); $this->output = new Output(); $this->laravel = app(); }
        public function option($k) { return $this->options[$k] ?? null; }
        public function argument($k) { return $this->arguments[$k] ?? null; }
        public function line($s) { $this->output->write($s . "\n"); }
        public function newLine() { $this->output->write("\n"); }
        public function call($command, array $args = []) { $this->calls[] = [$command, $args]; return 0; }
    }
}

namespace {
    // Vite comes with Laravel, but an app may not use it: the facade exists only once a test turns it on
    $GLOBALS['viteInstalled'] = false;
    spl_autoload_register(static function (string $class): void {
        if ($class === 'Illuminate\Support\Facades\Vite' && $GLOBALS['viteInstalled']) {
            eval('namespace Illuminate\Support\Facades; class Vite { public static function cspNonce() { return "n0nce"; } }');
        }
    });

    function app($id = null) { return $id === null ? $GLOBALS['app'] : $GLOBALS['app']->make($id); }
    function config($key, $default = null) { return $GLOBALS['app']['config']->get($key, $default); }
    function env($key, $default = null) { return $GLOBALS['env'][$key] ?? $default; }
    function report($e) { $GLOBALS['reported'][] = $e->getMessage(); }
    function base_path($p = '') { return app()->basePath($p); }
    function public_path() { return app()->publicPath(); }
    function resource_path($p = '') { return app()->resourcePath($p); }
    function storage_path($p = '') { return app()->basePath('storage/' . $p); }
    function e($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
    function csrf_token() { return 'tok<en>'; }
}
