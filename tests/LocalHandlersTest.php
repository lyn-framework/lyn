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
        Assert::contains('s.count = __pe.php.inc(s.count)', $out1->jsCode, 'JS arrow handler compiled');
        Assert::contains('s.label = $e.target.value', $out1->jsCode, 'event arg handler compiled');
        Assert::contains('s.count = 0', $out1->jsCode, 'block handler compiled');
        Assert::notContains('$inc =', $out1->phpCode, 'handler declaration stripped from PHP body');
        Assert::notContains('$reset =', $out1->phpCode, 'block handler declaration stripped from PHP body');
        Assert::notContains('$onType =', $out1->phpCode, 'event handler declaration stripped from PHP body');

        // 2. PHP `fn()` arrow and `function () use (&$c): void { ... }` calling a server function (no async/await needed)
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
    $save = function () use (&$n): void {
        $n = saveItem($n);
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
        Assert::contains('s.n = __pe.php.inc(s.n)', $out2->jsCode, 'PHP fn() handler compiled');
        Assert::contains('async', $out2->jsCode, 'PHP closure calling server fn auto-compiles to async JS');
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
        Assert::contains('s.c = __pe.php.inc(s.c)', $out3->jsCode, 'child component handler prop inlined');
        Assert::contains('s.c = 10', $out3->jsCode, 'nested JSX inside attribute expression rewritten');

        // 4. Named local function inside a component calling a server function (auto-awaited without async/await)
        $src4 = <<<'PHP'
<?php
namespace LocalH4;

function persist(int $v): int
{
    return $v * 2;
}

function NamedHandlerApp(): mixed
{
    $count = state(0);
    $label = state('');

    function increment(): void
    {
        $count++;
    }

    function on_type($e): void
    {
        $label = $e->target->value;
    }

    function save_count(): void
    {
        $count = persist($count);
    }

    function save_and_label(): void
    {
        save_count();
        $label = 'saved';
    }

    return (
        <section>
            <input value={$label} onInput={on_type} />
            <button onClick={increment}>Increment</button>
            <button onClick={save_and_label}>Save</button>
            <p>{$count}</p>
        </section>
    );
}
PHP;
        $out4 = $fc->compile($src4, 'named.lyn');
        Assert::contains('s.count = __pe.php.inc(s.count)', $out4->jsCode, 'named local function compiled');
        Assert::contains('s.label = $e.target.value', $out4->jsCode, 'named local function with event param compiled');
        Assert::contains('async', $out4->jsCode, 'named local function calling server fn auto-compiles to async JS');
        Assert::contains('(await $save_count())', $out4->jsCode, 'transitive local handler call auto-awaited');
        Assert::notContains('function increment(', $out4->phpCode, 'named local function removed from PHP body');

        // Reject async on local handlers cleanly
        Assert::throws(
            static fn () => $fc->compile("<?php\nfunction A(): mixed { \$n = state(0); async function go(): void { \$n++; } return <button onClick={go}>{\$n}</button>; }\n", 'a.lyn'),
            "'async' is not supported in Lyn",
        );
        Assert::throws(
            static fn () => $fc->compile("<?php\nfunction A(): mixed { \$n = state(0); \$go = async () => \$n++; return <button onClick={\$go}>{\$n}</button>; }\n", 'b.lyn'),
            "'async' is not supported in Lyn",
        );

        // 6. Transitive local handler calls (handler calling another local handler)
        $src6 = <<<'PHP'
<?php
namespace LocalH6;

function ChainedHandlers(): mixed
{
    $current = state(0);
    $double = $current * 2;
    $increase = () => $current++;

    function step_by_two(): void
    {
        $increase();
        $increase();
    }

    function inc(): void
    {
        step_by_two();
    }

    $quick = () => step_by_two();

    return (
        <section>
            <button onClick={inc}>+2</button>
            <button onClick={$quick}>Quick +2</button>
            <p>{$current} / {$double}</p>
        </section>
    );
}
PHP;
        $out6 = $fc->compile($src6, 'chained.lyn');
        Assert::contains('$increase = () => (__pe.php.post(s.current, s.current = __pe.php.inc(s.current)))', $out6->jsCode, 'transitive $increase helper bound inside handler');
        Assert::contains('$step_by_two()', $out6->jsCode, 'named local callee rewritten to $step_by_two()');
        $phpBody6 = explode('ComponentRegistry::register', $out6->phpCode)[0];
        Assert::notContains('$increase =', $phpBody6, 'transitive $increase stripped from PHP body');
        Assert::notContains('function step_by_two', $phpBody6, 'transitive named helper stripped from PHP body');

        // 7. Inline JSX arrows calling local handlers (with arguments, block bodies, named fns, transitive deps, and "{$var}" interpolation)
        $src7 = <<<'PHP'
<?php
namespace LocalH7;

function persist_tab(string $tab): string
{
    return $tab;
}

function TabsInline(): mixed
{
    $tab = state('all');
    $msg = state('');

    $setTab = ($next) => {
        $tab = $next;
        $msg = "Switched to {$next}";
    };

    function save_and_switch($next): void
    {
        $saved = persist_tab($next);
        $setTab($saved);
    }

    return (
        <div>
            <button onClick={() => $setTab('pending')}>Pending</button>
            <button onClick={() => { save_and_switch('approved'); }}>Approve</button>
            <button onClick={() => save_and_switch('denied')}>Deny</button>
            <p>{$tab}: {$msg}</p>
        </div>
    );
}
PHP;
        $out7 = $fc->compile($src7, 'inline_deps.lyn');
        Assert::contains('$setTab = ($next) =>', $out7->jsCode, 'inline arrow receives $setTab preamble');
        Assert::contains('Switched to ', $out7->jsCode, 'double-quoted "{$next}" inside local handler parses cleanly');
        Assert::contains('(await $save_and_switch(', $out7->jsCode, 'inline arrow auto-awaits async local handler');
        $phpBody7 = explode('ComponentRegistry::register', $out7->phpCode)[0];
        Assert::notContains('$setTab =', $phpBody7, '$setTab stripped from PHP body when only called from inline arrows');
        Assert::notContains('function save_and_switch', $phpBody7, 'named fn stripped from PHP body when only called from inline arrows');

        // 5. End-to-end SSR render executes cleanly TWICE (proving zero PHP "Cannot redeclare" error)
        $tmp = sys_get_temp_dir() . '/lyn_local_h_' . bin2hex(random_bytes(4)) . '.lyn';
        file_put_contents($tmp, $src4);
        try {
            Lyn::loadFile($tmp);
            $html1 = \Lyn\Runtime\ComponentRegistry::render('LocalH4\\NamedHandlerApp');
            $html2 = \Lyn\Runtime\ComponentRegistry::render('LocalH4\\NamedHandlerApp');
            Assert::contains('Increment', $html1->html, '1st SSR render succeeds');
            Assert::contains('Increment', $html2->html, '2nd SSR render succeeds without redeclare error');
        } finally {
            @unlink($tmp);
        }
    }
}
