<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Auth;
use Lyn\Auth\Session;
use Lyn\Http\Pipeline;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Runtime\RpcError;
use Lyn\Runtime\ServerRegistry;
use Lyn\Service\Mesh;
use Lyn\Service\ServiceAuth;

final class MicroserviceMeshTest
{
    public function run(): void
    {
        Auth::reset();
        Session::reset();
        Session::useMemory(true);
        Mesh::reset();
        ServerRegistry::reset();

        $userSecret = 'user-app-secret-key';
        $svcSecret = 'internal-service-mesh-secret';

        // 1. Stateless HMAC token auth (cookie + Bearer header)
        Auth::useStatelessToken('lyn_token', $userSecret);
        $userToken = Auth::issueToken(['id' => 7, 'email' => 'alice@acme.test', 'role' => 'admin'], 300, $userSecret, type: Auth::TOKEN_ACCESS);

        $_COOKIE['lyn_token'] = $userToken;
        Auth::clearCache();
        Assert::same('alice@acme.test', Auth::user()['email'] ?? null, 'stateless cookie auth works');
        unset($_COOKIE['lyn_token']);

        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $userToken;
        Auth::clearCache();
        Assert::same('admin', Auth::user()['role'] ?? null, 'stateless Bearer auth works');
        unset($_SERVER['HTTP_AUTHORIZATION']);
        Auth::clearCache();
        Assert::same(null, Auth::user(), 'guest when no cookie/Bearer');

        // 2. ServiceAuth middleware: rejects missing/wrong secret (401), untrusted caller (403), propagates user
        Auth::defineGate('admin', static fn (array $u): bool => ($u['role'] ?? '') === 'admin');
        $mw = new ServiceAuth(secret: $svcSecret, allowedServices: ['gateway'], audience: 'billing');

        $noTok = Pipeline::run(new Request('POST', '/_lyn/rpc'), [$mw], static fn (): Response => Response::text('ok'));
        Assert::same(401, $noTok->status, 'ServiceAuth rejects missing token with 401');

        $badCallerTok = ServiceAuth::issue('billing', '', secret: $svcSecret, caller: 'rogue-svc');
        $badCaller = Pipeline::run(
            new Request('POST', '/_lyn/rpc', [], ['Authorization' => 'Bearer ' . $badCallerTok]),
            [$mw],
            static fn (): Response => Response::text('ok'),
        );
        Assert::same(403, $badCaller->status, 'ServiceAuth rejects untrusted service with 403');

        $goodTok = ServiceAuth::issue(
            'billing',
            '',
            ['id' => 7, 'email' => 'alice@acme.test', 'role' => 'admin', 'password' => 'should-strip'],
            $svcSecret,
            'gateway',
        );
        $sawAdmin = false;
        $sawService = null;
        $hasPassword = true;
        $okResp = Pipeline::run(
            new Request('POST', '/_lyn/rpc', [], ['Authorization' => 'Bearer ' . $goodTok]),
            [$mw],
            static function (Request $req) use (&$sawAdmin, &$sawService, &$hasPassword): Response {
                $sawService = $req->attribute('service');
                $sawAdmin = Auth::can('admin');
                $hasPassword = array_key_exists('password', (array) Auth::user());
                return Response::json(['ok' => true]);
            },
        );
        Assert::same(200, $okResp->status, 'ServiceAuth allows trusted gateway token');
        Assert::same('gateway', $sawService, 'service attribute set on Request');
        Assert::true($sawAdmin, 'propagated user unlocks Auth::can(admin)');
        Assert::same(false, $hasPassword, 'password stripped from propagated user');
        Assert::same(null, Auth::user(), 'propagated user cleared after request finishes');

        // 3. Mesh::call() retries transient 503 and propagates remote 422 validation errors
        Mesh::identify('gateway');
        Mesh::register('billing', 'http://billing.internal/_lyn/rpc', secret: $svcSecret, prefixes: ['Billing\\'], retries: 2);

        $calls = 0;
        Mesh::setTransport(static function (string $url, array $headers, string $body) use (&$calls, $mw): array {
            $calls++;
            // Simulate transient 503 on first attempt
            if ($calls === 1) {
                return ['status' => 503, 'body' => '{"ok":false,"error":"Service Unavailable"}'];
            }
            // Verify ServiceAuth on the receiving billing microservice!
            $req = new Request('POST', '/_lyn/rpc', [], $headers, $body);
            $resp = Pipeline::run($req, [$mw], static function (Request $r): Response {
                $payload = $r->json() ?? [];
                if (($payload['fn'] ?? '') === 'Billing\\charge') {
                    [$orderId, $amount] = $payload['args'];
                    if ($amount <= 0) {
                        return Response::json(['ok' => false, 'error' => 'Amount must be positive', 'data' => ['errors' => ['amount' => ['Must be > 0']]]], 422);
                    }
                    return Response::json([
                        'ok' => true,
                        'result' => [
                            'charged' => true,
                            'orderId' => $orderId,
                            'amount' => $amount,
                            'caller' => $r->attribute('service'),
                            'actor' => Auth::user()['email'] ?? null,
                        ],
                    ]);
                }
                return Response::json(['ok' => false, 'error' => 'Not Found'], 404);
            });
            return ['status' => $resp->status, 'body' => $resp->body];
        });

        // Transparent forwarding through ServerRegistry::dispatch() with propagated user!
        $_COOKIE['lyn_token'] = $userToken;
        Auth::clearCache();
        try {
            $rpcResp = ServerRegistry::dispatch(json_encode(['fn' => 'Billing\\charge', 'args' => [42, 99.5]]));
            Assert::same(200, $rpcResp['status'], 'Gateway transparently forwarded Billing\\charge after 503 retry');
            Assert::same(2, $calls, 'Mesh retried once after transient 503');
            Assert::same(true, $rpcResp['body']['result']['charged'] ?? false, 'remote result returned');
            Assert::same('gateway', $rpcResp['body']['result']['caller'] ?? null, 'caller service verified');
            Assert::same('alice@acme.test', $rpcResp['body']['result']['actor'] ?? null, 'user identity propagated end-to-end');

            // Remote 422 validation error preserved verbatim
            $errResp = ServerRegistry::dispatch(json_encode(['fn' => 'Billing\\charge', 'args' => [42, -5]]));
            Assert::same(422, $errResp['status'], 'remote 422 preserved');
            Assert::true(isset($errResp['body']['data']['errors']['amount']), 'remote field errors preserved');

            // Studio service list never exposes secrets
            $svcs = Mesh::services();
            Assert::same(1, count($svcs), '1 service registered');
            Assert::true($svcs[0]['signed'], 'service marked HMAC signed');
            Assert::same(false, array_key_exists('secret', $svcs[0]), 'secret never exposed in Mesh::services()');

            // 6. Multi-replica round-robin load balancing + automatic failover
            Mesh::reset();
            $hits = [];
            Mesh::register('billing', ['http://127.0.0.1:8101/_lyn/rpc', 'http://127.0.0.1:8102/_lyn/rpc'], secret: 'k', retries: 1);
            Mesh::setTransport(static function (string $url) use (&$hits): array {
                $hits[] = $url;
                if ($url === 'http://127.0.0.1:8101/_lyn/rpc' && count($hits) === 3) {
                    return ['status' => 503, 'body' => 'overloaded'];
                }
                return ['status' => 200, 'body' => json_encode(['ok' => true, 'result' => $url])];
            });
            Assert::same('http://127.0.0.1:8101/_lyn/rpc', Mesh::call('billing', 'Billing\\charge', [1]));
            Assert::same('http://127.0.0.1:8102/_lyn/rpc', Mesh::call('billing', 'Billing\\charge', [2]));
            // Third call starts on :8101 (503) and automatically fails over to :8102!
            Assert::same('http://127.0.0.1:8102/_lyn/rpc', Mesh::call('billing', 'Billing\\charge', [3]));
            Assert::same(4, count($hits), 'round-robin + failover hit 4 total attempts');

            // 7. parseSplitMap() supports both JSON and compact syntax
            $parsedJson = Mesh::parseSplitMap('{"billing":["http://127.0.0.1:8081/_lyn/rpc","http://127.0.0.1:8082/_lyn/rpc"],"reports":"http://127.0.0.1:8083/_lyn/rpc"}');
            Assert::same(2, count($parsedJson['billing'] ?? []));
            Assert::same(['http://127.0.0.1:8083/_lyn/rpc'], $parsedJson['reports'] ?? []);
            $parsedCompact = Mesh::parseSplitMap('billing=http://127.0.0.1:8081/_lyn/rpc,http://127.0.0.1:8082/_lyn/rpc;reports=http://127.0.0.1:8083/_lyn/rpc');
            Assert::same($parsedJson, $parsedCompact, 'JSON and compact split maps parse identically');

            // 8. Shared-repo --split offloading + isolated worker enforcement + discoverServices + split:plan
            $dir = sys_get_temp_dir() . '/lyn_split_' . bin2hex(random_bytes(4));
            mkdir($dir . '/ui/Pages', 0775, true);
            try {
                file_put_contents($dir . '/lyn.json', json_encode([
                    'sources' => ['ui'],
                    'pages' => 'ui/Pages',
                    'cache' => '.lyn-cache',
                ], JSON_PRETTY_PRINT));
                file_put_contents($dir . '/ui/Pages/Index.lyn', <<<'LYN'
<?php

namespace SplitApp\Pages;

use Lyn\Service;

#[Service('billing')]
function heavy_bill(int $amount): array
{
    return ['charged' => $amount, 'node' => \Lyn\Service\Mesh::selfName()];
}

function local_ping(): string
{
    return 'local:' . \Lyn\Service\Mesh::selfName();
}

function Index(): mixed
{
    $out = state('');
    return (
        <div>
            <button onClick={() => $out = json_encode(heavy_bill(50))}>Bill</button>
            <button onClick={() => $out = local_ping()}>Ping</button>
            <p>{$out}</p>
        </div>
    );
}
LYN);

                $project = \Lyn\Project::fromConfigFile($dir . '/lyn.json');
                Assert::same([], $project->check(), 'split app compiles cleanly');
                $discovered = Mesh::discoverServices($project);
                Assert::same(['SplitApp\\Pages\\heavy_bill'], $discovered['billing'] ?? [], 'discoverServices finds #[Service("billing")]');

                // CLI `lyn split:plan` prints worker command and LYN_SPLIT_SERVICES
                $cli = new \Lyn\Cli\Application();
                ob_start();
                $rc = $cli->run(['lyn', 'split:plan', $dir, '--replicas', '2', '--port', '9000']);
                $planOut = (string) ob_get_clean();
                Assert::same(0, $rc, 'split:plan exits 0');
                Assert::contains('--service=billing --port=9001', $planOut);
                Assert::contains('--service=billing --port=9002', $planOut);
                Assert::contains('LYN_SPLIT_SERVICES=', $planOut);

                // Primary gateway (LYN_SERVICE=gateway + LYN_SPLIT_SERVICES) offloads heavy_bill EVEN THOUGH it exists locally!
                Mesh::reset();
                putenv('LYN_SERVICE=gateway');
                putenv('LYN_SPLIT_SERVICES={"billing":["http://127.0.0.1:9001/_lyn/rpc"]}');
                putenv('INTERNAL_SERVICE_KEY=split-test-key');
                Mesh::bootFromEnv();
                $forwardedTo = null;
                Mesh::setTransport(static function (string $url, array $headers, string $body) use (&$forwardedTo): array {
                    $forwardedTo = $url;
                    return ['status' => 200, 'body' => json_encode(['ok' => true, 'result' => ['charged' => 50, 'node' => 'billing']])];
                });

                $rpcHdrs = ['x-lyn-rpc' => '1', 'content-type' => 'application/json'];
                $gwResp = ServerRegistry::handle(new \Lyn\Runtime\RpcRequest('POST', $rpcHdrs, json_encode(['fn' => 'SplitApp\\Pages\\heavy_bill', 'args' => [50]])));
                Assert::same(200, $gwResp['status'], 'gateway offloaded heavy_bill');
                Assert::same('http://127.0.0.1:9001/_lyn/rpc', $forwardedTo, 'gateway forwarded to billing replica');
                Assert::same('billing', $gwResp['body']['result']['node'] ?? null);

                // Isolated billing worker (LYN_SERVICE=billing + INTERNAL_SERVICE_KEY) rejects unsigned requests (401),
                // accepts valid signed gateway Bearer token (200), and rejects non-billing function (403)
                Mesh::reset();
                putenv('LYN_SERVICE=billing');
                putenv('LYN_SPLIT_SERVICES=');
                Mesh::bootFromEnv();
                Assert::same(true, Mesh::isIsolatedService());

                $wUnauth = ServerRegistry::handle(new \Lyn\Runtime\RpcRequest('POST', $rpcHdrs, json_encode(['fn' => 'SplitApp\\Pages\\heavy_bill', 'args' => [75]])));
                Assert::same(401, $wUnauth['status'], 'isolated worker rejects unsigned direct RPC with 401');

                $okBody = json_encode(['fn' => 'SplitApp\\Pages\\heavy_bill', 'args' => [75]]);
                $svcToken = ServiceAuth::issue('billing', $okBody, ['id' => 9, 'role' => 'admin'], 'split-test-key', 'gateway');
                $signedHdrs = $rpcHdrs + ['authorization' => 'Bearer ' . $svcToken];

                $wOk = ServerRegistry::handle(new \Lyn\Runtime\RpcRequest('POST', $signedHdrs, $okBody));
                Assert::same(200, $wOk['status'], 'billing worker runs heavy_bill with valid service token');
                Assert::same('billing', $wOk['body']['result']['node'] ?? null);

                $pingBody = json_encode(['fn' => 'SplitApp\\Pages\\local_ping', 'args' => []]);
                $pingHdrs = $rpcHdrs + ['authorization' => 'Bearer ' . ServiceAuth::issue('billing', $pingBody, secret: 'split-test-key', caller: 'gateway')];
                $wDenied = ServerRegistry::handle(new \Lyn\Runtime\RpcRequest('POST', $pingHdrs, $pingBody));
                Assert::same(403, $wDenied['status'], 'isolated billing worker rejects non-billing function');

                // Hardening: URL scheme validation (blocks file://, phar://) & hop-limit loop protection (508)
                try {
                    Mesh::register('evil', 'file:///etc/passwd');
                    Assert::true(false, 'non-http URL scheme must be rejected');
                } catch (\InvalidArgumentException) {
                    Assert::true(true);
                }

                Mesh::reset();
                Mesh::register('loop', 'http://127.0.0.1:9999/_lyn/rpc', secret: 'k');
                Mesh::setCurrentHop(Mesh::MAX_HOPS);
                try {
                    Mesh::call('loop', 'Any\\fn', []);
                    Assert::true(false, 'exceeding MAX_HOPS must throw 508');
                } catch (RpcError $e) {
                    Assert::same(508, $e->status, 'forwarding loop returns 508 Loop Detected');
                }
            } finally {
                putenv('LYN_SERVICE=');
                putenv('LYN_SPLIT_SERVICES=');
                putenv('INTERNAL_SERVICE_KEY=');
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($it as $f) {
                    $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
                }
                @rmdir($dir);
            }
        } finally {
            unset($_COOKIE['lyn_token']);
            Mesh::reset();
            Auth::reset();
            Session::reset();
            ServerRegistry::reset();
        }
    }
}
