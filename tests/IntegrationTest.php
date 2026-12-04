<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Integration\Islands;
use Lyn\Project;
use Lyn\Runtime\Loader;

/**
 * Components inside pages rendered by another template engine (Blade, Twig, plain PHP), and the
 * Laravel adapter's pieces that don't need Laravel itself.
 */
final class IntegrationTest
{
    public function run(): void
    {
        $dir = sys_get_temp_dir() . '/lyn_integration_' . bin2hex(random_bytes(4));
        mkdir("{$dir}/ui/Shop", 0777, true);
        file_put_contents("{$dir}/ui/Shop/Stock.lyn", <<<'PHP'
            <?php
            namespace It\Ui\Shop;

            function Stock(int $count): mixed
            {
                $left = state($count);
                return <p>{$left} left <button onClick={() => $left--}>Buy</button></p>;
            }

            function Price(int $cents): mixed
            {
                return <span>{$cents / 100}</span>;
            }
            PHP);
        file_put_contents("{$dir}/ui/Shop/api.lyn", <<<'PHP'
            <?php
            namespace It\Ui\Shop;

            use Lyn\Route;

            #[Route('/api/stock/{id}', method: 'POST')]
            function restock(int $id, int $count): array
            {
                return ['id' => $id, 'count' => $count];
            }
            PHP);
        $dir = (string) realpath($dir);

        try {
            $project = new Project(["{$dir}/ui" => 'It\Ui'], "{$dir}/cache", $dir);
            $this->testRenderingInsideATemplate($project);
            $this->testScriptsAndNonce($project);
            $this->testLaravelAdapter($project, $dir);
        } finally {
            Loader::use(null);
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($dir);
        }
    }

    private function testRenderingInsideATemplate(Project $project): void
    {
        $islands = new Islands($project);
        $islands->reset();

        $static = "<html><body><main>" . $islands->render('Price', ['cents' => 250]) . "</main></body></html>";
        Assert::contains('<span>2.5</span>', $static, 'a short name works when only one component has it');
        Assert::true(!$islands->needsScripts(), 'static components need no JavaScript');
        Assert::same($static, $islands->inject($static), 'nothing is injected into a static page');

        $page = "<html><body><main>" . $islands->render('It\Ui\Shop\Stock', ['count' => 3]) . "</main></body></html>";
        Assert::true($islands->needsScripts());
        $injected = $islands->inject($page);
        Assert::contains('</main><script data-lyn-runtime src="/_lyn/lyn.js?v=' . Islands::runtimeVersion() . '"></script>', $injected, 'scripts go before </body>');
        Assert::contains('register("It\\\\Ui\\\\Shop\\\\Stock"', $injected);
        Assert::true(str_ends_with($injected, "</body></html>"));
        Assert::true(!$islands->needsScripts(), 'scripts are added once');
        Assert::same($page, $islands->inject($page));

        $islands->reset();
        Assert::true(!$islands->needsScripts(), 'reset() starts a new request');
    }

    private function testScriptsAndNonce(Project $project): void
    {
        $islands = new Islands($project, '/api/rpc', null, static fn (): string => 'abc123');
        $islands->reset();
        Assert::same('', $islands->scripts(), 'no scripts without interactive components');
        $islands->render('Stock', ['count' => 1]);
        $scripts = $islands->scripts();
        Assert::contains('<script data-lyn-runtime nonce="abc123">', $scripts, 'CSP nonce on every script tag');
        Assert::contains('<script data-lyn-components nonce="abc123">', $scripts);
        Assert::notContains('<script>', $scripts);
        Assert::contains('window.__lyn.rpcUrl = "/api/rpc"', $scripts);
        Assert::contains('/*! Lyn runtime |', $scripts, 'runtime inlined when no URL is given');
        Assert::notContains('</script' . "\n" . 'window', $scripts);

        $islands->reset();
        $islands->render('Stock', ['count' => 1]);
        Assert::contains('<script data-lyn-components nonce="override">', $islands->scripts('override'), 'a nonce passed to scripts() wins');
    }

    /**
     * Runs the Laravel adapter's controllers and exception mapping in a separate PHP process, against
     * stand-ins for the few Laravel/Symfony classes they use (Laravel itself is not a dependency).
     */
    private function testLaravelAdapter(Project $project, string $dir): void
    {
        $project->check();
        $root = dirname(__DIR__);
        $script = <<<'PHP'
            <?php
            namespace Symfony\Component\HttpFoundation {
                class HeaderBag { public function __construct(public array $h = []) {} public function all(): array { return $this->h; } public function get($k, $d = null) { return $this->h[strtolower($k)][0] ?? $d; } }
                class Response {
                    public static array $statusTexts = [404 => 'Not Found', 429 => 'Too Many Requests'];
                    public HeaderBag $headers;
                    public function __construct(public string $content = '', public int $status = 200, array $headers = []) {
                        $this->headers = new HeaderBag(array_change_key_case(array_map(fn ($v) => [$v], $headers)));
                    }
                    public function getContent() { return $this->content; }
                    public function setContent($c) { $this->content = $c; return $this; }
                }
                class StreamedResponse extends Response {}
                class BinaryFileResponse extends Response {}
            }
            namespace Symfony\Component\HttpKernel\Exception {
                interface HttpExceptionInterface { public function getStatusCode(): int; }
                class HttpException extends \RuntimeException implements HttpExceptionInterface {
                    public function __construct(private int $s, string $m = '') { parent::__construct($m); }
                    public function getStatusCode(): int { return $this->s; }
                }
            }
            namespace Illuminate\Http {
                class Response extends \Symfony\Component\HttpFoundation\Response {}
                class Request {
                    public \Symfony\Component\HttpFoundation\HeaderBag $headers;
                    public \Symfony\Component\HttpFoundation\HeaderBag $query;
                    public function __construct(private string $method, array $headers, private string $body, private string $host, private array $q = [], private string $path = '/') {
                        $this->headers = new \Symfony\Component\HttpFoundation\HeaderBag(array_map(fn ($v) => [$v], $headers));
                        $this->query = new \Symfony\Component\HttpFoundation\HeaderBag($q);
                    }
                    public function path(): string { return $this->path; }
                    public function getMethod(): string { return $this->method; }
                    public function getContent(): string { return $this->body; }
                    public function getHttpHost(): string { return $this->host; }
                    public function query($k) { return $this->q[$k] ?? null; }
                }
            }
            namespace Illuminate\Support { abstract class ServiceProvider {} }
            namespace Illuminate\Support\Facades {
                class Route {
                    public static array $added = [];
                    public static function __callStatic($verb, $args) { self::$added[] = [$verb, ...array_map(fn ($a) => is_array($a) ? implode(',', $a) : $a, $args)]; return new static(); }
                    public function middleware($m) { self::$added[count(self::$added) - 1][] = implode(',', (array) $m); return $this; }
                    public function name($n) { return $this; }
                }
            }
            namespace Illuminate\Validation { class ValidationException extends \Exception { public $status = 422; public function errors() { return ['email' => ['The email has already been taken.']]; } } }
            namespace Illuminate\Auth { class AuthenticationException extends \Exception {} }
            namespace Illuminate\Auth\Access { class AuthorizationException extends \Exception { public function status() { return null; } } }
            namespace Illuminate\Database\Eloquent { class ModelNotFoundException extends \RuntimeException {} }
            namespace {
                $config = ['lyn.assets.inject' => true];
                function config($k, $d = null) { global $config; return $config[$k] ?? $d; }
                require __ROOT__ . '/src/Autoloader.php';
                \Lyn\Autoloader::register();
                use Lyn\Laravel\ExceptionMapper as M;

                $out = [];
                foreach ([
                    'validation' => new Illuminate\Validation\ValidationException('The email has already been taken.'),
                    'auth' => new Illuminate\Auth\AuthenticationException('x'),
                    'authz' => new Illuminate\Auth\Access\AuthorizationException(''),
                    'model' => new Illuminate\Database\Eloquent\ModelNotFoundException('No query results for model [App\Models\Post] 7'),
                    'abort404' => new Symfony\Component\HttpKernel\Exception\HttpException(404),
                    'abort500' => new Symfony\Component\HttpKernel\Exception\HttpException(500, 'db down'),
                    'other' => new RuntimeException('secret'),
                ] as $k => $e) {
                    $r = M::toRpcError($e);
                    $out['map'][$k] = $r === null ? null : [$r->status, $r->getMessage(), $r->data];
                }

                $project = new \Lyn\Project([__DIR__ . '/ui' => 'It\Ui'], __DIR__ . '/cache', __DIR__);
                \Lyn\Runtime\ServerRegistry::configure(exceptionMapper: M::toRpcError(...), logger: function () {});
                $controller = new \Lyn\Laravel\Http\RpcController();
                $headers = ['content-type' => 'application/json', 'x-lyn-rpc' => '1', 'origin' => 'https://shop.test', 'x-forwarded-host' => 'shop.test', 'host' => 'internal:8000'];
                $res = $controller(new Illuminate\Http\Request('POST', $headers, '{"fn":"It\\\\Ui\\\\Shop\\\\nope","args":[]}', 'shop.test'), $project);
                $out['rpc404'] = [$res->status, $res->content, $res->headers->get('cache-control')];
                $res = $controller(new Illuminate\Http\Request('POST', ['origin' => 'https://evil.test'] + $headers, '{}', 'shop.test'), $project);
                $out['rpcCrossOrigin'] = $res->status;

                $runtime = (new \Lyn\Laravel\Http\RuntimeController())(new Illuminate\Http\Request('GET', [], '', 'shop.test', ['v' => \Lyn\Integration\Islands::runtimeVersion()]));
                $out['runtime'] = [$runtime->status, $runtime->headers->get('cache-control'), str_starts_with($runtime->content, '/*! Lyn runtime |')];

                $islands = new \Lyn\Integration\Islands($project);
                $middleware = new \Lyn\Laravel\Http\InjectAssets($islands);
                $res = $middleware->handle(new Illuminate\Http\Request('GET', [], '', 'shop.test'), function () use ($islands) {
                    return new Illuminate\Http\Response('<html><body>' . $islands->render('Stock', ['count' => 2]) . '</body></html>', 200, ['Content-Type' => 'text/html; charset=UTF-8']);
                });
                $out['inject'] = str_contains($res->content, '<script data-lyn-runtime src="/_lyn/lyn.js?v=') && str_ends_with($res->content, '</script>' . "\n" . '</body></html>');
                $res = $middleware->handle(new Illuminate\Http\Request('GET', [], '', 'shop.test'), function () use ($islands) {
                    $islands->render('Stock', ['count' => 2]);
                    return new Illuminate\Http\Response('{"json":true}', 200, ['Content-Type' => 'application/json']);
                });
                $out['jsonUntouched'] = $res->content === '{"json":true}';

                $config['lyn.hmr'] = false;
                function app($id = null) { global $project; return $id === null ? new class { public function runningInConsole() { return false; } } : ($id === \Lyn\Project::class ? $project : null); }
                require __ROOT__ . '/src/Laravel/routes.php';
                $out['routes'] = array_values(array_filter(Illuminate\Support\Facades\Route::$added, fn ($r) => $r[0] === 'match'));
                $endpoint = new \Lyn\Laravel\Http\EndpointController();
                $res = $endpoint(new Illuminate\Http\Request('POST', ['content-type' => 'application/json'], '{"count": 4}', 'shop.test', [], 'api/stock/7'), $islands);
                $out['endpoint'] = [$res->status, $res->content, $res->headers->get('content-type')];
                $res = $endpoint(new Illuminate\Http\Request('POST', ['content-type' => 'text/plain'], 'count=4', 'shop.test', [], 'api/stock/7'), $islands);
                $out['endpoint415'] = $res->status;
                echo json_encode($out);
            }
            PHP;
        $script = str_replace('__ROOT__', var_export($root, true), $script);
        file_put_contents("{$dir}/adapter.php", $script);
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("{$dir}/adapter.php") . ' 2>&1', $lines, $rc);
        $output = implode("\n", $lines);
        Assert::same(0, $rc, "Laravel adapter script failed:\n{$output}");
        $r = json_decode($output, true);
        Assert::true(is_array($r), "Laravel adapter output is not JSON:\n{$output}");

        Assert::same([422, 'The email has already been taken.', ['errors' => ['email' => ['The email has already been taken.']]]], $r['map']['validation']);
        Assert::same([401, 'Unauthenticated.', null], $r['map']['auth']);
        Assert::same([403, 'This action is unauthorized.', null], $r['map']['authz']);
        Assert::same([404, 'Not found.', null], $r['map']['model'], 'model names and ids are not revealed');
        Assert::same([404, 'Not Found', null], $r['map']['abort404']);
        Assert::same(null, $r['map']['abort500'], 'server errors stay hidden');
        Assert::same(null, $r['map']['other']);

        Assert::same(404, $r['rpc404'][0]);
        Assert::contains('Unknown server function', $r['rpc404'][1]);
        Assert::same('no-store', $r['rpc404'][2]);
        Assert::same(403, $r['rpcCrossOrigin'], 'origin is checked against the host Laravel sees (trusted proxies)');
        Assert::same([200, 'public, max-age=31536000, immutable', true], $r['runtime']);
        Assert::true($r['inject'], 'the middleware injects scripts into HTML pages that rendered islands');
        Assert::true($r['jsonUntouched'], 'non-HTML responses are left alone');
        Assert::same([['match', 'POST', '/api/stock/{id}', 'Lyn\Laravel\Http\EndpointController', 'api']], $r['routes'], 'a Laravel route per endpoint, behind the api middleware');
        Assert::same([200, '{"id":7,"count":4}', 'application/json; charset=utf-8'], $r['endpoint']);
        Assert::same(415, $r['endpoint415']);
    }
}
