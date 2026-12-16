<?php

// Stand-ins for Laravel and Symfony classes/functions used to test Lyn\Laravel\* in-process
// (without colliding with Lyn\Runtime\helpers.php's global env() and config()).

namespace Symfony\Component\HttpFoundation {
    if (!class_exists(HeaderBag::class, false)) {
        class HeaderBag
        {
            /** @param array<string, mixed> $h */
            public function __construct(public array $h = []) {}
            /** @return array<string, mixed> */
            public function all(): array { return $this->h; }
            public function get(string $k, mixed $d = null): mixed
            {
                $v = $this->h[strtolower($k)] ?? null;
                return is_array($v) ? ($v[0] ?? $d) : ($v ?? $d);
            }
        }
    }
    if (!class_exists(Response::class, false)) {
        class Response
        {
            /** @var array<int, string> */
            public static array $statusTexts = [
                400 => 'Bad Request',
                403 => 'Forbidden',
                404 => 'Not Found',
                418 => "I'm a teapot",
                422 => 'Unprocessable Content',
                429 => 'Too Many Requests',
            ];
            public HeaderBag $headers;
            /** @param array<string, mixed> $headers */
            public function __construct(public string $content = '', public int $status = 200, array $headers = [])
            {
                $this->headers = new HeaderBag(array_change_key_case(array_map(static fn ($v) => is_array($v) ? $v : [$v], $headers)));
            }
            public function getContent(): string|false { return $this->content; }
            public function setContent(string $c): static { $this->content = $c; return $this; }
        }
    }
    if (!class_exists(StreamedResponse::class, false)) {
        class StreamedResponse extends Response {}
    }
    if (!class_exists(BinaryFileResponse::class, false)) {
        class BinaryFileResponse extends Response {}
    }
}

namespace Symfony\Component\HttpKernel\Exception {
    if (!interface_exists(HttpExceptionInterface::class, false)) {
        interface HttpExceptionInterface extends \Throwable
        {
            public function getStatusCode(): int;
        }
    }
    if (!class_exists(HttpException::class, false)) {
        class HttpException extends \RuntimeException implements HttpExceptionInterface
        {
            public function __construct(private int $statusCode, string $message = '')
            {
                parent::__construct($message);
            }
            public function getStatusCode(): int { return $this->statusCode; }
        }
    }
}

namespace Illuminate\Validation {
    if (!class_exists(ValidationException::class, false)) {
        class ValidationException extends \Exception
        {
            /** @param array<string, list<string>> $errs */
            public function __construct(string $message = 'The given data was invalid.', public int $status = 422, private array $errs = ['email' => ['Invalid email.']])
            {
                parent::__construct($message);
            }
            /** @return array<string, list<string>> */
            public function errors(): array { return $this->errs; }
        }
    }
}

namespace Illuminate\Auth {
    if (!class_exists(AuthenticationException::class, false)) {
        class AuthenticationException extends \Exception {}
    }
}

namespace Illuminate\Auth\Access {
    if (!class_exists(AuthorizationException::class, false)) {
        class AuthorizationException extends \Exception
        {
            public function __construct(string $message = '', private ?int $httpStatus = null)
            {
                parent::__construct($message);
            }
            public function status(): ?int { return $this->httpStatus; }
        }
    }
}

namespace Illuminate\Database\Eloquent {
    if (!class_exists(ModelNotFoundException::class, false)) {
        class ModelNotFoundException extends \RuntimeException {}
    }
}

namespace Illuminate\Http {
    if (!class_exists(Response::class, false)) {
        class Response extends \Symfony\Component\HttpFoundation\Response {}
    }
    if (!class_exists(Request::class, false)) {
        class Request
        {
            public \Symfony\Component\HttpFoundation\HeaderBag $headers;
            public \Symfony\Component\HttpFoundation\HeaderBag $query;
            /**
             * @param array<string, mixed> $q
             * @param array<string, mixed> $headers
             */
            public function __construct(
                private string $method,
                private string $path = '/',
                array $q = [],
                private bool $session = false,
                array $headers = [],
                private string $body = '',
                private string $httpHost = 'app.test',
            ) {
                $this->headers = new \Symfony\Component\HttpFoundation\HeaderBag(array_change_key_case($headers));
                $this->query = new \Symfony\Component\HttpFoundation\HeaderBag($q);
            }
            public function path(): string { return $this->path; }
            public function getMethod(): string { return $this->method; }
            public function getContent(): string { return $this->body; }
            public function getHttpHost(): string { return $this->httpHost; }
            public function query(string $k): mixed { return $this->query->h[$k] ?? null; }
            public function hasSession(): bool { return $this->session; }
        }
    }
}

namespace Illuminate\Contracts\Http {
    if (!interface_exists(Kernel::class, false)) {
        interface Kernel {}
    }
}

namespace Illuminate\Foundation {
    if (!class_exists(Config::class, false)) {
        class Config implements \ArrayAccess
        {
            public function get(string $key, mixed $default = null): mixed
            {
                return \Lyn\Config\Config::get($key, $default);
            }
            public function set(string $key, mixed $value): void
            {
                \Lyn\Config\Config::set($key, $value);
            }
            public function offsetExists(mixed $k): bool
            {
                return \Lyn\Config\Config::has((string) $k);
            }
            public function offsetGet(mixed $k): mixed
            {
                return \Lyn\Config\Config::get((string) $k);
            }
            public function offsetSet(mixed $k, mixed $v): void
            {
                \Lyn\Config\Config::set((string) $k, $v);
            }
            public function offsetUnset(mixed $k): void {}
        }
    }
    if (!class_exists(Kernel::class, false)) {
        class Kernel implements \Illuminate\Contracts\Http\Kernel
        {
            /** @var list<string> */
            public array $middleware = [];
            public function pushMiddleware(string $m): void { $this->middleware[] = $m; }
        }
    }
    if (!class_exists(Application::class, false)) {
        class Application implements \ArrayAccess
        {
            /** @var array<string, callable> */
            public array $bindings = [];
            /** @var array<string, mixed> */
            public array $instances = [];
            public bool $console = true;
            public string $env = 'local';
            public bool $unitTests = false;
            public function __construct(public string $base) { $this->instances['config'] = new Config(); }
            public function singleton(string $id, callable $make): void { $this->bindings[$id] = $make; unset($this->instances[$id]); }
            public function instance(string $id, mixed $object): void { $this->instances[$id] = $object; }
            public function make(string $id): mixed { return $this->instances[$id] ??= ($this->bindings[$id] ?? static fn () => new $id())($this); }
            public function basePath(string $p = ''): string { return $this->base . ($p === '' ? '' : '/' . $p); }
            public function configPath(string $p = ''): string { return $this->basePath('config/' . $p); }
            public function storagePath(string $p = ''): string { return $this->basePath('storage' . ($p === '' ? '' : '/' . $p)); }
            public function publicPath(): string { return $this->basePath('public'); }
            public function resourcePath(string $p = ''): string { return $this->basePath('resources/' . $p); }
            public function runningInConsole(): bool { return $this->console; }
            public function environment(string $e): bool { return $this->env === $e; }
            public function runningUnitTests(): bool { return $this->unitTests; }
            public function getLocale(): string { return 'en_US'; }
            public function offsetExists(mixed $k): bool { return true; }
            public function offsetGet(mixed $k): mixed { return $this->make((string) $k); }
            public function offsetSet(mixed $k, mixed $v): void { $this->instances[(string) $k] = $v; }
            public function offsetUnset(mixed $k): void {}
        }
    }
}

namespace Illuminate\Support {
    if (!class_exists(ServiceProvider::class, false)) {
        abstract class ServiceProvider
        {
            /** @var array<string, array<string, string>> */
            public array $published = [];
            /** @var list<string> */
            public array $commands = [];
            /** @var array<string|int, mixed> */
            public array $optimizes = [];
            public function __construct(public mixed $app) {}
            protected function mergeConfigFrom(string $path, string $key): void
            {
                $config = $this->app['config'];
                $config[$key] = array_merge(require $path, $config[$key] ?? []);
            }
            /** @param array<string, string> $paths */
            protected function publishes(array $paths, string $group): void { $this->published[$group] = $paths; }
            protected function loadRoutesFrom(string $path): void { require $path; }
            /** @param list<string> $commands */
            protected function commands(array $commands): void { $this->commands = $commands; }
            protected function optimizes(mixed ...$args): void { $this->optimizes = $args; }
        }
    }
    if (!class_exists(HtmlString::class, false)) {
        class HtmlString
        {
            public function __construct(public string $html) {}
            public function toHtml(): string { return $this->html; }
        }
    }
}

namespace Illuminate\Support\Facades {
    if (!class_exists(Route::class, false)) {
        class Route
        {
            /** @var list<list<mixed>> */
            public static array $added = [];
            /** @param list<mixed> $args */
            public static function __callStatic(string $verb, array $args): static
            {
                self::$added[] = [$verb, ...array_map(static fn ($a) => is_array($a) ? implode(',', $a) : $a, $args)];
                return new static();
            }
            public function middleware(mixed $m): static { self::$added[count(self::$added) - 1][] = implode(',', (array) $m); return $this; }
            public function name(string $n): static { self::$added[count(self::$added) - 1][] = 'name:' . $n; return $this; }
        }
    }
    if (!class_exists(Blade::class, false)) {
        class Blade
        {
            /** @var array<string, callable> */
            public static array $directives = [];
            public static function directive(string $name, callable $compile): void { self::$directives[$name] = $compile; }
        }
    }
}

namespace Illuminate\Console {
    if (!class_exists(Components::class, false)) {
        class Components
        {
            /** @var list<string> */
            public array $lines = [];
            public function info(string $s): void { $this->lines[] = 'info: ' . $s; }
            public function error(string $s): void { $this->lines[] = 'error: ' . $s; }
            public function warn(string $s): void { $this->lines[] = 'warn: ' . $s; }
        }
    }
    if (!class_exists(Output::class, false)) {
        class Output
        {
            public string $text = '';
            public function write(string $s): void { $this->text .= $s; }
        }
    }
    if (!class_exists(Command::class, false)) {
        abstract class Command
        {
            public const SUCCESS = 0;
            public const FAILURE = 1;
            public Components $components;
            public Output $output;
            public mixed $laravel;
            /** @var array<string, mixed> */
            public array $options = [];
            /** @var array<string, mixed> */
            public array $arguments = [];
            /** @var list<array{0: string, 1: array<string, mixed>}> */
            public array $calls = [];
            public function __construct()
            {
                $this->components = new Components();
                $this->output = new Output();
                $this->laravel = $GLOBALS['app'];
            }
            public function option(string $k): mixed { return $this->options[$k] ?? null; }
            public function argument(string $k): mixed { return $this->arguments[$k] ?? null; }
            public function line(string $s): void { $this->output->write($s . "\n"); }
            public function newLine(): void { $this->output->write("\n"); }
            /** @param array<string, mixed> $args */
            public function call(string $command, array $args = []): int { $this->calls[] = [$command, $args]; return 0; }
        }
    }
}

namespace {
    if (!isset($GLOBALS['__lyn_laravel_vite_autoloader'])) {
        $GLOBALS['__lyn_laravel_vite_autoloader'] = true;
        $GLOBALS['viteInstalled'] = false;
        $GLOBALS['viteNonce'] = 'n0nce';
        spl_autoload_register(static function (string $class): void {
            if ($class === 'Illuminate\Support\Facades\Vite' && !empty($GLOBALS['viteInstalled'])) {
                eval('namespace Illuminate\Support\Facades; class Vite { public static function cspNonce(): ?string { return $GLOBALS["viteNonce"] ?? null; } }');
            }
        });
    }
    if (!function_exists('app')) {
        function app(?string $id = null): mixed { return $id === null ? $GLOBALS['app'] : $GLOBALS['app']->make($id); }
    }
    if (!function_exists('report')) {
        function report(\Throwable $e): void { $GLOBALS['reported'][] = $e->getMessage(); }
    }
    if (!function_exists('base_path')) {
        function base_path(string $p = ''): string { return $GLOBALS['app']->basePath($p); }
    }
    if (!function_exists('public_path')) {
        function public_path(): string { return $GLOBALS['app']->publicPath(); }
    }
    if (!function_exists('resource_path')) {
        function resource_path(string $p = ''): string { return $GLOBALS['app']->resourcePath($p); }
    }
    if (!function_exists('storage_path')) {
        function storage_path(string $p = ''): string { return $GLOBALS['app']->basePath('storage/' . $p); }
    }
    if (!function_exists('e')) {
        function e(mixed $s): string { return htmlspecialchars((string) $s, ENT_QUOTES); }
    }
    if (!function_exists('csrf_token')) {
        function csrf_token(): string { return 'tok<en>'; }
    }
}
