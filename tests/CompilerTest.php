<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Lyn;

final class CompilerTest
{
    public function run(): void
    {
        $this->testCapitalizedVsLowercaseFunctions();
        $this->testComparisonsNotConfusedWithJsx();
        $this->testReactiveStateAndEventsCompilation();
        $this->testStaticComponentProducesZeroJs();
        $this->testReactiveBlockAndArrayHelpers();
        $this->testHandlersCaptureLocalsAndProps();
        $this->testFileFunctionsUsedInMarkupBecomeBrowserHelpers();
        $this->testFunctionsCalledFromHandlersBecomeServerFunctions();
        $this->testOperatorsKeepPhpSemantics();
    }

    private function testCapitalizedVsLowercaseFunctions(): void
    {
        $src = <<<'PHP'
<?php
function helperLower(string $s): string {
    return strtoupper($s);
}

function Greeting(string $name): mixed {
    return <h1>Hello {helperLower($name)}</h1>;
}
PHP;
        $compiled = Lyn::compileSource($src);
        Assert::same(['Greeting'], $compiled->componentNames, 'Only capitalized function is a component');
        Assert::contains("ComponentRegistry::register('Greeting'", $compiled->phpCode);
        Assert::notContains("ComponentRegistry::register('helperLower'", $compiled->phpCode);
    }

    private function testComparisonsNotConfusedWithJsx(): void
    {
        $src = <<<'PHP'
<?php
function Compare(int $a, int $b): mixed {
    $isLess = $a < $b;
    $check = ($a < 10 && $b > 2);
    return <div class={$isLess ? 'lt' : 'gte'}>{$check ? 'ok' : 'no'}</div>;
}
PHP;
        $compiled = Lyn::compileSource($src);
        Assert::contains('$isLess = $a < $b;', $compiled->phpCode);
        Assert::contains('($a < 10 && $b > 2)', $compiled->phpCode);
        Assert::contains("\\Lyn\\Runtime\\Html::element('div'", $compiled->phpCode);
    }

    private function testReactiveStateAndEventsCompilation(): void
    {
        $src = <<<'PHP'
<?php
function Counter(int $initial = 0): mixed {
    $count = state($initial);
    $doubled = $count * 2;
    return (
        <div>
            <span>{$count} / {$doubled}</span>
            <button onClick={() => $count++} disabled={$count <= 0}>+</button>
        </div>
    );
}
PHP;
        $compiled = Lyn::compileSource($src);
        Assert::contains("\$__pe->state('count', \$initial)", $compiled->phpCode);
        Assert::contains('$__pe->reactiveText(0', $compiled->phpCode);
        Assert::contains('$__pe->reactiveText(1', $compiled->phpCode);
        Assert::contains("window.__lyn.register(\"Counter\"", $compiled->jsCode);
        Assert::contains("s.count++", $compiled->jsCode);
        Assert::contains("0: (s, p) => (s.count)", $compiled->jsCode);
        Assert::contains("1: (s, p) => ((s.count * 2))", $compiled->jsCode);
        Assert::contains("attr: \"disabled\"", $compiled->jsCode);
    }

    private function testStaticComponentProducesZeroJs(): void
    {
        $src = <<<'PHP'
<?php
function Badge(string $text, string $tone = 'info'): mixed {
    return <span class={"badge badge-{$tone}"}>{$text}</span>;
}
PHP;
        $compiled = Lyn::compileSource($src);
        Assert::same('', $compiled->jsCode, 'Static component should emit zero JS');
    }

    private function testReactiveBlockAndArrayHelpers(): void
    {
        $src = <<<'PHP'
<?php
function Todo(): mixed {
    $draft = state('');
    $items = state(['a']);
    return (
        <div>
            <input value={$draft} onInput={(e) => $draft = e.target.value} />
            <button onClick={() => { $items[] = trim($draft); $draft = ''; }}>Add</button>
            <ul>
                {array_map(fn($item) => <li>{$item}</li>, $items)}
            </ul>
        </div>
    );
}
PHP;
        $compiled = Lyn::compileSource($src);
        Assert::contains('$__pe->reactiveBlock(0', $compiled->phpCode);
        Assert::contains('s.draft = e.target.value', $compiled->jsCode);
        Assert::contains('s.items = __pe.php.append(s.items, __pe.php.trim(s.draft));', $compiled->jsCode);
        Assert::contains('__pe.php.array_map(($item) => (__pe.h("li", null, $item)), s.items)', $compiled->jsCode);
    }

    private function testHandlersCaptureLocalsAndProps(): void
    {
        $src = <<<'PHP'
<?php
function Reset(int $initial, string $label): mixed {
    $count = state($initial);
    $step = $initial > 10 ? 5 : 1;
    return <div>
        <button onClick={() => $count = $initial}>{$label}</button>
        <button onClick={() => $count += $step}>+</button>
        <p>{$count}</p>
    </div>;
}
PHP;
        $compiled = Lyn::compileSource($src);
        Assert::contains("\$__pe->element(0, ['initial' => \$initial])", $compiled->phpCode, 'Only what the handler reads is captured');
        Assert::contains("\$__pe->element(1, ['step' => \$step])", $compiled->phpCode);
        Assert::notContains("'label' =>", $compiled->phpCode, 'Static props are not sent to the browser');
        Assert::contains('s.count = p.initial;', $compiled->jsCode);
        Assert::contains('s.count = __pe.php.add(s.count, p.step);', $compiled->jsCode);
    }

    private function testFileFunctionsUsedInMarkupBecomeBrowserHelpers(): void
    {
        $src = <<<'PHP'
<?php
function label(int $n): string {
    return $n === 1 ? 'item' : 'items';
}
function Cart(): mixed {
    $n = state(1);
    return <p>{$n} {label($n)}</p>;
}
PHP;
        $compiled = Lyn::compileSource($src);
        Assert::contains('__pe.fn.label = ', $compiled->jsCode);
        Assert::contains('__pe.fn.label(s.n)', $compiled->jsCode);
        Assert::same([], $compiled->serverFunctions, 'A function only used in markup is not exposed over HTTP');
        Assert::notContains('ServerRegistry::register', $compiled->phpCode);
    }

    private function testFunctionsCalledFromHandlersBecomeServerFunctions(): void
    {
        $src = <<<'PHP'
<?php
function saveNote(string $text): string {
    return 'saved ' . $text;
}
function secretHelper(): string {
    return 'never exposed';
}
function Notes(): mixed {
    $text = state('');
    $status = state('');
    return <div>
        <input value={$text} onInput={(e) => $text = e.target.value} />
        <button onClick={() => $status = saveNote($text)}>Save</button>
        <p>{$status}</p>
    </div>;
}
PHP;
        $compiled = Lyn::compileSource($src);
        Assert::same(['saveNote'], $compiled->serverFunctions);
        Assert::contains("\\Lyn\\Runtime\\ServerRegistry::register('saveNote', \\saveNote(...));", $compiled->phpCode);
        Assert::notContains("'secretHelper'", $compiled->phpCode);
        Assert::contains('fn: async (s, p, e) => {', $compiled->jsCode, 'Handlers that call the server are async');
        Assert::contains('s.status = (await window.__lyn.callServer("saveNote", [s.text]));', $compiled->jsCode);
        Assert::notContains('__pe.fn.saveNote', $compiled->jsCode, 'A server function is not shipped to the browser');
    }

    private function testOperatorsKeepPhpSemantics(): void
    {
        $src = <<<'PHP'
<?php
function Ops(): mixed {
    $a = state('5');
    return <p title={$a . 'px'}>{$a + 1} {$a == 5 ? 'loose' : 'no'} {$a ?: 'empty'}</p>;
}
PHP;
        $compiled = Lyn::compileSource($src);
        Assert::contains('__pe.php.add(s.a, 1)', $compiled->jsCode);
        Assert::contains('__pe.php.eq(s.a, 5)', $compiled->jsCode);
        Assert::contains('__pe.php.strval(s.a)', $compiled->jsCode);
    }
}
