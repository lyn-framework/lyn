<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Auth;
use Lyn\Auth\Session;
use Lyn\Cli\AppScaffold;
use Lyn\Config\Env;
use Lyn\Db\Db;
use Lyn\Dev\Studio;
use Lyn\Http\App;
use Lyn\Project;

final class StudioAndScaffoldTest
{
    public function run(): void
    {
        Db::reset();
        Env::reset();
        Auth::reset();
        Session::reset();
        Session::useMemory(true);

        $dir = sys_get_temp_dir() . '/lyn_studio_app_' . bin2hex(random_bytes(4));
        try {
            // 1. Scaffold a full-stack app with `AppScaffold::createApp`
            $created = AppScaffold::createApp($dir);
            Assert::true(in_array('lyn.json', $created, true), 'scaffolded lyn.json');
            Assert::true(in_array('.env', $created, true), 'scaffolded .env');
            Assert::true(in_array('ui/Pages/Dashboard.lyn', $created, true), 'scaffolded Dashboard.lyn');

            // 2. Verify `lyn check` passes cleanly on the freshly scaffolded app!
            $project = Project::fromConfigFile($dir . '/lyn.json');
            $problems = $project->check();
            Assert::same([], $problems, 'scaffolded full-stack app has 0 compile/check problems');

            // 3. Studio is DISABLED by default in production (returns 404)
            $prodApp = new App($project);
            $prodStudio = $prodApp->handle('GET', Studio::PREFIX);
            Assert::same(404, $prodStudio->status, 'Studio is disabled in production by default');

            // 4. Studio is ENABLED in dev (`App::hot()`), serves UI and API
            $devApp = (new App($project))->hot();
            $ui = $devApp->handle('GET', Studio::PREFIX);
            Assert::same(200, $ui->status, 'Studio HTML served in dev');
            Assert::contains('Lyn Studio', $ui->body, 'Studio title present');
            Assert::contains('id="toggle-theme"', $ui->body, 'Studio theme toggle button present');
            Assert::contains(':root[data-theme="light"]', $ui->body, 'Studio light theme palette present');

            // Overview masks secrets and includes component counts & last compile speed
            $ov = $devApp->handle('GET', Studio::PREFIX . '/api/overview');
            Assert::same(200, $ov->status, 'Studio overview 200');
            $ovData = json_decode($ov->body, true);
            Assert::true($ovData['dbConnected'], 'Studio sees connected DB');
            Assert::same('••••••••', $ovData['env']['APP_KEY'] ?? null, 'Studio masks APP_KEY');
            Assert::true(($ovData['componentsCount'] ?? 0) >= 3, 'Studio reports componentsCount');
            Assert::true(is_array($ovData['lastCompile'] ?? null), 'Studio reports lastCompile');
            Assert::true(isset($ovData['lastCompile']['durationMs']), 'Studio reports lastCompile.durationMs');

            // Routes & RPC explorer
            $rt = $devApp->handle('GET', Studio::PREFIX . '/api/routes');
            Assert::same(200, $rt->status, 'Studio routes 200');
            $rtData = json_decode($rt->body, true);
            Assert::true(count($rtData['pages']) >= 3, 'Studio lists scaffolded pages');
            Assert::true(count($rtData['serverFunctions']) >= 2, 'Studio lists scaffolded server functions');

            // Security: mutating Studio endpoints require POST + X-Lyn-Studio: 1 + same-origin
            $badMethod = $devApp->handle('GET', Studio::PREFIX . '/api/migrations/run');
            Assert::same(405, $badMethod->status, 'Studio mutation rejects GET');
            $noHeader = $devApp->handle('POST', Studio::PREFIX . '/api/migrations/run');
            Assert::same(403, $noHeader->status, 'Studio mutation rejects missing X-Lyn-Studio header');
            $crossSite = $devApp->handle('POST', Studio::PREFIX . '/api/migrations/run', [
                'x-lyn-studio' => '1',
                'sec-fetch-site' => 'cross-site',
            ]);
            Assert::same(403, $crossSite->status, 'Studio mutation rejects cross-site');

            // SQL query runner: SELECT allowed, DROP blocked unless allowWrite=true
            $sel = $devApp->handle('POST', Studio::PREFIX . '/api/db/query', [
                'x-lyn-studio' => '1',
                'content-type' => 'application/json',
            ], json_encode(['sql' => 'SELECT * FROM users']));
            Assert::same(200, $sel->status, 'Studio SELECT query allowed');

            $dropBlocked = $devApp->handle('POST', Studio::PREFIX . '/api/db/query', [
                'x-lyn-studio' => '1',
                'content-type' => 'application/json',
            ], json_encode(['sql' => 'DELETE FROM users']));
            Assert::same(403, $dropBlocked->status, 'Studio blocks write SQL by default');

            // Migrations via Studio API (create a new migration, run it, then roll it back!)
            $migFile = AppScaffold::createMigration('create_notes_table', $dir . '/database/migrations');
            Assert::true(is_file($migFile), 'AppScaffold::createMigration created file');

            $runMig = $devApp->handle('POST', Studio::PREFIX . '/api/migrations/run', ['x-lyn-studio' => '1']);
            Assert::same(200, $runMig->status, 'Studio runs pending migration');
            $runData = json_decode($runMig->body, true);
            Assert::same(1, count($runData['applied']), '1 migration applied');

            $rbMig = $devApp->handle('POST', Studio::PREFIX . '/api/migrations/rollback', ['x-lyn-studio' => '1']);
            Assert::same(200, $rbMig->status, 'Studio rolls back migration');
            $rbData = json_decode($rbMig->body, true);
            Assert::same(1, count($rbData['rolledBack']), '1 migration rolled back');

            // Profiler captures full request details, params, context, redacted headers/body, and response
            \Lyn\Context::set('tenant', 'acme');
            $home = $devApp->handle('GET', '/?tab=billing&page=2', [
                'authorization' => 'Bearer secret-token',
                'x-custom' => 'hello',
            ]);
            Assert::same(200, $home->status, 'scaffolded Index page renders 200');
            $prof = $devApp->handle('GET', Studio::PREFIX . '/api/profiler');
            $profData = json_decode($prof->body, true);
            Assert::true(count($profData['entries']) >= 1, 'Profiler recorded request');
            $latest = $profData['entries'][0];
            Assert::same('billing', $latest['params']['query']['tab'] ?? null, 'Profiler captured query param');
            Assert::same('••••••••', $latest['headers']['authorization'] ?? null, 'Profiler redacted Authorization header');
            Assert::same('hello', $latest['headers']['x-custom'] ?? null, 'Profiler kept non-sensitive header');
            Assert::same('acme', $latest['context']['values']['tenant'] ?? null, 'Profiler captured Lyn Context');
            Assert::same('page', $latest['route']['kind'] ?? null, 'Profiler captured matched route kind');
            Assert::true(($latest['response']['size'] ?? 0) > 0, 'Profiler captured response size');
            \Lyn\Context::reset();

            // Diagnostics endpoint
            $diag = $devApp->handle('GET', Studio::PREFIX . '/api/diagnostics');
            Assert::same(200, $diag->status, 'Studio diagnostics 200');
            $diagData = json_decode($diag->body, true);
            Assert::same([], $diagData['problems'], 'Studio diagnostics reports 0 problems');

            // Route Middlewares Inspector (global stack + per-route matrix)
            $devApp->use(new \Lyn\Http\SecurityHeaders());
            $mwResp = $devApp->handle('GET', Studio::PREFIX . '/api/middlewares');
            Assert::same(200, $mwResp->status, 'Studio middlewares 200');
            $mwData = json_decode($mwResp->body, true);
            Assert::same(['Lyn\\Http\\SecurityHeaders'], $mwData['global'], 'global middleware listed');
            $protectedRoutes = array_values(array_filter($mwData['routes'], static fn (array $r): bool => $r['protected'] === true));
            Assert::true(count($protectedRoutes) >= 2, 'Dashboard page & sign_out RPC flagged as protected');

            // Account Impersonation via Studio API (with security checks)
            Db::table('users')->insert([
                'name' => 'Dev User',
                'email' => 'dev@example.com',
                'password' => Auth::hash('secret123'),
                'role' => 'admin',
            ]);
            $impList = $devApp->handle('GET', Studio::PREFIX . '/api/impersonation');
            Assert::same(200, $impList->status, 'Studio impersonation list 200');
            $impListData = json_decode($impList->body, true);
            Assert::same(1, count($impListData['accounts']), '1 account discoverable');
            Assert::same(false, array_key_exists('password', $impListData['accounts'][0]), 'password stripped from Studio accounts');

            // Rejects missing X-Lyn-Studio header
            $impNoHdr = $devApp->handle('POST', Studio::PREFIX . '/api/impersonation/start', [], json_encode(['email' => 'dev@example.com']));
            Assert::same(403, $impNoHdr->status, 'Impersonate rejects missing X-Lyn-Studio header');

            // Start impersonating
            $impStart = $devApp->handle('POST', Studio::PREFIX . '/api/impersonation/start', [
                'x-lyn-studio' => '1',
                'content-type' => 'application/json',
            ], json_encode(['email' => 'dev@example.com']));
            Assert::same(200, $impStart->status, 'Impersonate start 200');
            $impStartData = json_decode($impStart->body, true);
            Assert::true($impStartData['isImpersonating'], 'isImpersonating true');
            Assert::same('dev@example.com', $impStartData['currentUser']['email'] ?? null, 'impersonated user active');

            // Stop impersonating
            $impStop = $devApp->handle('POST', Studio::PREFIX . '/api/impersonation/stop', ['x-lyn-studio' => '1']);
            Assert::same(200, $impStop->status, 'Impersonate stop 200');
            $impStopData = json_decode($impStop->body, true);
            Assert::same(false, $impStopData['isImpersonating'], 'isImpersonating false after stop');
            Assert::same(null, $impStopData['currentUser'], 'restored to guest after stop');

            // Studio UI & Generator API (catalog, ui/add, ui/crud, ui/export, ui/install)
            $catResp = $devApp->handle('GET', Studio::PREFIX . '/api/ui/catalog');
            Assert::same(200, $catResp->status, 'Studio ui/catalog 200');
            $catData = json_decode($catResp->body, true);
            Assert::same(4, count($catData['catalog']), 'Studio exposes 4 UI kit components');

            $addResp = $devApp->handle('POST', Studio::PREFIX . '/api/ui/add', [
                'x-lyn-studio' => '1',
                'content-type' => 'application/json',
            ], json_encode(['name' => 'VirtualList']));
            Assert::same(200, $addResp->status, 'Studio ui/add 200');
            Assert::true(is_file($dir . '/ui/Components/VirtualList.lyn'), 'Studio added VirtualList.lyn');

            $crudResp = $devApp->handle('POST', Studio::PREFIX . '/api/ui/crud', [
                'x-lyn-studio' => '1',
                'content-type' => 'application/json',
            ], json_encode(['model' => 'Task', 'fields' => 'title:string,done:bool', 'virtual' => true]));
            Assert::same(200, $crudResp->status, 'Studio ui/crud 200');
            $crudData = json_decode($crudResp->body, true);
            Assert::same('/tasks', $crudData['route'] ?? null, 'Studio generated live /tasks route');

            $expResp = $devApp->handle('POST', Studio::PREFIX . '/api/ui/export', [
                'x-lyn-studio' => '1',
                'content-type' => 'application/json',
            ], json_encode(['file' => 'ui/Components/VirtualList.lyn', 'name' => 'ExportedList']));
            Assert::same(200, $expResp->status, 'Studio ui/export 200');
            $expData = json_decode($expResp->body, true);
            Assert::same('lyn-ui/v1', $expData['bundle']['schema'] ?? null, 'Studio exported lyn-ui/v1 bundle');

            // Starter presets: minimal, api, saas all compile with 0 problems
            foreach (['minimal', 'api', 'saas'] as $preset) {
                $pDir = sys_get_temp_dir() . '/lyn_preset_' . $preset . '_' . bin2hex(random_bytes(4));
                try {
                    $pFiles = AppScaffold::createApp($pDir, $preset);
                    Assert::true(in_array('lyn.json', $pFiles, true), "preset {$preset} creates lyn.json");
                    $pProj = Project::fromConfigFile($pDir . '/lyn.json');
                    Assert::same([], $pProj->check(), "preset {$preset} passes lyn check with 0 problems");
                } finally {
                    self::rmDir($pDir);
                }
            }
        } finally {
            self::rmDir($dir);
            Db::reset();
            Env::reset();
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
