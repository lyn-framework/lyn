<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Lyn;
use Lyn\Runtime\ComponentRegistry;

/**
 * End to end in the browser runtime: PHP renders a component, Node hydrates that HTML with the compiled
 * JavaScript, and each scenario clicks through it (tests/js/fake-dom.js stands in for the DOM).
 */
final class JsIslandTest
{
    private const SOURCE = <<<'PHP'
<?php
function islandGreet(string $name): string
{
    return "Hello {$name}";
}

function IslandNestedForm(): mixed
{
    $form = state(['user' => ['name' => 'Ann', 'tags' => []]]);
    return <div>
        <p class="name">{$form['user']['name']}</p>
        <p class="count">{count($form['user']['tags'])}</p>
        <button class="rename" onClick={() => $form['user']['name'] = 'Bob'}>rename</button>
        <button class="tag" onClick={() => $form['user']['tags'][] = 'x'}>tag</button>
    </div>;
}

function IslandListToMap(string $k = 'mug'): mixed
{
    $counts = state([]);
    $form = state(['tags' => []]);
    return <div>
        <button class="add" onClick={() => $counts[$k] = ($counts[$k] ?? 0) + 1}>add</button>
        <button class="tag" onClick={() => $form['tags']['red'] = true}>tag</button>
        <p class="counts">{json_encode($counts)}</p>
        <p class="tags">{json_encode($form)}</p>
        <p class="n">{count($counts)}</p>
    </div>;
}

function IslandFragile(): mixed
{
    $n = state(0);
    return <div>
        <button class="bad" onClick={() => { throw new \RuntimeException('bad click'); }}>bad</button>
        <button class="good" onClick={() => $n++}>good</button>
        <p class="n">{$n}</p>
    </div>;
}

function IslandGreeter(): mixed
{
    $name = state('Ann');
    $out = state('');
    $busy = state(false);
    return <div>
        <input value={$name} onInput={(e) => $name = e.target.value} />
        <button class="go" disabled={$busy} onClick={() => {
            $busy = true;
            try {
                $out = islandGreet($name);
            } catch (\Throwable $e) {
                $out = 'Error: ' . $e->getMessage();
            }
            $busy = false;
        }}>go</button>
        <p class="out">{$out}</p>
    </div>;
}

function IslandButton(string $label, ?\Lyn\Runtime\Handler $onClick = null, string $tone = 'plain'): mixed
{
    return <button class={"btn btn-{$tone}"} onClick={$onClick}>{$label}</button>;
}

function IslandToggle(string $label, ?\Lyn\Runtime\Handler $onChange = null): mixed
{
    $on = state(false);
    return <label class="toggle">
        <input type="checkbox" checked={$on} onChange={$onChange} onClick={() => $on = !$on} />
        <span>{$label}: {$on ? 'on' : 'off'}</span>
    </label>;
}

function IslandToolbar(int $step): mixed
{
    $count = state(0);
    $changes = state(0);
    return <div>
        <IslandButton label="Add" tone="primary" onClick={() => $count += $step} />
        <IslandButton label="Reset" onClick={() => $count = 0} />
        <IslandButton label="Static" />
        <IslandToggle label="Notify" onChange={() => $changes++} />
        <p class="count">{$count}</p>
        <p class="changes">{$changes}</p>
    </div>;
}

function IslandPicker(array $options, string $initial): mixed
{
    $picked = state($initial);
    return <div>
        <ul>{array_map(fn($o) => <li><button class={$o === $picked ? 'on' : 'off'} onClick={() => $picked = $o}>{$o}</button></li>, $options)}</ul>
        <p class="picked">{$picked}</p>
        <button class="reset" onClick={() => $picked = $initial}>reset</button>
    </div>;
}
PHP;

    /** component => [props, scenario JS (async body; has $, $$, errors, settle, assert, fetchCalls, nextFetch)] */
    private const SCENARIOS = [
        'IslandNestedForm' => [[], <<<'JS'
            assert.strictEqual($('p[class="name"]').textContent, 'Ann');
            $('button[class="rename"]').click();
            await settle();
            assert.strictEqual($('p[class="name"]').textContent, 'Bob', 'writes to nested state keys re-render');
            $('button[class="tag"]').click();
            $('button[class="tag"]').click();
            await settle();
            assert.strictEqual($('p[class="count"]').textContent, '2', 'appends to nested arrays re-render');
        JS],
        'IslandListToMap' => [[], <<<'JS'
            assert.strictEqual($('p[class="counts"]').textContent, '[]');
            $('button[class="add"]').click();
            $('button[class="add"]').click();
            await settle();
            assert.strictEqual($('p[class="counts"]').textContent, '{"mug":2}', 'a string key turns [] into a map, as in PHP');
            assert.strictEqual($('p[class="n"]').textContent, '1');
            $('button[class="tag"]').click();
            await settle();
            assert.strictEqual($('p[class="tags"]').textContent, '{"tags":{"red":true}}', 'nested lists too');
        JS],
        'IslandFragile' => [[], <<<'JS'
            $('button[class="bad"]').click();
            await settle();
            assert.strictEqual(errors.length, 1, 'a throwing handler is reported');
            assert.strictEqual(errors[0].component, 'IslandFragile');
            assert.strictEqual(errors[0].error.message, 'bad click');
            $('button[class="good"]').click();
            await settle();
            assert.strictEqual($('p[class="n"]').textContent, '1', 'the island keeps working after an error');
        JS],
        'IslandGreeter' => [[], <<<'JS'
            nextFetch = (body) => ({ ok: true, result: 'Hello ' + body.args[0] });
            const input = $('input');
            input.value = 'Zoe';
            input.dispatchEvent({ type: 'input', target: input });
            $('button[class="go"]').click();
            await settle();
            assert.strictEqual($('button[class="go"]').disabled, true, 'state set before the await renders while waiting');
            await wait(40);
            assert.deepStrictEqual(fetchCalls[0], { fn: 'islandGreet', args: ['Zoe'] });
            assert.strictEqual($('p[class="out"]').textContent, 'Hello Zoe');
            assert.strictEqual($('button[class="go"]').disabled, false);

            nextFetch = () => ({ status: 403, ok: false, error: 'Forbidden' });
            $('button[class="go"]').click();
            await wait(40);
            assert.strictEqual($('p[class="out"]').textContent, 'Error: Forbidden', 'server errors can be caught in handlers');
            assert.strictEqual(errors.length, 0);
        JS],
        'IslandToolbar' => [['step' => 5], <<<'JS'
            const [add, reset, plain] = $$('button');
            assert.ok(add.getAttribute('data-pe-h'), 'the child marks the element it attaches the handler to');
            assert.strictEqual(plain.getAttribute('data-pe-h'), null, 'no handler, no marker');
            add.click(); add.click();
            await settle();
            assert.strictEqual($('p[class="count"]').textContent, '10', 'a handler passed to a static child changes the parent state, with captured props');
            reset.click();
            await settle();
            assert.strictEqual($('p[class="count"]').textContent, '0');
            const box = $('input');
            box.dispatchEvent({ type: 'change', target: box });
            box.click();
            await settle();
            assert.strictEqual($('p[class="changes"]').textContent, '1', 'a handler passed to an interactive child');
            assert.ok($('label').textContent.includes('Notify: on'), 'the child keeps its own state and handlers');
            assert.strictEqual(errors.length, 0);
        JS],
        'IslandPicker' => [['options' => ['a', '<b>', 'c'], 'initial' => 'c'], <<<'JS'
            assert.strictEqual($('p[class="picked"]').textContent, 'c');
            assert.strictEqual($$('li').length, 3, 'the browser re-renders the server markup on mount');
            $('ul').querySelectorAll('button')[1].click();
            await settle();
            assert.strictEqual($('p[class="picked"]').textContent, '<b>', 'loop variables are captured per row');
            assert.strictEqual($('ul').querySelectorAll('button')[1].getAttribute('class'), 'on');
            assert.strictEqual($('ul').querySelectorAll('button')[0].getAttribute('class'), 'off');
            $('button[class="reset"]').click();
            await settle();
            assert.strictEqual($('p[class="picked"]').textContent, 'c', 'props captured for handlers');
        JS],
    ];

    public function run(): void
    {
        $nodeBin = trim((string) shell_exec('which node 2>/dev/null'));
        if ($nodeBin === '') {
            echo "  (JsIslandTest skipped: node not found)\n";
            return;
        }

        ComponentRegistry::reset();
        $compiled = Lyn::compileSource(self::SOURCE);
        $dir = sys_get_temp_dir() . '/lyn_islands_' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("{$dir}/components.php", $compiled->phpCode);
        // Minified, with what it uses from the runtime first (modules, PHP functions), as pages get it
        file_put_contents("{$dir}/components.js", \Lyn\Runtime\BrowserRuntime::withComponents(\Lyn\Compiler\JsMinifier::minify($compiled->jsCode)));
        require "{$dir}/components.php";

        try {
            foreach (self::SCENARIOS as $component => [$props, $scenario]) {
                $html = (string) ComponentRegistry::render($component, $props);
                $this->runScenario($nodeBin, $dir, $component, $html, $scenario);
            }
        } finally {
            array_map('unlink', glob("{$dir}/*") ?: []);
            @rmdir($dir);
        }
    }

    private function runScenario(string $nodeBin, string $dir, string $component, string $html, string $scenario): void
    {
        $fakeDom = json_encode(__DIR__ . '/js/fake-dom.js');
        $runtime = json_encode(\Lyn\Runtime\BrowserRuntime::path());
        $componentsJs = json_encode("{$dir}/components.js");
        $htmlJson = json_encode($html);
        $script = <<<JS
            const assert = require('assert');
            const { install, settle } = require({$fakeDom});
            const { \$, \$\$, errors } = install({$htmlJson});
            const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
            const fetchCalls = [];
            let nextFetch = () => { throw new Error('unexpected server call'); };
            global.fetch = async (url, opts) => {
              const body = JSON.parse(opts.body);
              fetchCalls.push(body);
              await new Promise((resolve) => setTimeout(resolve, 20));
              const r = nextFetch(body);
              const status = r.status || 200;
              delete r.status;
              return { ok: status < 300, status, text: async () => JSON.stringify(r) };
            };
            console.error = () => {};
            require({$runtime});
            require({$componentsJs});
            (async () => {
            {$scenario}
            })().then(() => console.log('ok'), (e) => { console.log(e && e.stack || String(e)); process.exit(1); });
            JS;
        $file = "{$dir}/scenario_{$component}.js";
        file_put_contents($file, $script);
        $out = [];
        exec(escapeshellarg($nodeBin) . ' ' . escapeshellarg($file) . ' 2>&1', $out, $rc);
        Assert::same(0, $rc, "<{$component}> browser scenario failed:\n" . implode("\n", $out) . "\n\nServer HTML:\n{$html}");
    }
}
