<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Auth;
use Lyn\Auth\RateLimiter;
use Lyn\Auth\Session;
use Lyn\Cli\AppScaffold;
use Lyn\Config\Config;
use Lyn\Config\Env;
use Lyn\Context;
use Lyn\Dev\ErrorPage;
use Lyn\Http\Attributes;
use Lyn\Http\Cors;
use Lyn\Http\Pipeline;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Middleware;
use Lyn\Project;
use Lyn\RateLimit;
use Lyn\Runtime\RpcError;
use Lyn\Service;
use Lyn\Service\Mesh;
use Lyn\Service\ServiceAuth;
use Lyn\Validation\ValidationError;
use Lyn\Validation\Validator;
use ReflectionFunction;
use RuntimeException;

#[RateLimit(max: 1, decaySeconds: 60, key: 'cov_rpc_rl')]
#[Auth('admin')]
#[Middleware(FullStackCovPassMiddleware::class)]
function covRpcProtected(): string
{
    return 'ok';
}

#[Middleware(FullStackCovPlainRejectMiddleware::class)]
function covRpcPlainReject(): string
{
    return 'no';
}

#[Middleware(FullStackCovPassMiddleware::class)]
function covHttpWithMiddleware(): Response
{
    return Response::text('passed');
}

function covFuncMiddleware(Request $req, \Closure $next): Response
{
    $r = $next($req);
    return new Response($r->status, $r->headers + ['X-Func-Mw' => 'yes'], $r->body);
}

final class FullStackCovPassMiddleware
{
    public function __invoke(Request $req, \Closure $next): Response
    {
        $r = $next($req);
        return new Response($r->status, $r->headers + ['X-Class-Mw' => 'yes'], $r->body);
    }
}

final class FullStackCovPlainRejectMiddleware
{
    public function __invoke(Request $req, \Closure $next): Response
    {
        return Response::text('Denied plain', 403);
    }
}

final class FullStackCovNotCallable
{
}

final class FullStackCoverageTest
{
    public function run(): void
    {
        $this->testServiceAttribute();
        $this->testErrorPage();
        $this->testRequest();
        $this->testCors();
        $this->testPipeline();
        $this->testAttributes();
        $this->testValidationFull();
        $this->testConfigAndEnvFull();
        $this->testContextFull();
        $this->testRateLimiterFull();
        $this->testServiceAuthAndMeshFull();
    }

    private function testServiceAttribute(): void
    {
        $attr = new Service('billing');
        Assert::same('billing', $attr->name, 'Service attribute stores name');
    }

    private function testErrorPage(): void
    {
        $dir = sys_get_temp_dir() . '/lyn_errpage_' . bin2hex(random_bytes(4));
        try {
            AppScaffold::createApp($dir, 'minimal');
            $project = Project::fromConfigFile($dir . '/lyn.json');

            // 1. JSON error response when request expectsJson()
            $jsonReq = new Request('GET', '/api/fail', [], ['Accept' => 'application/json']);
            $ex = new RuntimeException('Boom JSON');
            $jsonResp = ErrorPage::render($ex, $project, $jsonReq);
            Assert::same(500, $jsonResp->status, 'ErrorPage JSON 500');
            $data = json_decode($jsonResp->body, true);
            Assert::same('Boom JSON', $data['error'] ?? null);
            Assert::same(RuntimeException::class, $data['exception'] ?? null);

            // 2. HTML error page with redacted headers & SQL queries
            $htmlReq = new Request('GET', '/dashboard?x=1', ['x' => '1'], [
                'Cookie' => 'secret_cookie=1',
                'Authorization' => 'Bearer secret_token',
                'X-CSRF-Token' => 'secret_csrf',
                'User-Agent' => 'LynTest/1.0',
            ]);
            $queries = [[
                'connection' => 'default',
                'sql' => 'SELECT * FROM users WHERE id = ?',
                'bindings' => [1],
                'durationMs' => 0.42,
                'rows' => 1,
                'time' => microtime(true),
            ]];
            $htmlResp = ErrorPage::render($ex, $project, $htmlReq, $queries);
            Assert::same(500, $htmlResp->status, 'ErrorPage HTML 500');
            Assert::contains('Boom JSON', $htmlResp->body);
            Assert::contains('SELECT * FROM users', $htmlResp->body);
            Assert::contains('••••••••', $htmlResp->body, 'sensitive headers redacted');
            Assert::notContains('secret_cookie', $htmlResp->body);
            Assert::notContains('secret_token', $htmlResp->body);

            // 3. HTML error page with 0 SQL queries + unavailable source file snippet
            $htmlNoSql = ErrorPage::render($ex, $project, new Request('GET', '/'), []);
            Assert::contains('No SQL queries executed.', $htmlNoSql->body);
            $snippetMethod = new \ReflectionMethod(ErrorPage::class, 'codeSnippet');
            Assert::contains('Source file unavailable', (string) $snippetMethod->invoke(null, '/nonexistent/file.php', 1, 4));
        } finally {
            self::rmDir($dir);
        }
    }

    private function testRequest(): void
    {
        // fromGlobals with HTTP_ headers, CONTENT_TYPE, CONTENT_LENGTH, non-string $_SERVER entry, $_COOKIE
        $origServer = $_SERVER;
        $origCookie = $_COOKIE;
        try {
            $_SERVER = [
                'REQUEST_METHOD' => 'POST',
                'REQUEST_URI' => '/items?page=2',
                'HTTP_X_CUSTOM_HEADER' => 'abc',
                'HTTP_AUTHORIZATION' => 'Bearer tok123',
                'CONTENT_TYPE' => 'application/json',
                'CONTENT_LENGTH' => '0',
                'NON_STRING' => ['ignored'],
                'REMOTE_ADDR' => '10.0.0.5',
            ];
            $_COOKIE = ['sid' => 'c1', 'bad' => ['arr']];
            $req = Request::fromGlobals();
            Assert::same('POST', $req->method);
            Assert::same('/items', $req->path);
            Assert::same('2', $req->query['page'] ?? null);
            Assert::same('abc', $req->header('X-Custom-Header'));
            Assert::same('application/json', $req->header('content-type'));
            Assert::same('0', $req->header('content-length'));
            Assert::same('tok123', $req->bearerToken());
            Assert::true($req->expectsJson());
            Assert::same('c1', $req->cookies['sid'] ?? null);
            Assert::same('10.0.0.5', $req->ip);
            Assert::same(null, $req->json(), 'empty body returns null');
        } finally {
            $_SERVER = $origServer;
            $_COOKIE = $origCookie;
        }

        // bearerToken null, invalid JSON, non-array JSON, attributes
        $r2 = new Request('GET', '/', [], [], '{bad json');
        Assert::same(null, $r2->bearerToken());
        Assert::throws(static fn () => $r2->json(), 'Invalid JSON in request body', 'invalid JSON is a 400, not null');
        $r3 = new Request('POST', '/', [], [], '"scalar"');
        Assert::same(null, $r3->json(), 'scalar JSON returns null');
        $r4 = $r2->withAttribute('role', 'admin');
        Assert::same('admin', $r4->attribute('role'));
        Assert::same('fallback', $r4->attribute('missing', 'fallback'));
    }

    private function testCors(): void
    {
        // Wildcard * without credentials
        $wild = new Cors(['*']);
        $reqNoOrigin = new Request('GET', '/api');
        $resNoOrigin = $wild($reqNoOrigin, static fn (): Response => Response::text('ok'));
        Assert::same(null, $resNoOrigin->headers['Access-Control-Allow-Origin'] ?? null);

        $reqOrigin = new Request('GET', '/api', [], ['Origin' => 'https://example.com']);
        $resWild = $wild($reqOrigin, static fn (): Response => Response::text('ok'));
        Assert::same('*', $resWild->headers['Access-Control-Allow-Origin'] ?? null);

        // Explicit origin + allowCredentials=true + rejected origin preflight
        $cred = new Cors(['https://app.example.com'], allowCredentials: true);
        $resCred = $cred(new Request('GET', '/api', [], ['Origin' => 'https://app.example.com']), static fn (): Response => Response::text('ok'));
        Assert::same('https://app.example.com', $resCred->headers['Access-Control-Allow-Origin'] ?? null);
        Assert::same('true', $resCred->headers['Access-Control-Allow-Credentials'] ?? null);
        Assert::same('Origin', $resCred->headers['Vary'] ?? null);

        $resPreReject = $cred(new Request('OPTIONS', '/api', [], ['Origin' => 'https://evil.example']), static fn (): Response => Response::text('ok'));
        Assert::same(204, $resPreReject->status);
        Assert::same(null, $resPreReject->headers['Access-Control-Allow-Origin'] ?? null);
    }

    private function testPipeline(): void
    {
        // Named function middleware
        $r = Pipeline::run(new Request('GET', '/'), ['Lyn\\Tests\\covFuncMiddleware'], static fn (): Response => Response::text('hi'));
        Assert::same('yes', $r->headers['X-Func-Mw'] ?? null);

        // Non-callable class throws
        $threwNotCallable = false;
        try {
            Pipeline::run(new Request('GET', '/'), [FullStackCovNotCallable::class], static fn (): Response => Response::text('hi'));
        } catch (RuntimeException) {
            $threwNotCallable = true;
        }
        Assert::true($threwNotCallable, 'non-callable middleware class throws');

        // Missing middleware string throws
        $threwMissing = false;
        try {
            Pipeline::run(new Request('GET', '/'), ['NonExistentMiddlewareClassOrFunc'], static fn (): Response => Response::text('hi'));
        } catch (RuntimeException) {
            $threwMissing = true;
        }
        Assert::true($threwMissing, 'missing middleware throws');
    }

    private function testAttributes(): void
    {
        Auth::reset();
        Session::reset();
        Session::useMemory(true);
        RateLimiter::reset();

        // describe() for non-existent function & with #[Middleware]
        Assert::same([], Attributes::describe('nonexistent_func_xyz'));
        $badges = Attributes::describe('Lyn\\Tests\\covRpcProtected');
        Assert::true(in_array('#[Auth(\'admin\')]', $badges, true));
        Assert::true(in_array('#[RateLimit(1/60s)]', $badges, true));
        Assert::true(in_array('#[Middleware(FullStackCovPassMiddleware)]', $badges, true));

        // enforceForRpc: passes when authenticated admin, then 429 on 2nd call
        Auth::defineGate('admin', static fn (array $u): bool => ($u['role'] ?? '') === 'admin');
        Auth::login(['id' => 1, 'role' => 'admin']);
        $ref = new ReflectionFunction('Lyn\\Tests\\covRpcProtected');
        Attributes::enforceForRpc($ref, '127.0.0.1');

        $hit429 = false;
        try {
            Attributes::enforceForRpc($ref, '127.0.0.1');
        } catch (RpcError $e) {
            $hit429 = $e->status === 429;
        }
        Assert::true($hit429, 'enforceForRpc throws 429 when rate limited');

        // enforceForRpc plain text middleware rejection
        $hit403 = false;
        try {
            Attributes::enforceForRpc(new ReflectionFunction('Lyn\\Tests\\covRpcPlainReject'), '127.0.0.1');
        } catch (RpcError $e) {
            $hit403 = $e->status === 403 && $e->getMessage() === 'Denied plain';
        }
        Assert::true($hit403, 'enforceForRpc propagates plain text middleware error');

        // wrapHttp with #[Middleware]
        $resp = Attributes::wrapHttp(
            new ReflectionFunction('Lyn\\Tests\\covHttpWithMiddleware'),
            new Request('GET', '/test'),
            static fn (): Response => Response::text('ok'),
        );
        Assert::same('yes', $resp->headers['X-Class-Mw'] ?? null);

        Auth::reset();
        RateLimiter::reset();
    }

    private function testValidationFull(): void
    {
        // ValidationError empty errors & firstByField()
        $veEmpty = new ValidationError([]);
        Assert::same('The given data was invalid.', $veEmpty->getMessage());
        $ve = new ValidationError(['email' => ['Invalid email', 'Second'], 'name' => ['Too short']]);
        Assert::same(['email' => 'Invalid email', 'name' => 'Too short'], $ve->firstByField());

        // Wildcard on empty array, optional/missing field skip, custom closure rules (fail(), string return, false return)
        $res = Validator::validate([
            'tags' => [],
            'num' => '12.5',
            'arr' => [1, 2],
            'site' => 'https://lynphp.com',
            'uuid' => '550e8400-e29b-41d4-a716-446655440000',
            'ip' => '127.0.0.1',
            'alpha' => 'Hello',
            'alnum' => 'Hello123',
            'slug' => 'my-post-1',
            'date' => '2026-12-11',
            'role' => 'admin',
            'other' => 'diff',
            'a' => 'sameval',
            'b' => 'sameval',
        ], [
            'tags.*' => 'string',
            'optional_missing' => 'string|min:3',
            'num' => 'sometimes|nullable|numeric|min:1|max:20',
            'arr' => 'array|min:1|max:5',
            'site' => 'url',
            'uuid' => 'uuid',
            'ip' => 'ip',
            'alpha' => 'alpha',
            'alnum' => 'alpha_num',
            'slug' => 'slug',
            'date' => 'date',
            'role' => 'in:admin,user|not_in:banned,guest',
            'a' => 'same:b|different:other',
        ]);
        Assert::same('https://lynphp.com', $res['site']);

        // Failure paths for every rule + closure rules + non-string/int/array min/max + between error
        [$_, $errs] = Validator::check([
            'c1' => 'x',
            'c2' => 'x',
            'c3' => 'x',
            'num' => 'nope',
            'arr' => 'not-array',
            'site' => 'ftp://bad',
            'uuid' => 'not-uuid',
            'ip' => '999.999.999.999',
            'alpha' => '123',
            'alnum' => 'a-b',
            'slug' => 'Bad Slug!',
            'date' => 'not-a-date-xyz',
            'role' => 'guest',
            'not_in_f' => 'banned',
            'a' => 'x',
            'b' => 'y',
            'same_diff' => 'x',
            'obj_min' => new \stdClass(),
            'obj_max' => new \stdClass(),
            'arr_min' => [],
            'arr_max' => [1, 2, 3],
            'btw' => 100,
        ], [
            'req_missing' => 'required|min:3',
            'c1' => [static function (string $f, mixed $v, \Closure $fail): void { $fail('via fail'); }],
            'c2' => [static fn (): string => 'via string'],
            'c3' => [static fn (): bool => false],
            'num' => 'numeric',
            'arr' => 'array',
            'site' => 'url',
            'uuid' => 'uuid',
            'ip' => 'ip',
            'alpha' => 'alpha',
            'alnum' => 'alpha_num',
            'slug' => 'slug',
            'date' => 'date',
            'role' => 'in:admin,member',
            'not_in_f' => 'not_in:banned',
            'a' => 'same:b',
            'same_diff' => 'different:a',
            'obj_min' => 'min:2',
            'obj_max' => 'max:2',
            'arr_min' => 'min:2',
            'arr_max' => 'max:2',
            'btw' => 'between:1,10',
        ]);
        Assert::same('via fail', $errs['c1'][0] ?? null);
        Assert::same('via string', $errs['c2'][0] ?? null);
        Assert::contains('invalid', $errs['c3'][0] ?? '');
        Assert::true(isset($errs['req_missing'], $errs['num'], $errs['arr'], $errs['site'], $errs['uuid'], $errs['ip'], $errs['alpha'], $errs['alnum'], $errs['slug'], $errs['date'], $errs['role'], $errs['not_in_f'], $errs['a'], $errs['same_diff'], $errs['obj_min'], $errs['obj_max'], $errs['arr_min'], $errs['arr_max'], $errs['btw']));

        // Invalid between param count throws
        $badBtw = false;
        try {
            Validator::check(['x' => 5], ['x' => 'between:1']);
        } catch (\InvalidArgumentException) {
            $badBtw = true;
        }
        Assert::true($badBtw, 'between with 1 param throws');
    }

    private function testConfigAndEnvFull(): void
    {
        Config::reset();
        Env::reset();

        $dir = sys_get_temp_dir() . '/lyn_cfg_' . bin2hex(random_bytes(4));
        mkdir($dir, 0775, true);
        try {
            $phpFile = $dir . '/app.php';
            file_put_contents($phpFile, "<?php return ['name' => 'Lyn', 'debug' => true];");
            Config::load($phpFile);
            Assert::same('Lyn', Config::get('name'));
            Config::load($phpFile, 'custom');
            Assert::same('Lyn', Config::get('custom.name'));
            Assert::true(isset(Config::all()['custom']));

            $envFile = $dir . '/.env';
            file_put_contents($envFile, "EMPTY_VAL=(empty)\nESCAPED=\"a\\nb\\rc\\td\\\\e\\\$f\"\nAPI_SECRET=\n");
            Env::load($envFile, true);
            Assert::same('', Env::get('EMPTY_VAL'));
            Assert::same("a\nb\rc\td\\e\$f", Env::get('ESCAPED'));
            Assert::same('(empty)', Env::masked()['API_SECRET'] ?? null);
            Env::set('MANUAL_KEY', 'val1');
            Assert::true(Env::has('MANUAL_KEY'));
            Assert::same('val1', Env::require('MANUAL_KEY'));
            Assert::same('val1', Env::all()['MANUAL_KEY'] ?? null);

            // $_ENV and $_SERVER fallback in Env::raw()
            $_ENV['LYN_COV_ENV'] = 'from_env';
            $_SERVER['LYN_COV_SRV'] = 'from_srv';
            Assert::same('from_env', Env::get('LYN_COV_ENV'));
            Assert::same('from_srv', Env::get('LYN_COV_SRV'));
            unset($_ENV['LYN_COV_ENV'], $_SERVER['LYN_COV_SRV']);

            // Missing file returns gracefully
            Env::load($dir . '/nonexistent.env');
        } finally {
            self::rmDir($dir);
            Config::reset();
            Env::reset();
        }
    }

    private function testContextFull(): void
    {
        Context::reset();
        try {
            // set() with policies, canAccess() all branches, isReadonly(), get() default & strict throw
            Context::set('plain', 'v1');
            Assert::true(Context::canAccess('plain', 'App\\Ui\\Any', true));
            Assert::same('fallback', Context::get('missing', 'fallback'));

            Context::set(
                'guarded',
                42,
                guard: static fn (?string $comp): bool => $comp === 'App\\Ui\\Admin',
                allow: ['App\\Ui\\Admin*'],
                readonly: true,
                serverOnly: true,
            );
            Assert::true(Context::isReadonly('guarded'));
            Assert::same(false, Context::canAccess('guarded', 'App\\Ui\\Admin', true), 'serverOnly blocks browser');
            Assert::same(false, Context::canAccess('guarded', 'App\\Ui\\Public', false), 'allow blocks non-matching');
            Assert::same(false, Context::canAccess('guarded', 'App\\Ui\\AdminSub', false), 'guard blocks non-exact');
            Assert::true(Context::canAccess('guarded', 'App\\Ui\\Admin', false));
            Assert::same(42, Context::get('guarded', null, 'App\\Ui\\Admin'));

            Context::set('zeroArgGuard', 'ok', guard: static fn (): bool => true);
            Assert::true(Context::canAccess('zeroArgGuard', null, false));

            Context::strict(true);
            $strictThrew = false;
            try {
                Context::get('plian'); // typo of 'plain'
            } catch (RpcError $e) {
                $strictThrew = str_contains($e->getMessage(), 'plain');
            }
            Assert::true($strictThrew, 'strict mode throws with suggestion');
        } finally {
            Context::strict(false);
            Context::reset();
        }
    }

    private function testRateLimiterFull(): void
    {
        RateLimiter::reset();
        $dir = sys_get_temp_dir() . '/lyn_rl_' . bin2hex(random_bytes(4));
        try {
            // Memory callback branch
            $ran = 0;
            Assert::true(RateLimiter::attempt('mem_cb', 2, 60, static function () use (&$ran): void { $ran++; }));
            Assert::same(1, $ran);

            // File-backed storage: attempt with callback, read valid, read expired, read corrupt, hit, remaining, availableIn
            RateLimiter::useDirectory($dir);
            Assert::true(RateLimiter::attempt('file_cb', 2, 60, static function () use (&$ran): void { $ran++; }));
            Assert::same(2, $ran);
            Assert::same(1, RateLimiter::remaining('file_cb', 2));
            Assert::true(RateLimiter::availableIn('file_cb') > 0);
            Assert::same(2, RateLimiter::remaining('never_hit', 2));

            // Expired & corrupt bucket files handled gracefully
            $ref = new \ReflectionMethod(RateLimiter::class, 'bucketFile');
            $expiredFile = (string) $ref->invoke(null, 'exp_key');
            file_put_contents($expiredFile, json_encode(['hits' => 5, 'resetAt' => time() - 10]));
            Assert::same(5, RateLimiter::remaining('exp_key', 5), 'expired bucket cleaned up');

            $corruptFile = (string) $ref->invoke(null, 'bad_key');
            file_put_contents($corruptFile, 'not-json');
            Assert::same(5, RateLimiter::remaining('bad_key', 5), 'corrupt bucket treated as empty');
        } finally {
            RateLimiter::reset();
            self::rmDir($dir);
        }
    }

    private function testServiceAuthAndMeshFull(): void
    {
        Mesh::reset();
        Env::reset();
        try {
            $secret = 'svc-secret-key-123456';
            $tok = ServiceAuth::issue(Mesh::selfName(), '', secret: $secret, caller: 'gateway');
            $userTok = Auth::issueToken(['sub' => 1], 60, $secret); // not a service token

            // ServiceAuth::verify() all paths
            Assert::same(null, ServiceAuth::verify(new Request('POST', '/rpc'), $secret), 'missing bearer');
            Assert::same(null, ServiceAuth::verify(new Request('POST', '/rpc', [], ['Authorization' => 'Bearer ' . $tok]), ''), 'missing secret');
            Assert::same(null, ServiceAuth::verify(new Request('POST', '/rpc', [], ['Authorization' => 'Bearer ' . $userTok]), $secret), 'non-service token');
            Assert::same(null, ServiceAuth::verify(new Request('POST', '/rpc', [], ['Authorization' => 'Bearer ' . $tok]), $secret, ['billing']), 'disallowed service');
            $verified = ServiceAuth::verify(new Request('POST', '/rpc', [], ['Authorization' => 'Bearer ' . $tok]), $secret, ['gateway']);
            Assert::same('gateway', $verified['svc'] ?? null);

            // ServiceAuth::requireService() missing secret & invalid token
            $threw500 = false;
            try {
                ServiceAuth::requireService(new Request('POST', '/rpc', [], ['Authorization' => 'Bearer ' . $tok]), '');
            } catch (RpcError $e) {
                $threw500 = $e->status === 500;
            }
            Assert::true($threw500, 'missing secret throws 500');

            $threw401 = false;
            try {
                ServiceAuth::requireService(new Request('POST', '/rpc', [], ['Authorization' => 'Bearer invalid.tok']), $secret);
            } catch (RpcError $e) {
                $threw401 = $e->status === 401;
            }
            Assert::true($threw401, 'invalid token throws 401');

            // Mesh retry + error propagation
            $calls = 0;
            Mesh::register('billing', 'http://127.0.0.1:9999/_lyn/rpc', prefixes: ['Billing\\'], secret: $secret, retries: 1);
            Mesh::setTransport(static function () use (&$calls): array {
                $calls++;
                if ($calls === 1) {
                    throw new RuntimeException('transient reset');
                }
                return ['status' => 500, 'body' => 'plain failure'];
            });
            $threw500Mesh = false;
            try {
                Mesh::call('billing', 'Billing\\charge', [100]);
            } catch (RpcError $e) {
                $threw500Mesh = $e->status === 500 && str_contains($e->getMessage(), 'HTTP 500');
            }
            Assert::true($threw500Mesh, 'Mesh retries transient failure and wraps non-JSON HTTP error');
            Assert::same(2, $calls, 'Mesh retried once');
        } finally {
            Mesh::reset();
            Env::reset();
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
