<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Compiler\CompileError;
use Lyn\Compiler\Project\SourceUnit;
use Lyn\Lyn;
use Lyn\Project;
use Lyn\Runtime\Loader;

/**
 * Finding markup in PHP code: what is markup and what is PHP (comments, strings, heredocs, comparisons),
 * the attribute and text forms markup accepts, and the mistakes it reports.
 */
final class JsxParserTest
{
    /** name => [source, line, column, message] */
    private const ERRORS = [
        'expression in place of an attribute' => [
            "<?php\nfunction C(array \$a): mixed {\n    return <p {\$a}>hi</p>;\n}",
            3, 15, "Unexpected '{' in the attributes of <p>; an attribute needs a name, as in name={...}",
        ],
        'character that cannot start an attribute' => [
            "<?php\nfunction C(): mixed {\n    return <p @click=\"go\">hi</p>;\n}",
            3, 15, "Unexpected character '@' in the attributes of <p>",
        ],
        'end of file after =' => [
            "<?php\nfunction C(): mixed {\n    return <p class=",
            3, 21, "Unexpected end of file after 'class='",
        ],
        'unclosed quote' => [
            "<?php\nfunction C(): mixed {\n    return <p class=\"a>hi</p>;\n}",
            3, 21, "Unclosed quote in the value of 'class' on <p>",
        ],
        'empty expression as a value' => [
            "<?php\nfunction C(): mixed {\n    return <p class={}>hi</p>;\n}",
            3, 21, "Attribute 'class' has an empty {} value",
        ],
        'unquoted value' => [
            "<?php\nfunction C(): mixed {\n    return <p class=big>hi</p>;\n}",
            3, 21, "The value of 'class' must be in quotes or in {...}",
        ],
        'opening tag cut short' => [
            "<?php\nfunction C(): mixed {\n    return <p class=\"a\"",
            3, 24, "Expected '>' to end the opening tag <p>",
        ],
        'closing tag cut short' => [
            "<?php\nfunction C(): mixed {\n    return <p>hi</p",
            3, 20, "Expected '>' in closing tag </p>",
        ],
        'element never closed' => [
            "<?php\nfunction C(): mixed {\n    return <div><p>hi</p>;\n}",
            3, 12, '<div> is never closed; expected </div>',
        ],
        'fragment never closed' => [
            "<?php\nfunction C(): mixed {\n    return <><p>hi</p>;\n}",
            3, 12, '<> is never closed; expected </>',
        ],
        'expression never closed' => [
            "<?php\nfunction C(int \$x): mixed {\n    return <p>{\$x",
            3, 15, "Unclosed '{' in JSX",
        ],
    ];

    /** @var list<string> */
    private array $dirs = [];

    public function run(): void
    {
        foreach (self::ERRORS as $name => [$src, $line, $column, $message]) {
            try {
                Lyn::compileSource($src);
                Assert::true(false, "{$name}: expected a CompileError");
            } catch (CompileError $e) {
                Assert::same("Line {$line}, column {$column}: {$message}", $e->getMessage(), $name);
            }
        }

        try {
            $this->testMarkupForms();
            $this->testPhpAroundMarkup();
            $this->testUnfinishedCode();
        } finally {
            Loader::use(null);
            foreach ($this->dirs as $dir) {
                self::rmdir($dir);
            }
        }
    }

    /** Text with '<', spacing inside tags, style text, empty and commented expressions. */
    private function testMarkupForms(): void
    {
        $html = $this->render(<<<'PHP'
            <?php
            namespace Jp\Forms;

            function Forms(int $n): mixed
            {
                return <div class= "box">
                    <p>a < b and 1 <2</p >
                    <style>/* </p> and </div> are no tags here */</style>
                    <i>{}</i>
                    <b>{
                        // the count
                        $n
                    }</b>
                    <pre>{<<<TXT
                        {$n} items
                        TXT}</pre>
                </div>;
            }
            PHP, 'Jp\Forms\Forms', ['n' => 3]);
        Assert::contains('<div class="box">', $html, 'spaces after = are skipped');
        Assert::contains('<p>a &lt; b and 1 &lt;2</p>', $html, "'<' not starting a tag is text; a space may end a closing tag");
        Assert::contains('<style>/* </p> and </div> are no tags here */</style>', $html, "'</' in a style is its text unless it closes the style");
        Assert::contains('<i></i>', $html, 'an empty expression renders nothing');
        Assert::contains('<b>3</b>', $html, 'a line comment inside an expression');
        Assert::contains('<pre>3 items</pre>', $html, 'a heredoc inside an expression');
    }

    /** Comments and strings next to markup are PHP, whatever they contain. */
    private function testPhpAroundMarkup(): void
    {
        $html = $this->render(<<<'PHP'
            <?php // a comment ending at the closing tag ?><?php
            namespace Jp\Php;

            /**
             * Doc comment with <b>markup</b> in it
             */
            function Php(array $m): mixed
            {
                $a = "{$m['a']} <i>not markup</i>";
                $b = "{$m["b"]}";
                $name = 'a';
                $c = "{${'name'}}";
                return <p>{$a} {$b} {$c}</p>;
            }
            PHP, 'Jp\Php\Php', ['m' => ['a' => 'x', 'b' => 'y']]);
        Assert::same('<p>x &lt;i&gt;not markup&lt;/i&gt; y a</p>', $html);
    }

    /** Text being typed: markup and strings cut off at the end of the file are left to PHP to report. */
    private function testUnfinishedCode(): void
    {
        $head = "<?php\nfunction Done(): mixed { return <p>done</p>; }\n";
        foreach (['/* a comment left open', 'return <', 'return <Card', '$s = "abc', '$s = "{$x', '$t = <<<', '$t = <<<1', "\$t = <<<TXT\nabc", "\$t = <<<TXT\nabc\n"] as $tail) {
            $unit = SourceUnit::parse($head . $tail, 'typing.lyn');
            Assert::same(['Done'], array_column($unit->declarations, 'name'), "followed by: {$tail}");
        }
    }

    // ---------------------------------------------------------------------------------------------

    private function render(string $source, string $component, array $props): string
    {
        $dir = sys_get_temp_dir() . '/lyn_jsx_' . bin2hex(random_bytes(5));
        mkdir("{$dir}/ui", 0777, true);
        $dir = (string) realpath($dir);
        $this->dirs[] = $dir;
        file_put_contents("{$dir}/ui/" . substr($component, (int) strrpos($component, '\\') + 1) . '.lyn', $source);
        return (string) (new Project(["{$dir}/ui"], "{$dir}/cache", $dir))->render($component, $props);
    }

    private static function rmdir(string $dir): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}
