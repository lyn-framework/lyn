<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Compiler\CompileError;
use Lyn\Lyn;
use Lyn\Project;
use Lyn\Runtime\Loader;

/**
 * What the compiler reads in a .lyn file besides markup: namespaces, imports, routes, function signatures
 * and component bodies (state, values derived from it, closures), and the checks on component tags and
 * event handlers made while emitting the server's PHP.
 */
final class AnalyzerTest
{
    /** name => [source, line, column, fragment of the message] */
    private const ERRORS = [
        'braced namespace' => [
            "<?php\nnamespace App {\nfunction C(): mixed { return <p>x</p>; }\n}",
            2, 1, 'the braced form `namespace Name { ... }` is not supported',
        ],
        'namespace without a name' => [
            "<?php\nnamespace;\nfunction C(): mixed { return <p>x</p>; }",
            2, 1, 'Expected a namespace name after `namespace`',
        ],
        'two namespaces' => [
            "<?php\nnamespace App;\nnamespace Other;",
            3, 1, 'A .lyn file can declare only one namespace',
        ],
        'namespace after a function' => [
            "<?php\nfunction helper(): int { return 1; }\nnamespace App;",
            3, 1, 'The namespace must be declared before any function',
        ],
        'route segment mixing a parameter and text' => [
            "<?php\nuse Lyn\\Route;\n#[Route('/blog/{slug}.html')]\nfunction Post(string \$slug): mixed { return <p>{\$slug}</p>; }",
            3, 1, "Route segment '{slug}.html' in /blog/{slug}.html: use letters, digits",
        ],
        'route with a trailing slash' => [
            "<?php\nuse Lyn\\Route;\n#[Route('/blog/')]\nfunction Blog(): mixed { return <p>x</p>; }",
            3, 1, 'Route /blog/ has an empty segment (//) or a trailing slash',
        ],
        'state declared twice' => [
            "<?php\nfunction C(): mixed {\n    \$n = state(0);\n    \$n = state(1);\n    return <p>{\$n}</p>;\n}",
            4, 5, 'State $n is declared twice in C',
        ],
        'state named like a parameter' => [
            "<?php\nfunction C(int \$n = 0): mixed {\n    \$n = state(\$n);\n    return <p>{\$n}</p>;\n}",
            3, 5, 'State $n has the same name as a parameter of C; rename one of them',
        ],
        'value set in a loop over state' => [
            "<?php\nfunction C(): mixed {\n    \$items = state([1]);\n    foreach (\$items as \$i) {\n        \$label = 'many';\n    }\n    if (\$items === []) {\n        \$note = 'none';\n    } else {\n        \$note = \$label;\n    }\n    return <p>{\$note}</p>;\n}",
            10, 17, '$label depends on state, but it is changed in a loop, with an operator like .= or ++',
        ],
        'a tag naming a plain function' => [
            "<?php\nfunction shout(string \$s): string { return strtoupper(\$s); }\nfunction C(): mixed {\n    return <Shout s=\"hi\" />;\n}",
            4, 12, '<Shout> refers to the function shout(), which is not a component',
        ],
        'event attribute without a value' => [
            "<?php\nfunction C(): mixed {\n    \$n = state(0);\n    return <button onClick>{\$n}</button>;\n}",
            4, 20, 'onClick needs a function, for example onClick={() => ...}',
        ],
        'event attribute with a string' => [
            "<?php\nfunction C(): mixed {\n    \$n = state(0);\n    return <button onClick=\"go()\">{\$n}</button>;\n}",
            4, 20, 'onClick needs a function',
        ],
        'handler given to a component outside a component' => [
            "<?php\nfunction Button(?\\Lyn\\Runtime\\Handler \$onClick = null): mixed { return <button onClick={\$onClick}>ok</button>; }\nfunction toolbar(): mixed {\n    return <Button onClick={() => print('x')} />;\n}",
            4, 20, 'Event handlers only work inside components (functions whose name starts with a capital letter); onClick on <Button> is outside one',
        ],
        'handler in a list outside a component' => [
            "<?php\nfunction rows(array \$xs): mixed {\n    return <ul>{array_map(fn(\$x) => <li onClick={() => print(\$x)}>{\$x}</li>, \$xs)}</ul>;\n}",
            3, 41, 'Event handlers only work inside components',
        ],
        'handler inside markup given as a prop, in an expression' => [
            // The handler makes the expression render in the browser, where components can't be rendered
            "<?php\nfunction Panel(mixed \$actions = null): mixed { return <div>{\$actions}</div>; }\nfunction C(array \$items): mixed {\n    \$n = state(0);\n    return <div>{count(\$items) > 0 ? <Panel actions={<button onClick={() => \$n++}>Add</button>} /> : ''}</div>;\n}",
            5, 38, '<Panel> is inside markup that re-renders in the browser',
        ],
    ];

    /** @var list<string> */
    private array $dirs = [];

    public function run(): void
    {
        foreach (self::ERRORS as $name => [$src, $line, $column, $fragment]) {
            try {
                Lyn::compileSource($src);
                Assert::true(false, "{$name}: expected a CompileError");
            } catch (CompileError $e) {
                Assert::contains($fragment, $e->getMessage(), $name);
                Assert::same([$line, $column], [$e->sourceLine, $e->sourceColumn], "{$name}: line and column (message: {$e->getMessage()})");
            }
        }

        try {
            $this->testSignatures();
            $this->testImports();
            $this->testTopLevelCodeAroundFunctions();
            $this->testComponentBodies();
            $this->testClosuresInComponentBodies();
            $this->testByReferenceFunctions();
            $this->testHandlersNestedInListMarkup();
            $this->testComponentChildren();
            $this->testUnfinishedCode();
            $this->testErrorWithoutOffset();
        } finally {
            Loader::use(null);
            foreach ($this->dirs as $dir) {
                self::rmdir($dir);
            }
        }
    }

    /** Parameters with attributes, array defaults and references; routes next to other attributes. */
    private function testSignatures(): void
    {
        $project = $this->project([
            'ui/Shop.lyn' => <<<'PHP'
                <?php
                namespace An\Sig;

                use Lyn\Route;

                #[\JetBrains\PhpStorm\Pure]
                function Tags(#[\SensitiveParameter] string $label, array $tags = ['new', 'sale'], int $extra = 0): mixed
                {
                    return <p data-label={$label}>{implode(',', $tags)} {$extra}</p>;
                }

                #[\JetBrains\PhpStorm\Pure, Route('/shop/{id}')]
                function Shop(int $id): mixed
                {
                    return <Tags label={"item {$id}"} />;
                }

                function bump(array &$list, string $item): void
                {
                    $list[] = $item;
                }
                PHP,
        ]);
        $components = $project->components();
        Assert::same(
            [['name' => 'label', 'optional' => false], ['name' => 'tags', 'optional' => true], ['name' => 'extra', 'optional' => true]],
            array_map(static fn (array $p): array => ['name' => $p['name'], 'optional' => $p['optional']], $components['An\Sig\Tags']['props']),
            'an attribute on a parameter and an array default are skipped over',
        );
        Assert::same('/shop/7', $project->routes()->url('An\Sig\Shop', ['id' => 7]), 'a Route next to another attribute');
        $bump = $project->lookup($project->files()[0], (string) file_get_contents($project->files()[0]), 'bump');
        Assert::same([true, false], array_column($bump['params'], 'byRef'), 'a reference parameter');
        Assert::same('<p data-label="item 7">new,sale 0</p>', (string) $project->render('An\Sig\Shop', ['id' => 7]));
    }

    /** `use` statements: groups, aliases, several names, functions and constants. */
    private function testImports(): void
    {
        $project = $this->project([
            'ui/lib.lyn' => <<<'PHP'
                <?php
                namespace An\Imp\Lib;

                function money(int $cents): string { return '$' . number_format($cents / 100, 2); }
                function percent(float $x): string { return round($x * 100) . '%'; }
                function Badge(string $text): mixed { return <b>{$text}</b>; }
                PHP,
            'ui/Price.lyn' => <<<'PHP'
                <?php
                namespace An\Imp;

                use An\Imp\Lib\{function money, function percent as pct, Badge as Unused};
                use An\Imp\Lib, An\Imp\Lib as Library;
                use const PHP_EOL;

                function Price(int $cents, float $off): mixed
                {
                    return <p>{money($cents)} {pct($off)} {Lib\money(1)} {Library\percent(0.5)}</p>;
                }
                PHP,
        ]);
        Assert::same([], self::messages($project->check()));
        Assert::same('<p>$12.50 25% $0.01 50%</p>', (string) $project->render('An\Imp\Price', ['cents' => 1250, 'off' => 0.25]));

        // Malformed imports are left for PHP to report; the names before them still count
        foreach (["use An\\Imp\\Lib\\{function};", "use An\\Imp\\Lib\\;", "use An\\Imp\\Lib\\{money, };"] as $use) {
            $unit = \Lyn\Compiler\Project\SourceUnit::parse("<?php\nnamespace X;\n{$use}\nfunction Y(): mixed { return <p>y</p>; }", 'x.lyn');
            Assert::same(['Y'], array_column($unit->declarations, 'name'), $use);
        }
    }

    /** Classes, closures and strings between the functions of a file are not functions of the file. */
    private function testTopLevelCodeAroundFunctions(): void
    {
        $compiled = Lyn::compileSource(<<<'PHP'
            <?php

            final class Formatter
            {
                public function __construct(private string $unit) {}
                public function format(int $n): string { return "{$n} {$this->unit}" . "${n}"; }
                public function make(): object { return new class { public function hi(): string { return 'hi'; } }; }
            }

            $double = function (int $n) use (&$double): int { return $n * 2; };
            $name = Formatter::class;

            function Total(int $n): mixed
            {
                return <p>{(new Formatter('items'))->format($n)}</p>;
            }
            PHP);
        Assert::same(['Total'], $compiled->componentNames, 'methods, closures and anonymous classes are not functions of the file');
    }

    /** How a component's variables are classified: state, values derived from it, and the rest. */
    private function testComponentBodies(): void
    {
        $project = $this->project([
            'ui/Body.lyn' => <<<'PHP'
                <?php
                namespace An\Body;

                function Body(array $start): mixed
                {
                    $n = state(1);
                    $label = $n > 1 ? 'many' : 'one';
                    $box = new \stdClass();
                    $box->title = 'Box';
                    $key = 'title';
                    $title = $box->$key;
                    $count = 0;
                    ++$count;
                    $copy = &$start;
                    $copy[] = 'x';
                    $joined = '';
                    foreach ($start as $i => $item) {
                        $joined .= $i . $item;
                    }
                    return <p class={$label}>{$title} {$count} {count($start)} {$joined} {$n}</p>;
                }
                PHP,
        ]);
        $html = (string) $project->render('An\Body\Body', ['start' => ['a']]);
        Assert::contains('class="one"', $html);
        Assert::contains('>Box 1 2 0a1x <!--pe:t:0-->1<', $html, 'a dynamic property read, ++$x, a reference assignment, a foreach');
        Assert::notContains('Box', $project->allScripts(), 'a property set on a local object stays on the server');
    }

    /** Closures and arrow functions in a body: their parameters and locals are theirs, not the component's. */
    private function testClosuresInComponentBodies(): void
    {
        $compiled = Lyn::compileSource(<<<'PHP'
            <?php
            function List_(array $items): mixed
            {
                $n = state(0);
                $len = fn(string $s): int => strlen($s);
                $pick = function (array $xs) use ($items): array { $n = count($xs); return array_slice($items, 0, $n); };
                $ref = fn&(array &$xs): array => $xs;
                $first = function &(array &$xs): mixed { $n = 0; return $xs[$n]; };
                $shown = count($pick($items)) + $len('abc') + count($ref($items)) + (int) isset($first);
                return <div><p>{$shown}</p><button onClick={() => $n++}>{$n}</button></div>;
            }
            PHP);
        Assert::same(['List_'], $compiled->componentNames, '$n assigned inside closures is not the state $n');
        Assert::notContains('pick', $compiled->jsCode, 'a closure whose local is named like a state does not depend on it (regression)');
    }

    /** A function returning by reference is a function of the file like any other (regression: it was skipped). */
    private function testByReferenceFunctions(): void
    {
        $project = $this->project([
            'ui/store.lyn' => <<<'PHP'
                <?php
                namespace An\Ref\Store;

                function &registry(): array
                {
                    static $items = ['a', 'b'];
                    return $items;
                }
                PHP,
            'ui/Size.lyn' => <<<'PHP'
                <?php
                namespace An\Ref;

                use function An\Ref\Store\registry;

                function Size(): mixed
                {
                    return <p>{count(registry())}</p>;
                }
                PHP,
        ]);
        Assert::same([], self::messages($project->check()));
        Assert::same('<p>2</p>', (string) $project->render('An\Ref\Size'), "the file declaring registry() is loaded");
    }

    /** An element whose child expression holds a handler, in a list: the whole list renders in the browser. */
    private function testHandlersNestedInListMarkup(): void
    {
        $compiled = Lyn::compileSource(<<<'PHP'
            <?php
            function Picker(array $items): mixed
            {
                $picked = state(0);
                return <ul>{array_map(fn($x) => <li>{$x > 1 ? <b onClick={() => $picked = $x}>{$x}</b> : 'none'}</li>, $items)}</ul>;
            }
            PHP);
        Assert::contains('reactiveBlock(', $compiled->phpCode, 'the list is a block the browser renders');
        Assert::contains('picked', $compiled->jsCode);
    }

    private function testComponentChildren(): void
    {
        $project = $this->project([
            'ui/Card.lyn' => <<<'PHP'
                <?php
                namespace An\Kids;

                function Card(mixed $children = null): mixed { return <section>{$children}</section>; }
                function Page(): mixed { return <Card>Hello <b>world</b>{'!'}</Card>; }
                PHP,
        ]);
        Assert::same('<section>Hello <b>world</b>!</section>', (string) $project->render('An\Kids\Page'), 'several children are passed as one fragment');
    }

    /**
     * Code being typed (editors compile unsaved text): a half-written function or statement is left for PHP
     * to report, and everything before it still works.
     */
    private function testUnfinishedCode(): void
    {
        $head = "<?php\nnamespace An\\Typing;\nfunction Done(): mixed { return <p>done</p>; }\n";
        $tails = [
            'function',
            'function half',
            'function half(',
            'function half(int $a)',
            'function half(int $a);',
            'function half(int $a) {',
            'function half() { return 1;',
            '#[Route(\'/x\')',
            'use',
        ];
        foreach ($tails as $tail) {
            $unit = \Lyn\Compiler\Project\SourceUnit::parse($head . $tail, 'typing.lyn');
            Assert::same(['Done'], array_column($unit->declarations, 'name'), "followed by: {$tail}");
        }

        // A statement missing its semicolon, or a bracket left open, in a component body
        $compiled = Lyn::compileSource("<?php\nfunction C(): mixed {\n    \$n = state(1);\n    \$twice = \$n * 2\n}");
        Assert::same(['C'], $compiled->componentNames);
        $compiled = Lyn::compileSource("<?php\nfunction C(): mixed {\n    \$n = state(1);\n    foreach (\$n as \$x\n}");
        Assert::same(['C'], $compiled->componentNames);
    }

    /** An error without a position keeps the file it was found in. */
    private function testErrorWithoutOffset(): void
    {
        $e = (new CompileError('Something is wrong'))->withLocation("<?php\n", 'ui/A.lyn');
        Assert::same(['ui/A.lyn: Something is wrong', null], [$e->getMessage(), $e->sourceLine]);
    }

    // ---------------------------------------------------------------------------------------------

    /** @param array<string, string> $files */
    private function project(array $files): Project
    {
        $dir = sys_get_temp_dir() . '/lyn_analyzer_' . bin2hex(random_bytes(5));
        mkdir($dir);
        $dir = (string) realpath($dir);
        $this->dirs[] = $dir;
        foreach ($files as $path => $contents) {
            if (!is_dir(dirname("{$dir}/{$path}"))) {
                mkdir(dirname("{$dir}/{$path}"), 0777, true);
            }
            file_put_contents("{$dir}/{$path}", $contents);
        }
        return new Project(["{$dir}/ui"], "{$dir}/cache", $dir);
    }

    /** @param list<CompileError> $errors @return list<string> */
    private static function messages(array $errors): array
    {
        return array_map(static fn (CompileError $e): string => $e->getMessage(), $errors);
    }

    private static function rmdir(string $dir): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}
