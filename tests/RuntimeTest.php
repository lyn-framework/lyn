<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Lyn;
use Lyn\Runtime\ComponentRegistry;

final class RuntimeTest
{
    public function run(): void
    {
        $this->testSsrRenderingAndEscaping();
        $this->testInteractiveIslandAndNestedComponents();
        $this->testDirectFunctionCallEqualsJsxRender();
        $this->testFragmentsAndBooleanAttributes();
        $this->testHandlerCapturesAreSentToTheBrowser();
        $this->testBindingRenderedTwiceIsAnError();
        $this->testValuesTheBrowserCantReceiveAreErrors();
        $this->testListOfInteractiveRowsRendersAsBlock();
    }

    private function testHandlerCapturesAreSentToTheBrowser(): void
    {
        $this->loadSource(<<<'PHP'
<?php
function Resetter(int $initial, string $secret = 'server-only'): mixed {
    $count = state($initial);
    return <div>
        <p>{$count} {$secret}</p>
        <button onClick={() => $count = $initial}>reset</button>
    </div>;
}
PHP);
        $html = (string) ComponentRegistry::render('Resetter', ['initial' => 7]);
        Assert::contains('"state":{"count":7}', $html);
        Assert::contains('"props":{"initial":7}', $html);
        Assert::notContains('"secret"', $html, 'Values only rendered on the server are not sent to the browser');
        Assert::contains('server-only', $html);
    }

    private function testBindingRenderedTwiceIsAnError(): void
    {
        $this->loadSource(<<<'PHP'
<?php
function Twice(): mixed {
    $n = state(0);
    $rows = [];
    foreach ([1, 2] as $i) {
        $rows[] = <button onClick={() => $n++}>{$i}</button>;
    }
    return <div>{$rows}</div>;
}
PHP);
        try {
            ComponentRegistry::render('Twice');
            Assert::true(false, 'expected an error for a binding rendered twice');
        } catch (\RuntimeException $e) {
            Assert::contains('<Twice>', $e->getMessage());
            Assert::contains('rendered more than once', $e->getMessage());
        }
    }

    private function testValuesTheBrowserCantReceiveAreErrors(): void
    {
        $this->loadSource(<<<'PHP'
<?php
function Holder(mixed $thing): mixed {
    $n = state(0);
    return <button onClick={() => $n = $thing}>{$n}</button>;
}
function Bad(): mixed {
    $s = state(new \DateTimeImmutable());
    return <p>{$s}</p>;
}
PHP);
        foreach ([fn () => 1, new \ArrayObject()] as $thing) {
            try {
                ComponentRegistry::render('Holder', ['thing' => $thing]);
                Assert::true(false, 'expected an error for ' . get_debug_type($thing));
            } catch (\RuntimeException $e) {
                Assert::contains('<Holder>', $e->getMessage());
            }
        }
        Assert::contains('"props":{"thing":{"a":[1,"x"]}}', (string) ComponentRegistry::render('Holder', ['thing' => ['a' => [1, 'x']]]));
        // NAN and INF are null, as JSON.stringify writes them
        Assert::contains('"props":{"thing":[null,1.5]}', (string) ComponentRegistry::render('Holder', ['thing' => [INF, 1.5]]));
        try {
            ComponentRegistry::render('Bad');
            Assert::true(false, 'expected an error for object state');
        } catch (\RuntimeException $e) {
            Assert::contains('<Bad>', $e->getMessage());
        }
    }

    private function testListOfInteractiveRowsRendersAsBlock(): void
    {
        $this->loadSource(<<<'PHP'
<?php
function Picker(array $options): mixed {
    $picked = state('');
    return <div>
        <ul>{array_map(fn($o) => <li><button onClick={() => $picked = $o}>{$o}</button></li>, $options)}</ul>
        <p>{$picked}</p>
    </div>;
}
PHP);
        $html = (string) ComponentRegistry::render('Picker', ['options' => ['a', '<b>']]);
        Assert::contains('<!--pe:b:0-->', $html);
        Assert::contains('&lt;b&gt;', $html, 'Block content is escaped');
        Assert::true((bool) preg_match('~<script type="application/json"[^>]*>(.*?)</script>~s', $html, $m));
        Assert::same(['a', '<b>'], json_decode($m[1], true)['props']['options']);
    }

    private function loadSource(string $src): void
    {
        ComponentRegistry::reset();
        $compiled = Lyn::compileSource($src);
        $tmp = tempnam(sys_get_temp_dir(), 'lyn_test_');
        file_put_contents($tmp, $compiled->phpCode);
        try {
            require $tmp;
        } finally {
            @unlink($tmp);
        }
    }

    private function testSsrRenderingAndEscaping(): void
    {
        $this->loadSource(<<<'PHP'
<?php
function SafeBox(string $title, mixed $children = null): mixed {
    return (
        <div className="box">
            <h3>{$title}</h3>
            <div>{$children}</div>
        </div>
    );
}
function DemoSsr(): mixed {
    return <SafeBox title="<script>alert(1)</script>"><p>Trusted child</p></SafeBox>;
}
PHP);
        $html = (string) ComponentRegistry::render('DemoSsr');
        Assert::contains('<div class="box">', $html);
        Assert::contains('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        Assert::contains('<p>Trusted child</p>', $html);
        Assert::notContains('data-pe-id', $html, 'Static components should not emit island hydration attrs');
    }

    private function testInteractiveIslandAndNestedComponents(): void
    {
        $this->loadSource(<<<'PHP'
<?php
function Stepper(int $start = 10): mixed {
    $val = state($start);
    return (
        <div class="stepper">
            <span>{$val}</span>
            <button onClick={() => $val++}>+</button>
        </div>
    );
}
function PageWrap(): mixed {
    return (
        <main>
            <Stepper start={5} />
            <Stepper start={20} />
        </main>
    );
}
PHP);
        $html = (string) ComponentRegistry::render('PageWrap');
        Assert::contains('data-pe-comp="Stepper"', $html);
        Assert::contains('<!--pe:t:0-->5<!--/pe:t:0-->', $html);
        Assert::contains('<!--pe:t:0-->20<!--/pe:t:0-->', $html);
        Assert::contains('data-pe-state="pe-1"', $html);
        Assert::contains('data-pe-state="pe-2"', $html);
        Assert::contains('"state":{"val":5}', $html);
        Assert::contains('"state":{"val":20}', $html);
    }

    private function testDirectFunctionCallEqualsJsxRender(): void
    {
        $this->loadSource(<<<'PHP'
<?php
function DirectWidget(string $label = 'Go'): mixed {
    $n = state(1);
    return <button onClick={() => $n++}>{$label}: {$n}</button>;
}
PHP);
        $html = (string) DirectWidget(label: 'Tap');
        Assert::contains('data-pe-comp="DirectWidget"', $html);
        Assert::contains('Tap: <!--pe:t:0-->1<!--/pe:t:0-->', $html);
    }

    private function testFragmentsAndBooleanAttributes(): void
    {
        $this->loadSource(<<<'PHP'
<?php
function FragComp(): mixed {
    return (
        <>
            <input type="text" required disabled={false} />
            <br />
        </>
    );
}
PHP);
        $html = (string) ComponentRegistry::render('FragComp');
        Assert::contains('<input type="text" required><br>', $html);
        Assert::notContains('disabled', $html);
    }
}
