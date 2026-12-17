<?php

declare(strict_types=1);

namespace Lyn\Tests;

use JsonSerializable;
use LogicException;
use Lyn\Lyn;
use Lyn\Runtime\ComponentRegistry;
use Lyn\Runtime\Handler;
use Lyn\Runtime\Html;
use Lyn\Runtime\Loader;
use Lyn\Runtime\RawHtml;
use Lyn\Runtime\RpcError;
use Lyn\Runtime\RpcRequest;
use Lyn\Runtime\ServerRegistry;
use Lyn\Runtime\SymbolSource;
use RuntimeException;

/** A component that isn't compiled from a .lyn file: a plain PHP function used as one. */
function SrtPlain(string $who, ?string $title, array $children = []): string
{
    return ($title ?? 'Hi') . ' <' . $who . '>' . count($children);
}

function SrtPlainList(): array
{
    return [new RawHtml('<b>1</b>'), [2, null], '<3>'];
}

function SrtCard(array $props): RawHtml
{
    return new RawHtml('<div>' . Html::escape(json_encode($props)) . '</div>');
}

enum SrtSuit: string
{
    case Hearts = 'h';
}

/**
 * The PHP side of the runtime (src/Runtime): components as the server renders them, server function calls as
 * the RPC endpoint serves them, and the HTML helpers both use.
 */
final class ServerRuntimeTest
{
    private const SOURCE = <<<'PHP'
<?php
function srtUseCounter(int $start): int
{
    return state($start, 'count') + useState(1, 'step');
}

function SrtHook(): mixed
{
    $total = srtUseCounter(5);
    $n = state(0);
    return <p>{$total} {$n}</p>;
}

function SrtText(): mixed
{
    $n = state(1.5);
    return "count {$n}";
}

function SrtBlockRoot(): mixed
{
    $on = state(true);
    return <>{$on ? <b>on</b> : null}</>;
}

function SrtVoid(): mixed
{
    $v = state('x');
    return <input value={$v} />;
}

function SrtVoidPlus(): mixed
{
    $v = state('x');
    return <><input value={$v} /><b>more</b></>;
}

function SrtTwoRoots(): mixed
{
    $n = state(0);
    return <><p>{$n}</p><p>second</p></>;
}

function SrtUnclosed(): mixed
{
    $h = state('<div><div/>');
    return <div html={$h}></div>;
}

function SrtNested(): mixed
{
    $n = state(0);
    return <div><div>{$n}</div><div>b</div></div>;
}

function SrtBadUtf8(): mixed
{
    $s = state("\xB1");
    return <p>{$s}</p>;
}

function SrtShow(mixed $content): mixed
{
    $out = state('');
    return <button onClick={() => $out = $content}>{$out}</button>;
}

function SrtBtn(mixed $onClick = null): mixed
{
    return <button onClick={$onClick}>b</button>;
}

function SrtAttrs(): mixed
{
    return <label htmlFor="name" className="lbl" style={['color' => 'red', 'margin' => null, 'top' => false, 'left' => 0]}
        class={['a', '', 0, 'b' => true, 'c' => false]} data-on={true} hidden={1}>x</label>;
}

PHP;

    public function run(): void
    {
        $previous = Loader::source();
        Loader::use(null);
        ComponentRegistry::reset();
        try {
            $this->testServerFunctionCalls();
            $this->testRequestFromGlobals();
            $this->testComponents();
            $this->testHtml();
            $this->testLoader();
        } finally {
            ServerRegistry::reset();
            ComponentRegistry::reset();
            Loader::use($previous);
        }
    }

    private function testServerFunctionCalls(): void
    {
        ServerRegistry::reset();
        Assert::throws(fn () => ServerRegistry::configure(maxBodyBytes: 0), 'maxBodyBytes must be positive');
        Assert::throws(fn () => new RpcError('ok?', 200), 'HTTP error code');

        // Parameters the browser can't send are refused when the function is registered
        Assert::throws(fn () => ServerRegistry::register('srt_bad', static fn (\Countable&\Traversable $x): int => 1), "has type Countable&Traversable, which the browser can't send");
        Assert::throws(fn () => ServerRegistry::register('srt_obj', static fn (int|\DateTime $x): int => 1), 'has type DateTime');

        ServerRegistry::register('\srt_types', static fn (
            int $i, float $f, string $s, bool $b, array $a, ?int $n, mixed $m, $untyped, int|string $u, true $t, false $fa
        ): array => [$i, $f, $s, $b, $a, $n, $m, $untyped, $u, $t, $fa]);
        $call = static fn (array $args): array => ServerRegistry::dispatch(json_encode(['fn' => 'srt_types', 'args' => $args], JSON_PRESERVE_ZERO_FRACTION));
        $good = [2.0, 3, 's', true, [1], null, ['any'], 'whatever', 'u', true, false];
        $res = $call($good);
        Assert::same(200, $res['status'], json_encode($res));
        Assert::same([2, 3.0, 's', true, [1], null, ['any'], 'whatever', 'u', true, false], $res['body']['result'], 'arguments arrive as the declared types');
        $named = $call(['i' => 1, 'f' => 1.5, 's' => '', 'b' => false, 'a' => [], 'n' => 7, 'm' => null, 'untyped' => 1, 'u' => 3, 't' => true, 'fa' => false]);
        Assert::same([1, 1.5, '', false, [], 7, null, 1, 3, true, false], $named['body']['result'], 'by name');

        // Each parameter refuses a value of another type, naming the types it takes
        $bad = [
            0 => [1.5, 'argument #1 ($i) must be of type int, float given'],
            1 => ['1', 'argument #2 ($f) must be of type float, string given'],
            2 => [1, 'must be of type string, int given'],
            3 => [1, 'must be of type bool, int given'],
            4 => ['x', 'must be of type array, string given'],
            5 => ['x', 'argument #6 ($n) must be of type int|null, string given'],
            8 => [true, 'must be of type string|int, bool given'],
            9 => [false, 'must be of type true, bool given'],
            10 => [true, 'must be of type false, bool given'],
        ];
        foreach ($bad as $index => [$value, $message]) {
            $args = $good;
            $args[$index] = $value;
            $res = $call($args);
            Assert::same(400, $res['status']);
            Assert::contains($message, $res['body']['error']);
        }

        // Lyn's JSON endpoints bind request values by name the same way; a class type takes no JSON value
        $endpoint = new \ReflectionFunction(static fn (int $id, ?\DateTimeImmutable $at): int => $id);
        Assert::same([7, null], ServerRegistry::bindNamed('GET /api/item', $endpoint, ['id' => 7, 'at' => null]));
        Assert::throws(fn () => ServerRegistry::bindNamed('GET /api/item', $endpoint, ['id' => 7, 'at' => '2026-01-01']), 'GET /api/item: argument #2 ($at) must be of type DateTimeImmutable|null, string given');

        // Variadic parameters, by position and by name
        ServerRegistry::register('srt_join', static fn (string $sep, string ...$parts): string => implode($sep, $parts));
        Assert::same('a-b-c', ServerRegistry::dispatch('{"fn":"srt_join","args":["-","a","b","c"]}')['body']['result']);
        Assert::same('', ServerRegistry::dispatch('{"fn":"srt_join","args":{"sep":"-"}}')['body']['result'], 'named arguments stop at a variadic parameter');
        Assert::contains('argument #2 ($parts) must be of type string', ServerRegistry::dispatch('{"fn":"srt_join","args":["-",1]}')['body']['error']);
        Assert::throws(fn () => ServerRegistry::invoke('srt_nothing'), "Unknown server function 'srt_nothing'");

        // What markup gets from the server is recorded for the page, unless the browser can't take it
        $context = new \Lyn\Runtime\ComponentContext('C', 'c-1', true);
        $context->recordCall('f', [1], new \DateTimeImmutable());
        $context->recordCall('f', ['x' => 'é/'], 2);
        $page = (string) $context->wrapOutput(new \Lyn\Runtime\RawHtml('<p></p>'));
        Assert::same(['f:{"x":"é/"}' => 2], json_decode((string) preg_replace('/^.*?<script[^>]*>(.*)<\/script>$/s', '$1', $page), true)['calls']);

        // Batches: the calls markup that updates in the browser makes together, each answered on its own
        $batch = ServerRegistry::dispatch('{"batch":[{"fn":"srt_join","args":["-","a","b"]},{"fn":"srt_nothing"},{"fn":"srt_join","args":["-",1]},"x"]}');
        Assert::same(200, $batch['status']);
        Assert::same(['ok' => true, 'result' => 'a-b'], $batch['body']['results'][0]);
        Assert::same(['ok' => false, 'error' => "Unknown server function 'srt_nothing'", 'status' => 404], $batch['body']['results'][1]);
        Assert::same(400, $batch['body']['results'][2]['status']);
        Assert::same(400, $batch['body']['results'][3]['status'], 'a call that is not an object');
        foreach (['{"batch":[]}', '{"batch":{"a":1}}', '{"batch":"x"}', '{"batch":[' . implode(',', array_fill(0, 101, '{"fn":"srt_join"}')) . ']}'] as $body) {
            Assert::same(['status' => 400, 'body' => ['ok' => false, 'error' => 'Invalid request: "batch" must be a list of 1 to 100 calls']], ServerRegistry::dispatch($body), $body);
        }

        // RpcError data reaches the browser; the exception mapper turns framework exceptions into RpcErrors
        ServerRegistry::register('srt_invalid', static function (): never {
            throw new RpcError('Check the form', 422, data: ['email' => 'taken']);
        });
        Assert::same(['ok' => false, 'error' => 'Check the form', 'data' => ['email' => 'taken']], ServerRegistry::dispatch('{"fn":"srt_invalid"}')['body']);
        ServerRegistry::register('srt_denied', static function (): never {
            throw new \DomainException('not yours');
        });
        ServerRegistry::configure(exceptionMapper: static fn (\Throwable $e): ?RpcError => $e instanceof \DomainException ? new RpcError('Not allowed', 403) : null);
        Assert::same(['status' => 403, 'body' => ['ok' => false, 'error' => 'Not allowed']], ServerRegistry::dispatch('{"fn":"srt_denied"}'));

        // A return value JSON can't encode is an error, logged; its reason shows in debug mode
        $log = tempnam(sys_get_temp_dir(), 'lyn_srt_log_');
        $oldLog = ini_set('error_log', $log);
        try {
            // (NAN and INF are null, as JSON.stringify writes them)
            ServerRegistry::register('srt_nan', static fn (): array => [NAN, 1.5, ['x' => -INF]]);
            Assert::same(['status' => 200, 'body' => ['ok' => true, 'result' => [null, 1.5, ['x' => null]]]], ServerRegistry::dispatch('{"fn":"srt_nan"}'));
            ServerRegistry::register('srt_res', static fn (): mixed => fopen('php://memory', 'r'));
            $res = ServerRegistry::dispatch('{"fn":"srt_res"}');
            Assert::same(['status' => 500, 'body' => ['ok' => false, 'error' => 'Server function srt_res() failed']], $res);
            Assert::contains('[lyn] Server function srt_res() threw JsonException', (string) file_get_contents($log), 'errors go to the error log without a logger');
            ServerRegistry::configure(debug: true);
            Assert::contains("The return value of srt_res() can't be encoded as JSON", ServerRegistry::dispatch('{"fn":"srt_res"}')['body']['error']);

            // A project that fails to load the function's file
            Loader::use(new class () implements SymbolSource {
                public function requireSymbol(string $fqn): void
                {
                }

                public function loadComponent(string $fqn): bool
                {
                    return false;
                }

                public function loadServerFunction(string $fqn): bool
                {
                    throw new RuntimeException("syntax error in {$fqn}'s file");
                }
            });
            Assert::same('RuntimeException: syntax error in srt_unloaded\'s file', ServerRegistry::dispatch('{"fn":"srt_unloaded"}')['body']['error']);
            ServerRegistry::configure(debug: false);
            Assert::same(['ok' => false, 'error' => 'Server function srt_unloaded() failed'], ServerRegistry::dispatch('{"fn":"srt_unloaded"}')['body']);
            Loader::use(null);

            // Lyn's JSON endpoints report through the same logger
            ServerRegistry::report(new RuntimeException('endpoint broke'), 'srt_endpoint');
            Assert::contains('[lyn] srt_endpoint() threw RuntimeException: endpoint broke', (string) file_get_contents($log));
            $seen = [];
            ServerRegistry::configure(logger: static function (\Throwable $e, string $fn) use (&$seen): void {
                $seen[] = $fn;
            });
            ServerRegistry::report(new RuntimeException('x'), 'srt_endpoint');
            Assert::same(['srt_endpoint'], $seen);
        } finally {
            ini_set('error_log', (string) $oldLog);
            @unlink($log);
        }

        // Origins: a URL without a host, and IPv6 hosts with and without a port
        ServerRegistry::register('srt_ping', static fn (): string => 'pong');
        $request = static fn (array $headers): int => ServerRegistry::handle(new RpcRequest('POST', $headers + [
            'content-type' => 'application/json',
            'x-lyn-rpc' => '1',
        ], '{"fn":"srt_ping"}'))['status'];
        Assert::same(403, $request(['origin' => 'file:///etc/passwd', 'host' => 'app.test']), 'an origin without a host');
        Assert::same(200, $request(['origin' => 'http://[::1]:8080', 'host' => '[::1]:8080']), 'an IPv6 host with a port');
        Assert::same(200, $request(['origin' => 'https://[::1]', 'host' => '[::1]']), 'an IPv6 host on the default port');
        Assert::same(403, $request(['origin' => 'http://[::1]:8080', 'host' => '[::1]:9090']));
    }

    /** The RPC endpoints (Lyn::serveRpc(), the HTTP app) build the request from PHP's globals. */
    private function testRequestFromGlobals(): void
    {
        $server = $_SERVER;
        try {
            $_SERVER['REQUEST_METHOD'] = 'post';
            $_SERVER['CONTENT_TYPE'] = 'application/json; charset=utf-8';
            $_SERVER['CONTENT_LENGTH'] = '0';
            $_SERVER['HTTP_X_LYN_RPC'] = '1';
            $_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin';
            $request = RpcRequest::fromGlobals(100);
            Assert::same('POST', $request->method);
            Assert::same('application/json; charset=utf-8', $request->header('Content-Type'));
            Assert::same('1', $request->header('X-Lyn-Rpc'));
            Assert::same('0', $request->header('content-length'));
            Assert::same(null, $request->header('argv'), 'only headers');
            Assert::same('', $request->body, 'no body on the command line');
            Assert::same(['ok' => false, 'error' => 'Invalid JSON in request body'], ServerRegistry::handle($request)['body'], 'the checks pass');

            unset($_SERVER['REQUEST_METHOD']);
            Assert::same('GET', RpcRequest::fromGlobals(100)->method);
        } finally {
            $_SERVER = $server;
        }
    }

    private function testComponents(): void
    {
        $compiled = Lyn::compileSource(self::SOURCE);
        $tmp = tempnam(sys_get_temp_dir(), 'lyn_srt_');
        file_put_contents($tmp, $compiled->phpCode);
        try {
            require $tmp;
        } finally {
            @unlink($tmp);
        }
        $render = static fn (string $name, array $props = []): string => (string) ComponentRegistry::render($name, $props);
        $state = static fn (string $html): array => json_decode(
            html_entity_decode((string) preg_replace('/^.*<script type="application\/json"[^>]*>(.*)<\/script>$/s', '$1', $html)),
            true,
        );

        // state() and useState() called by a function the component calls belong to the component
        $hook = $render('SrtHook');
        Assert::contains('<p data-pe-id="pe-0" data-pe-comp="SrtHook">6 <!--pe:t:0-->0<!--/pe:t:0--></p>', $hook);
        Assert::same(['count' => 5, 'step' => 1, 'n' => 0], $state($hook)['state']);
        Assert::same(5, srtUseCounter(5) - 1, 'outside a component they are plain values');

        // Where the island's attributes go: the root element, or a wrapper when there isn't exactly one
        $wrapped = '<div data-pe-id="%s" data-pe-comp="%s" style="display:contents">';
        Assert::contains(sprintf($wrapped, 'pe-1', 'SrtText') . '<!--pe:b:0-->count 1.5<!--/pe:b:0--></div>', $render('SrtText'), 'text that depends on state');
        Assert::contains(sprintf($wrapped, 'pe-2', 'SrtBlockRoot') . '<!--pe:b:0--><b>on</b><!--/pe:b:0--></div>', $render('SrtBlockRoot'), 'a block');
        Assert::contains('<input data-pe-id="pe-3" data-pe-comp="SrtVoid" value="x" data-pe-e="0">', $render('SrtVoid'), 'one void element');
        Assert::contains(sprintf($wrapped, 'pe-4', 'SrtVoidPlus') . '<input', $render('SrtVoidPlus'), 'a void element and more');
        Assert::contains(sprintf($wrapped, 'pe-5', 'SrtTwoRoots') . '<p>', $render('SrtTwoRoots'), 'two elements');
        Assert::contains(sprintf($wrapped, 'pe-6', 'SrtUnclosed') . '<div data-pe-html data-pe-e="0"><div><div/></div>', $render('SrtUnclosed'), 'trusted HTML that leaves an element open');
        Assert::contains('<div data-pe-id="pe-7" data-pe-comp="SrtNested"><div>', $render('SrtNested'), 'nested elements of the same name');

        // Values the browser can't get
        // Bad UTF-8 isn't an error (#24): it reaches the browser as U+FFFD, as the HTML shows it
        $bad = $render('SrtBadUtf8');
        Assert::same("\u{FFFD}", $state($bad)['state']['s'] ?? null, 'bad UTF-8 in state becomes U+FFFD');
        Assert::contains("<!--pe:t:0-->\u{FFFD}<!--/pe:t:0-->", $bad, 'as the HTML shows it');
        Assert::throws(fn () => $render('SrtShow', ['content' => new RawHtml('<b>')]), '$content contains rendered markup');
        Assert::throws(fn () => $render('SrtShow', ['content' => new Handler('pe-1', 0)]), '$content is an event handler passed in as a prop');
        Assert::throws(fn () => $render('SrtShow', ['content' => static fn () => 1]), '$content is a function');
        Assert::contains('[1.5,null,null]', $render('SrtShow', ['content' => [1.5, INF, NAN]]), 'INF and NAN reach the browser as null, as JSON.stringify writes them');
        $deep = 'bottom';
        for ($i = 0; $i < 70; $i++) {
            $deep = [$deep];
        }
        Assert::throws(fn () => $render('SrtShow', ['content' => $deep]), 'is nested too deeply');
        Assert::throws(fn () => $render('SrtShow', ['content' => new \DateTimeImmutable()]), 'is a DateTimeImmutable object');
        $json = new class () implements JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return ['j' => 1];
            }
        };
        $ok = $render('SrtShow', ['content' => (object) ['a' => [$json, SrtSuit::Hearts, 0.5]]]);
        Assert::same(['content' => ['a' => [['j' => 1], 'h', 0.5]]], $state($ok)['props'], 'stdClass, JsonSerializable, enums and floats are sent');
        Assert::throws(fn () => $render('SrtBtn', ['onClick' => 'save']), 'onClick must be an event handler, such as onClick={() => ...}, but it is string');
        Assert::same('<button>b</button>', $render('SrtBtn'), 'no handler, nothing to attach');

        // Static attributes from arrays
        Assert::same('<label for="name" class="lbl" style="color:red;left:0" class="a b" data-on hidden>x</label>', $render('SrtAttrs'));

        // Plain PHP functions as components
        Assert::throws(fn () => $render('srtLower'), "Component 'srtLower' must start with an uppercase letter");
        Assert::throws(fn () => $render('SrtMissing'), "Component 'SrtMissing' is not defined");
        Assert::same('Hi &lt;Ann&gt;0', $render(__NAMESPACE__ . '\SrtPlain', ['who' => 'Ann']), 'a nullable prop without a default is null; the result is text');
        Assert::throws(fn () => $render(__NAMESPACE__ . '\SrtPlain', []), "Missing required prop 'who' for <Lyn\\Tests\\SrtPlain>");
        Assert::same('<b>1</b>2&lt;3&gt;', $render(__NAMESPACE__ . '\SrtPlainList'), 'a list of children');
        Assert::same('<div>{&quot;a&quot;:1,&quot;b&quot;:2}</div>', $render(__NAMESPACE__ . '\SrtCard', ['a' => 1, 'b' => 2]), 'a lone $props parameter gets them all');

        $this->testPageRenderer();
    }

    private function testPageRenderer(): void
    {
        $file = sys_get_temp_dir() . '/lyn_srt_page_' . bin2hex(random_bytes(4)) . '.lyn';
        file_put_contents($file, "<?php\nfunction SrtInlinePage(): mixed\n{\n    \$s = state('');\n    return <button onClick={() => \$s = 'hi'}>{\$s}</button>;\n}\n");
        try {
            $html = Lyn::renderPage($file, 'SrtInlinePage', title: 'A & B', inlineRuntime: true, runtimeParts: ['nav']);
            Assert::contains('<title>A &amp; B</title>', $html);
            Assert::contains("<script data-lyn-runtime>\n" . \Lyn\Runtime\BrowserRuntime::source() . "\n" . \Lyn\Runtime\BrowserRuntime::source('nav'), $html, 'the core and its parts, inline');
            Assert::contains("<script data-lyn-components>\nwindow.__lyn&&window.__lyn.guard(\"SrtInlinePage\",()=>{window.__lyn.register(\"SrtInlinePage\"", $html, 'the components that rendered, inline, each in lyn.guard()');

            $html = Lyn::renderPage($file, 'SrtInlinePage', runtimePath: '/lyn.js?v=1', runtimeParts: ['nav']);
            Assert::contains('<script data-lyn-runtime src="/lyn.js?v=1&amp;part=nav"></script>', $html);
        } finally {
            @unlink($file);
        }
    }

    private function testHtml(): void
    {
        Assert::same('', Html::escape(null));
        Assert::same('', Html::escape(true));
        Assert::same('<b>', Html::escape(new RawHtml('<b>')), 'markup is already HTML');
        Assert::same('&lt;b&gt; &amp; &#039;', Html::escape("<b> & '"));
        Assert::same('', Html::text(false));
        Assert::same('<i>', Html::text(new RawHtml('<i>')));
        Assert::same('a&lt;1', Html::text(['a', ['&lt;' => '<'], 1, null]));
        Assert::same('', Html::text(new \stdClass()), 'objects that are not strings show nothing');
        Assert::same('&lt;x&gt;', Html::text(new class () implements \Stringable {
            public function __toString(): string
            {
                return '<x>';
            }
        }));
        Assert::same(' for="a" class="b"', Html::renderAttributes(['htmlFor' => 'a', 'className' => 'b']));
    }

    private function testLoader(): void
    {
        Loader::requireSymbols(['strlen']); // already declared: nothing to load
        Assert::throws(fn () => Loader::requireSymbols(['Srt\nowhere']), 'Srt\nowhere() is declared in another .lyn file, but no Lyn project is loaded');
    }
}
