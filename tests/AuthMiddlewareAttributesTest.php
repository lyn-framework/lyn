<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Closure;
use Lyn\Auth;
use Lyn\Auth\RateLimiter;
use Lyn\Auth\Session;
use Lyn\Db\Db;
use Lyn\Db\Schema;
use Lyn\Db\Table;
use Lyn\Http\App;
use Lyn\Http\Cors;
use Lyn\Http\Pipeline;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Http\SecurityHeaders;
use Lyn\Project;
use Lyn\RateLimit;
use Lyn\Runtime\RpcError;
use Lyn\Runtime\ServerRegistry;

final class AuthMiddlewareAttributesTest
{
    public function run(): void
    {
        Session::reset();
        Session::useMemory(true);
        Auth::reset();
        RateLimiter::reset();
        Db::reset();
        ServerRegistry::reset();

        // 1. Session, flash, CSRF
        Session::put('theme', 'dark');
        Assert::same('dark', Session::get('theme'), 'Session put/get');
        Session::flash('notice', 'Saved!');
        Assert::same('Saved!', Session::getFlash('notice'), 'flash reads once');
        Assert::same(null, Session::getFlash('notice'), 'flash cleared after read');
        $csrf = Session::csrfToken();
        Assert::true(Session::verifyCsrf($csrf), 'valid CSRF');
        Assert::same(false, Session::verifyCsrf('wrong-token'), 'invalid CSRF rejected');

        // 2. Auth: hashing, attempt, user, gates, signed tokens
        Db::connect('sqlite::memory:');
        Schema::create('users', static function (Table $t): void {
            $t->id();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('role')->default('member');
        });
        Db::table('users')->insert([
            'email' => 'admin@example.com',
            'password' => Auth::hash('correct-horse'),
            'role' => 'admin',
        ]);
        Auth::configure(table: 'users', secret: 'test-app-secret-key');
        Auth::defineGate('admin', static fn (array $u): bool => ($u['role'] ?? '') === 'admin');

        Assert::same(false, Auth::attempt(['email' => 'admin@example.com', 'password' => 'wrong']), 'wrong password fails');
        Assert::same(false, Auth::attempt(['email' => 'ghost@example.com', 'password' => 'correct-horse']), 'unknown user fails');
        Assert::true(Auth::attempt(['email' => 'admin@example.com', 'password' => 'correct-horse']), 'valid credentials succeed');
        Assert::true(Auth::check(), 'Auth::check true');
        $u = Auth::user();
        Assert::same('admin@example.com', $u['email'], 'Auth::user returns user');
        Assert::same(false, array_key_exists('password', $u), 'password stripped from Auth::user()');
        Assert::true(Auth::can('admin'), 'admin gate passes');

        // Signed tokens
        $tok = Auth::issueToken(['sub' => 1, 'scope' => 'api'], ttlSeconds: 60);
        $decoded = Auth::verifyToken($tok);
        Assert::same(1, $decoded['sub'] ?? null, 'valid token verified');
        Assert::same(null, Auth::verifyToken($tok . 'tampered'), 'tampered token rejected');

        Auth::logout();
        Assert::true(Auth::guest(), 'logout clears auth');

        // 3. RateLimiter
        Assert::true(RateLimiter::attempt('login:ip1', 2, 60, null, 1000), 'hit 1 allowed');
        Assert::true(RateLimiter::attempt('login:ip1', 2, 60, null, 1001), 'hit 2 allowed');
        Assert::same(false, RateLimiter::attempt('login:ip1', 2, 60, null, 1002), 'hit 3 blocked');
        Assert::same(58, RateLimiter::availableIn('login:ip1', 1002), 'availableIn accurate');
        Assert::true(RateLimiter::attempt('login:ip1', 2, 60, null, 1061), 'allowed after decay');

        // 4. Pipeline, SecurityHeaders, Cors
        $req = new Request('GET', '/hello', [], ['Origin' => 'https://app.test']);
        $resp = Pipeline::run($req, [
            new SecurityHeaders(),
            new Cors(allowedOrigins: ['https://app.test']),
        ], static fn (Request $r): Response => Response::text('ok'));
        Assert::same('nosniff', $resp->headers['X-Content-Type-Options'] ?? null, 'SecurityHeaders applied');
        Assert::same('https://app.test', $resp->headers['Access-Control-Allow-Origin'] ?? null, 'Cors header applied');

        // Baseline CSP always; HSTS only over HTTPS (PHP's HTTPS, or a trusted proxy's X-Forwarded-Proto)
        $ok = static fn (Request $r): Response => Response::text('ok');
        $server = $_SERVER;
        try {
            unset($_SERVER['HTTPS']);
            $_SERVER['REMOTE_ADDR'] = '203.0.113.5';
            $plain = Pipeline::run(new Request('GET', '/'), [new SecurityHeaders()], $ok);
            Assert::same("base-uri 'self'; object-src 'none'; frame-ancestors 'self'", $plain->headers['Content-Security-Policy'] ?? null);
            Assert::true(!isset($plain->headers['Strict-Transport-Security']), 'no HSTS over plain HTTP');
            $spoofed = Pipeline::run(new Request('GET', '/', [], ['X-Forwarded-Proto' => 'https']), [new SecurityHeaders()], $ok);
            Assert::true(!isset($spoofed->headers['Strict-Transport-Security']), 'X-Forwarded-Proto from anyone is ignored');

            $_SERVER['HTTPS'] = 'on';
            $tls = Pipeline::run(new Request('GET', '/'), [new SecurityHeaders()], $ok);
            Assert::same('max-age=31536000', $tls->headers['Strict-Transport-Security'] ?? null, 'HSTS over HTTPS');
            $_SERVER['HTTPS'] = 'off';
            Assert::true(!isset(Pipeline::run(new Request('GET', '/'), [new SecurityHeaders()], $ok)->headers['Strict-Transport-Security']), "HTTPS=off isn't HTTPS");

            unset($_SERVER['HTTPS']);
            Request::trustProxies(['10.0.0.0/8']);
            $_SERVER['REMOTE_ADDR'] = '10.0.0.2';
            $proxied = Pipeline::run(new Request('GET', '/', [], ['X-Forwarded-Proto' => 'https, http']), [new SecurityHeaders()], $ok);
            Assert::same('max-age=31536000', $proxied->headers['Strict-Transport-Security'] ?? null, "a trusted proxy's X-Forwarded-Proto");
            $_SERVER['REMOTE_ADDR'] = '203.0.113.5';
            Assert::true(!isset(Pipeline::run(new Request('GET', '/', [], ['X-Forwarded-Proto' => 'https']), [new SecurityHeaders()], $ok)->headers['Strict-Transport-Security']), 'but not from an untrusted address');

            // The app's own headers win, in any case; '' leaves a header out
            $own = Pipeline::run(new Request('GET', '/'), [new SecurityHeaders(['X-Frame-Options' => ''])],
                static fn (): Response => new Response(200, ['content-security-policy' => "default-src 'self'"], 'ok'));
            Assert::same("default-src 'self'", $own->headers['content-security-policy'] ?? null);
            Assert::true(!isset($own->headers['Content-Security-Policy']), 'not added twice in another case');
            Assert::true(!isset($own->headers['X-Frame-Options']), "'' leaves a default out");
        } finally {
            $_SERVER = $server;
            Request::resetTrustedProxies();
        }

        $preflight = Pipeline::run(
            new Request('OPTIONS', '/api', [], ['Origin' => 'https://app.test']),
            [new Cors(allowedOrigins: ['https://app.test'])],
            static fn (): Response => Response::text('never'),
        );
        Assert::same(204, $preflight->status, 'CORS preflight returns 204');

        // 5. #[Auth] and #[RateLimit] on Server Functions, Pages, and JSON Endpoints
        $dir = sys_get_temp_dir() . '/lyn_attr_app_' . bin2hex(random_bytes(4));
        mkdir($dir . '/ui/Pages', 0775, true);
        file_put_contents($dir . '/lyn.json', json_encode([
            'sources' => ['ui' => 'AttrApp\\Ui'],
            'cache' => '.lyn-cache',
            'pages' => 'ui/Pages',
        ]));
        file_put_contents($dir . '/ui/Pages/Secret.lyn', <<<'PHP'
<?php
namespace AttrApp\Ui\Pages;

use Lyn\Auth;
use Lyn\RateLimit;
use Lyn\Route;

#[Auth]
function Secret(): mixed
{
    return <p>Top Secret</p>;
}

#[Auth('admin')]
#[Route('/api/admin')]
function admin_api(): array
{
    return ['secret' => 42];
}

#[RateLimit(max: 1, decaySeconds: 60)]
#[Route('/api/limited')]
function limited_api(): array
{
    return ['ok' => true];
}
PHP);

        try {
            $app = App::fromConfig($dir . '/lyn.json')->use(new SecurityHeaders());

            // Guest hits #[Auth] page -> 302 redirect to /login
            $r1 = $app->handle('GET', '/secret');
            Assert::same(302, $r1->status, '#[Auth] page redirects guest');
            Assert::same('/login', $r1->headers['Location'] ?? null, 'redirects to /login');
            Assert::same('nosniff', $r1->headers['X-Content-Type-Options'] ?? null, 'global middleware ran');

            // Guest hits #[Auth('admin')] endpoint -> 401
            $r2 = $app->handle('GET', '/api/admin');
            Assert::same(401, $r2->status, '#[Auth] endpoint returns 401 for guest');

            // Signed in non-admin hits #[Auth('admin')] -> 403
            Auth::login(['id' => 99, 'email' => 'user@example.com', 'role' => 'member']);
            $r3 = $app->handle('GET', '/api/admin');
            Assert::same(403, $r3->status, '#[Auth(admin)] returns 403 for non-admin');

            // Signed in user hits #[Auth] page -> 200
            $r4 = $app->handle('GET', '/secret');
            Assert::same(200, $r4->status, 'signed in user accesses #[Auth] page');
            Assert::contains('Top Secret', $r4->body, 'page rendered');

            // Signed in admin hits #[Auth('admin')] -> 200
            Auth::login(['id' => 1, 'email' => 'admin@example.com', 'role' => 'admin']);
            $r5 = $app->handle('GET', '/api/admin');
            Assert::same(200, $r5->status, 'admin accesses #[Auth(admin)] endpoint');

            // #[RateLimit] endpoint -> 200 then 429
            $rl1 = $app->handle('GET', '/api/limited');
            Assert::same(200, $rl1->status, 'first rate-limited call allowed');
            $rl2 = $app->handle('GET', '/api/limited');
            Assert::same(429, $rl2->status, 'second rate-limited call returns 429');
            Assert::true(isset($rl2->headers['Retry-After']), 'Retry-After header set');
        } finally {
            self::rmDir($dir);
            Session::reset();
            Auth::reset();
            RateLimiter::reset();
            Db::reset();
            ServerRegistry::reset();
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
