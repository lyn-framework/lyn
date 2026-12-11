<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Compiler\FileCompiler;
use Lyn\Lyn;

final class LocalHandlersTest
{
    public function run(): void
    {
        $fc = new FileCompiler();

        // 1. JS arrow expression & block with event parameter, reused on multiple elements
        $src1 = <<<'PHP'
<?php
namespace LocalH;

function Counter(): mixed
{
    $count = state(0);
    $label = state('');

    $inc = () => $count++;
    $reset = () => {
        $count = 0;
        $label = '';
    };
    $onType = ($e) => {
        $label = $e->target->value;
    };

    return (
        <div>
            <input value={$label} onInput={$onType} />
            <button onClick={$inc}>+1</button>
            <button onClick={$inc}>Also +1</button>
            <button onClick={$reset}>Reset</button>
            {$count > 0 ? <button onClick={$reset}>Clear {$count}</button> : null}
        </div>
    );
}
PHP;
        $out1 = $fc->compile($src1, 'counter.lyn');
        Assert::contains('s.count++', $out1->jsCode, 'JS arrow handler compiled');
        Assert::contains('s.label = $e.target.value', $out1->jsCode, 'event arg handler compiled');
        Assert::contains('s.count = 0', $out1->jsCode, 'block handler compiled');
        Assert::notContains('$inc =', $out1->phpCode, 'handler declaration stripped from PHP body');
        Assert::notContains('$reset =', $out1->phpCode, 'block handler declaration stripped from PHP body');
        Assert::notContains('$onType =', $out1->phpCode, 'event handler declaration stripped from PHP body');

        // 2. PHP `fn()` arrow and `function () use (&$c): void { ... }` + `async` handler
        $src2 = <<<'PHP'
<?php
namespace LocalH2;

function saveItem(int $n): int
{
    return $n + 1;
}

function Panel(string $title = 'Hi'): mixed
{
    $n = state(1);
    $bump = fn() => $n++;
    $save = async function () use (&$n): void {
        $n = await saveItem($n);
    };
    $notHandler = 123;
    $fmt = fn(int $x): string => '#' . $x;

    return (
        <section>
            <h1>{$title} {$fmt($n)} ({$notHandler})</h1>
            <button onClick={$bump}>Bump</button>
            <button onClick={$save}>Save</button>
        </section>
    );
}
PHP;
        $out2 = $fc->compile($src2, 'panel.lyn');
        Assert::contains('s.n++', $out2->jsCode, 'PHP fn() handler compiled');
        Assert::contains('async', $out2->jsCode, 'async PHP closure handler compiled');
        Assert::contains('saveItem', $out2->jsCode, 'RPC call inside local handler compiled');
        Assert::contains('$fmt = fn(int $x)', $out2->phpCode, 'pure helper closure left untouched in PHP');

        // 3. Handler passed to a child component prop + nested JSX inside attribute expression
        $src3 = <<<'PHP'
<?php
namespace LocalH3;

function Btn(mixed $onClick, mixed $icon = null): mixed
{
    return <button onClick={$onClick}>{$icon} Go</button>;
}

function ParentComp(): mixed
{
    $c = state(0);
    $go = () => $c++;
    $alt = function () {
        $c = 10;
    };

    return (
        <div>
            <Btn onClick={$go} icon={<span onClick={$alt}>*</span>} />
            <p>{$c}</p>
        </div>
    );
}
PHP;
        $out3 = $fc->compile($src3, 'child.lyn');
        Assert::contains('s.c++', $out3->jsCode, 'child component handler prop inlined');
        Assert::contains('s.c = 10', $out3->jsCode, 'nested JSX inside attribute expression rewritten');

        // 4. End-to-end SSR render executes cleanly with zero PHP parse/runtime errors
        $tmp = sys_get_temp_dir() . '/lyn_local_h_' . bin2hex(random_bytes(4)) . '.lyn';
        file_put_contents($tmp, $src1);
        try {
            Lyn::loadFile($tmp);
            $html = \Lyn\Runtime\ComponentRegistry::render('LocalH\\Counter');
            Assert::contains('Also +1', $html->html, 'SSR renders component with local handlers cleanly');
        } finally {
            @unlink($tmp);
        }
    }
}
