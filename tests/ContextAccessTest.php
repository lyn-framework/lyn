<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Auth;
use Lyn\Auth\Session;
use Lyn\Context;
use Lyn\Http\App;
use Lyn\Project;
use Lyn\Runtime\RpcError;

final class ContextAccessTest
{
    public function run(): void
    {
        Context::resetAll();
        Auth::reset();
        Session::reset();
        Session::useMemory(true);

        $dir = sys_get_temp_dir() . '/lyn_ctx_access_' . bin2hex(random_bytes(4));
        mkdir($dir . '/ui/Pages/Admin', 0775, true);
        file_put_contents($dir . '/lyn.json', json_encode([
            'sources' => ['ui' => 'CtxApp\\Ui'],
            'cache' => '.lyn-cache',
            'pages' => 'ui/Pages',
        ]));

        // 1. Runtime Context policies: serverOnly, allow, guard, strict + Levenshtein suggestion
        Auth::defineGate('admin', static fn (array $u): bool => ($u['role'] ?? '') === 'admin');
        Context::define('cart', static fn (): array => ['mug' => 1]);
        Context::define('db.secret', static fn (): string => 'top-secret', serverOnly: true);
        Context::define(
            'admin.flags',
            static fn (): array => ['beta' => true],
            guard: static fn (): bool => Auth::can('admin'),
            allow: ['CtxApp\\Ui\\Pages\\Admin\\*'],
            readonly: true,
        );

        // serverOnly works via Context::get() on server, blocked for browser, omitted from snapshot()
        Assert::same('top-secret', Context::get('db.secret'), 'serverOnly readable on server');
        Assert::same(false, array_key_exists('db.secret', Context::snapshot()), 'serverOnly omitted from snapshot');
        $blockedBrowser = false;
        try {
            Context::use('db.secret', '', 'CtxApp\\Ui\\Pages\\Home');
        } catch (RpcError $e) {
            $blockedBrowser = $e->status === 403;
        }
        Assert::true($blockedBrowser, 'serverOnly blocked when bound via context()');

        // allow-list + guard enforced at runtime
        $blockedScope = false;
        try {
            Context::use('admin.flags', [], 'CtxApp\\Ui\\Pages\\Home');
        } catch (RpcError $e) {
            $blockedScope = $e->status === 403;
        }
        Assert::true($blockedScope, 'non-allowed component blocked from admin.flags');

        $blockedGuard = false;
        try {
            Context::use('admin.flags', [], 'CtxApp\\Ui\\Pages\\Admin\\Panel');
        } catch (RpcError $e) {
            $blockedGuard = $e->status === 403;
        }
        Assert::true($blockedGuard, 'guest blocked by admin guard');

        Auth::login(['id' => 1, 'role' => 'admin']);
        Assert::same(['beta' => true], Context::use('admin.flags', [], 'CtxApp\\Ui\\Pages\\Admin\\Panel'), 'admin inside Admin\\* allowed');

        // strict mode catches typos with suggestion
        Context::strict(true);
        $typoMsg = '';
        try {
            Context::use('crat', [], 'CtxApp\\Ui\\Pages\\Home');
        } catch (RpcError $e) {
            $typoMsg = $e->getMessage();
        }
        Assert::contains("did you mean 'cart'?", $typoMsg, 'strict mode suggests closest key on typo');

        // 2. Compile-time `lyn check` catches all 4 violations across files!
        file_put_contents($dir . '/ui/Pages/Bad.lyn', <<<'PHP'
<?php
namespace CtxApp\Ui\Pages;

function Bad(): mixed
{
    $s = context('db.secret', '');
    $a = context('admin.flags', []);
    $t = context('crat', []);
    return <p>{$s}{$t}</p>;
}
PHP);
        file_put_contents($dir . '/ui/Pages/Admin/Panel.lyn', <<<'PHP'
<?php
namespace CtxApp\Ui\Pages\Admin;

function Panel(): mixed
{
    $flags = context('admin.flags', []);
    return <button onClick={() => $flags['beta'] = false}>Toggle</button>;
}
PHP);

        try {
            $project = Project::fromConfigFile($dir . '/lyn.json');
            $problems = $project->check();
            $messages = implode("\n", array_map(static fn ($e): string => $e->getMessage(), $problems));

            Assert::contains("Context 'db.secret' is server-only", $messages, 'lyn check catches serverOnly context()');
            Assert::contains("is not allowed to access context 'admin.flags'", $messages, 'lyn check catches allow-list violation');
            Assert::contains("Unknown context key 'crat' (did you mean 'cart'?)", $messages, 'lyn check catches strict-mode typo');
            Assert::contains("Context 'admin.flags' is read-only", $messages, 'lyn check catches readonly mutation');

            // Clean component passes with 0 errors
            @unlink($dir . '/ui/Pages/Bad.lyn');
            file_put_contents($dir . '/ui/Pages/Admin/Panel.lyn', <<<'PHP'
<?php
namespace CtxApp\Ui\Pages\Admin;

function Panel(): mixed
{
    $flags = context('admin.flags', []);
    return <p>{$flags['beta'] ? 'Beta ON' : 'Beta OFF'}</p>;
}
PHP);
            $cleanProblems = $project->check();
            Assert::same([], $cleanProblems, 'valid read-only allowed component passes lyn check');

            // Render via App as admin -> 200
            $app = new App($project);
            $resp = $app->handle('GET', '/admin/panel');
            Assert::same(200, $resp->status, 'admin renders /admin/panel');
            Assert::contains('Beta ON', $resp->body, 'context value rendered');
        } finally {
            self::rmDir($dir);
            Context::resetAll();
            Auth::reset();
            Session::reset();
        }
    }

    private static function rmDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
