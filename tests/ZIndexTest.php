<?php

declare(strict_types=1);

namespace Lyn\Tests;

use InvalidArgumentException;
use Lyn\Compiler\FileCompiler;
use Lyn\Runtime\BrowserFunctions;
use Lyn\Ui\ZIndex;

final class ZIndexTest
{
    public function run(): void
    {
        ZIndex::reset();
        try {
            $this->testPhpManager();
            $this->testGlobalHelpers();
            $this->testComponentAndJsRuntime();
        } finally {
            ZIndex::reset();
        }
    }

    private function testPhpManager(): void
    {
        // Default layers
        Assert::same(0, ZIndex::layer('base'));
        Assert::same(100, ZIndex::layer('sticky'));
        Assert::same(200, ZIndex::layer('dropdown'));
        Assert::same(300, ZIndex::layer('overlay'));
        Assert::same(400, ZIndex::layer('drawer'));
        Assert::same(500, ZIndex::layer('modal'));
        Assert::same(510, ZIndex::layer('modal', 10));
        Assert::same(600, ZIndex::layer('popover'));
        Assert::same(700, ZIndex::layer('toast'));
        Assert::same(800, ZIndex::layer('tooltip'));
        Assert::true(isset(ZIndex::layers()['modal']));

        // Unknown layer throws
        $badLayer = false;
        try {
            ZIndex::layer('nonexistent');
        } catch (InvalidArgumentException) {
            $badLayer = true;
        }
        Assert::true($badLayer, 'unknown z-index layer throws');

        // Dynamic stacking: next / current / stack / release
        Assert::same(500, ZIndex::current('modal'), 'empty stack returns base');
        Assert::same([], ZIndex::stack('modal'));
        Assert::same(501, ZIndex::next('modal'));
        Assert::same(502, ZIndex::next('modal'));
        Assert::same(502, ZIndex::current('modal'));
        Assert::same([501, 502], ZIndex::stack('modal'));

        Assert::true(ZIndex::release('modal', 502), 'release top returns true');
        Assert::same(501, ZIndex::current('modal'), 'top drops to 501');
        Assert::same(false, ZIndex::release('modal', 999), 'release missing returns false');
        Assert::same(502, ZIndex::next('modal'), 'next reuses 502 after top release');
        Assert::true(ZIndex::release('modal', 501));
        Assert::true(ZIndex::release('modal', 502));
        Assert::same(500, ZIndex::current('modal'));

        // Configure (merge & replace) + invalid layer name
        ZIndex::configure(['banner' => 150, 'modal' => 1000]);
        Assert::same(150, ZIndex::layer('banner'));
        Assert::same(1000, ZIndex::layer('modal'));
        Assert::same(800, ZIndex::layer('tooltip'), 'merge keeps existing layers');

        $css = ZIndex::cssVars();
        Assert::contains('--z-banner:150', $css);
        Assert::contains('--z-modal:1000', $css);

        ZIndex::configure(['only' => 50], replace: true);
        Assert::same(['only' => 50], ZIndex::layers());

        $badName = false;
        try {
            ZIndex::configure(['123bad!' => 10]);
        } catch (InvalidArgumentException) {
            $badName = true;
        }
        Assert::true($badName, 'invalid layer name throws');

        ZIndex::reset();
        Assert::same(500, ZIndex::layer('modal'), 'reset restores defaults');
    }

    private function testGlobalHelpers(): void
    {
        ZIndex::reset();
        Assert::same(500, z_index('modal'));
        Assert::same(505, z_index('modal', 5));
        Assert::same(500, z_index_current('modal'));
        Assert::same(501, z_index_next('modal'));
        Assert::same(501, z_index_current('modal'));
        Assert::true(z_index_release('modal', 501));
        Assert::same(500, z_index_current('modal'));
    }

    private function testComponentAndJsRuntime(): void
    {
        $src = <<<'PHP'
<?php
namespace ZTest;

function ModalDemo(): mixed
{
    $z = state(0);
    $open = () => { $z = z_index_next('modal'); };
    $close = () => {
        z_index_release('modal', $z);
        $z = 0;
    };

    return (
        <div>
            <button onClick={$open}>Open</button>
            {$z > 0 ? <div style={'z-index:' . $z} data-drop={z_index('dropdown', 5)} data-top={z_index_current('modal')}><button onClick={$close}>Close</button></div> : null}
        </div>
    );
}
PHP;
        $out = (new FileCompiler())->compile($src, 'modal.lyn');
        Assert::contains('__pe.php.z_index_next', $out->jsCode, 'z_index_next compiled to JS builtin');
        Assert::contains('__pe.php.z_index_release', $out->jsCode, 'z_index_release compiled to JS builtin');
        Assert::contains('__pe.php.z_index_current', $out->jsCode, 'z_index_current compiled to JS builtin');
        Assert::contains('__pe.php.z_index(', $out->jsCode, 'z_index compiled to JS builtin');

        // Execute the actual tree-shaken JS builtins in Node to verify full JS parity + 100% coverage
        $bundle = BrowserFunctions::for($out->jsCode);
        $script = <<<JS
const __pe = { php: { intval: v => Math.trunc(Number(v) || 0), extend(fn) { Object.assign(__pe.php, fn({ global: globalThis, php: __pe.php })); } } };
{$bundle}
const p = __pe.php;
if (p.z_index() !== 0) throw new Error('default base');
if (p.z_index('modal') !== 500) throw new Error('modal base');
if (p.z_index('modal', 10) !== 510) throw new Error('modal offset');
if (p.z_index_current() !== 500) throw new Error('default current');
if (p.z_index_release('modal', 501) !== false) throw new Error('release empty stack');
if (p.z_index_next() !== 501) throw new Error('next 1');
if (p.z_index_next('modal') !== 502) throw new Error('next 2');
if (p.z_index_current('modal') !== 502) throw new Error('current 502');
if (p.z_index_release('modal', 999) !== false) throw new Error('release missing');
if (p.z_index_release('modal', 502) !== true) throw new Error('release 502');
if (p.z_index_current('modal') !== 501) throw new Error('current 501');
let threw = false;
try { p.z_index('nope'); } catch { threw = true; }
if (!threw) throw new Error('unknown layer should throw');
console.log('JS_ZINDEX_OK');
JS;
        $tmp = sys_get_temp_dir() . '/lyn_zidx_' . bin2hex(random_bytes(4)) . '.js';
        file_put_contents($tmp, $script);
        try {
            $res = trim((string) shell_exec('node ' . escapeshellarg($tmp) . ' 2>&1'));
            Assert::same('JS_ZINDEX_OK', $res, 'JS z_index runtime parity passed');
        } finally {
            @unlink($tmp);
        }
    }
}
