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
        $userToken = Auth::issueToken(['id' => 7, 'email' => 'alice@acme.test', 'role' => 'admin'], 300, $userSecret);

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
        $mw = new ServiceAuth(secret: $svcSecret, allowedServices: ['gateway']);

        $noTok = Pipeline::run(new Request('POST', '/_lyn/rpc'), [$mw], static fn (): Response => Response::text('ok'));
        Assert::same(401, $noTok->status, 'ServiceAuth rejects missing token with 401');

        $badCallerTok = Auth::issueToken(['svc' => 'rogue-svc'], 60, $svcSecret);
        $badCaller = Pipeline::run(
            new Request('POST', '/_lyn/rpc', [], ['Authorization' => 'Bearer ' . $badCallerTok]),
            [$mw],
            static fn (): Response => Response::text('ok'),
        );
        Assert::same(403, $badCaller->status, 'ServiceAuth rejects untrusted service with 403');

        $goodTok = Auth::issueToken([
            'svc' => 'gateway',
            'user' => ['id' => 7, 'email' => 'alice@acme.test', 'role' => 'admin', 'password' => 'should-strip'],
        ], 60, $svcSecret);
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
        } finally {
            unset($_COOKIE['lyn_token']);
            Mesh::reset();
            Auth::reset();
            Session::reset();
            ServerRegistry::reset();
        }
    }
}
