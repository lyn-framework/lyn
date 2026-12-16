<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Auth;
use Lyn\Auth\RateLimiter;
use Lyn\Http\Request;
use Lyn\RateLimit;
use Lyn\Runtime\RpcRequest;
use Lyn\Runtime\ServerRegistry;
use Lyn\Service;
use Lyn\Service\Mesh;
use Lyn\Service\ServiceAuth;

/** A billing server function limited to one call a minute per visitor, for MeshClientAddressTest. */
#[Service('billing')]
#[RateLimit(max: 1, decaySeconds: 60)]
function mesh_client_charge(): string
{
    return Request::clientIp();
}

/**
 * Behind the mesh gateway, a service node sees every call come from the gateway. The gateway signs the
 * visitor's address into the service token, and the node counts #[RateLimit] per visitor from it.
 */
final class MeshClientAddressTest
{
    private const KEY = 'mesh-client-test-key';

    public function run(): void
    {
        $server = $_SERVER;
        $env = getenv('INTERNAL_SERVICE_KEY');
        try {
            $this->gatewaySignsTheVisitorsAddress();
            $this->nodeCountsPerVisitor();
        } finally {
            $_SERVER = $server;
            $env === false ? putenv('INTERNAL_SERVICE_KEY') : putenv('INTERNAL_SERVICE_KEY=' . $env);
            Mesh::reset();
            ServerRegistry::reset();
            RateLimiter::reset();
            Request::meshClient(null);
            Request::resetTrustedProxies();
            Auth::reset();
        }
    }

    private function gatewaySignsTheVisitorsAddress(): void
    {
        Mesh::reset();
        Mesh::identify('gateway');
        Mesh::register('billing', 'http://10.0.0.9/_lyn/rpc', secret: self::KEY);
        $sent = [];
        Mesh::setTransport(static function (string $url, array $headers) use (&$sent): array {
            $sent[] = $headers;
            return ['status' => 200, 'body' => json_encode(['ok' => true, 'result' => 'ok'])];
        });
        $claimsOf = static function (array $headers): ?array {
            $token = substr((string) $headers['Authorization'], strlen('Bearer '));
            return Auth::verifyToken($token, self::KEY, type: Auth::TOKEN_SERVICE, audience: 'billing');
        };

        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        unset($_SERVER['HTTP_X_FORWARDED_FOR']);
        Mesh::call('billing', 'Lyn\Tests\mesh_client_charge');
        Assert::same('203.0.113.7', $claimsOf($sent[0])['ip'] ?? null, "the token carries the visitor's address");

        // Behind the app's own trusted proxy, the visitor it forwarded for
        Request::trustProxies(['10.1.0.0/16']);
        $_SERVER['REMOTE_ADDR'] = '10.1.0.5';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.4';
        Mesh::call('billing', 'Lyn\Tests\mesh_client_charge');
        Assert::same('198.51.100.4', $claimsOf($sent[1])['ip'] ?? null, 'the trusted proxy\'s visitor');
        Request::resetTrustedProxies();
        unset($_SERVER['HTTP_X_FORWARDED_FOR']);

        // A node calling on: the address it was given, not its own caller's (the gateway)
        Request::meshClient('192.0.2.44');
        $_SERVER['REMOTE_ADDR'] = '10.0.0.1';
        Mesh::call('billing', 'Lyn\Tests\mesh_client_charge');
        Assert::same('192.0.2.44', $claimsOf($sent[2])['ip'] ?? null, 'passed on through further hops');
        Request::meshClient(null);
    }

    private function nodeCountsPerVisitor(): void
    {
        Mesh::reset();
        putenv('INTERNAL_SERVICE_KEY=' . self::KEY);
        Mesh::identify('billing', isolated: true);
        ServerRegistry::reset();
        ServerRegistry::register('Lyn\Tests\mesh_client_charge', 'Lyn\Tests\mesh_client_charge');
        RateLimiter::reset();
        $_SERVER['REMOTE_ADDR'] = '10.0.0.1'; // every call comes from the gateway

        $call = static function (?string $visitor): array {
            $body = json_encode(['fn' => 'Lyn\Tests\mesh_client_charge', 'args' => []]);
            $token = ServiceAuth::issue('billing', $body, null, self::KEY, 'gateway', clientIp: $visitor);
            return ServerRegistry::handle(new RpcRequest('POST', [
                'x-lyn-rpc' => '1',
                'content-type' => 'application/json',
                'authorization' => 'Bearer ' . $token,
            ], $body));
        };

        $first = $call('203.0.113.7');
        Assert::same(200, $first['status'], json_encode($first['body']));
        Assert::same('203.0.113.7', $first['body']['result'] ?? null, 'the function sees the visitor as the client');
        Assert::same(429, $call('203.0.113.7')['status'], 'the same visitor is limited');
        Assert::same(200, $call('198.51.100.4')['status'], 'another visitor behind the same gateway is not');
        Assert::same('10.0.0.1', Request::clientIp(), 'after the call, the address is the connection\'s again');

        // A token without an address (an older gateway): counted per gateway, as before
        Assert::same(200, $call(null)['status']);
        Assert::same(429, $call(null)['status']);
        Assert::same('10.0.0.1', Request::clientIp());

        // Unsigned callers can't choose an address: the token is checked before it is read
        $body = json_encode(['fn' => 'Lyn\Tests\mesh_client_charge', 'args' => []]);
        $forged = ServerRegistry::handle(new RpcRequest('POST', [
            'x-lyn-rpc' => '1',
            'content-type' => 'application/json',
            'authorization' => 'Bearer ' . ServiceAuth::issue('billing', $body, null, 'wrong-key', 'gateway', clientIp: '192.0.2.99'),
        ], $body));
        Assert::same(401, $forged['status']);
    }
}
