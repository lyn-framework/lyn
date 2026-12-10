<?php

declare(strict_types=1);

namespace Lyn\Service;

use Closure;
use Lyn\Auth;
use Lyn\Config\Env;
use Lyn\Runtime\RpcError;
use Lyn\Service;
use ReflectionFunction;
use RuntimeException;

/**
 * Zero-dependency Microservice RPC Mesh for Lyn server functions.
 *
 *     // In gateway/bootstrap.php
 *     Mesh::identify('gateway');
 *     Mesh::register(
 *         name: 'billing',
 *         url: 'http://127.0.0.1:8081/_lyn/rpc',
 *         secret: Env::require('INTERNAL_SERVICE_KEY'),
 *         prefixes: ['Billing\\'],
 *     );
 *
 *     // Call directly from PHP or transparently from browser event handlers via ServerRegistry!
 *     $receipt = Mesh::call('billing', 'Billing\\charge', [42, 99.50]);
 */
final class Mesh
{
    private static string $selfName = 'app';

    /**
     * @var array<string, array{
     *     name: string,
     *     url: string,
     *     secret: ?string,
     *     prefixes: list<string>,
     *     timeoutSeconds: int,
     *     retries: int
     * }>
     */
    private static array $services = [];

    /**
     * Optional injectable HTTP transport for tests or custom clients:
     * fn(string $url, array $headers, string $body, int $timeoutSeconds): array{status: int, body: string}
     */
    private static ?Closure $transport = null;

    public static function identify(string $serviceName): void
    {
        self::$selfName = trim($serviceName) !== '' ? trim($serviceName) : 'app';
    }

    public static function selfName(): string
    {
        return self::$selfName;
    }

    /**
     * Registers a remote microservice endpoint.
     *
     * @param list<string> $prefixes PHP function/namespace prefixes routed to this service (e.g. ['Billing\\'])
     */
    public static function register(
        string $name,
        string $url,
        ?string $secret = null,
        array $prefixes = [],
        int $timeoutSeconds = 5,
        int $retries = 1,
    ): void {
        self::$services[$name] = [
            'name' => $name,
            'url' => $url,
            'secret' => $secret,
            'prefixes' => array_values($prefixes),
            'timeoutSeconds' => max(1, $timeoutSeconds),
            'retries' => max(0, min(5, $retries)),
        ];
    }

    public static function has(string $name): bool
    {
        return isset(self::$services[$name]);
    }

    /**
     * Resolves which registered microservice owns $functionName (by namespace prefix or #[Service] attribute).
     */
    public static function resolveServiceFor(string $functionName): ?string
    {
        $norm = ltrim($functionName, '\\');
        foreach (self::$services as $svc) {
            foreach ($svc['prefixes'] as $prefix) {
                $p = ltrim($prefix, '\\');
                if ($p !== '' && stripos($norm, $p) === 0) {
                    return $svc['name'];
                }
            }
        }
        if (function_exists($norm)) {
            $ref = new ReflectionFunction($norm);
            $attrs = $ref->getAttributes(Service::class);
            if ($attrs !== []) {
                /** @var Service $attr */
                $attr = $attrs[0]->newInstance();
                if (isset(self::$services[$attr->name])) {
                    return $attr->name;
                }
            }
        }
        return null;
    }

    /**
     * Invokes a remote server function on $service over signed HTTP JSON-RPC.
     *
     * @param array<int|string, mixed> $args
     * @param array<string, mixed>|null $userOverride explicit user context to propagate (defaults to Auth::user())
     * @throws RpcError on remote 4xx/5xx or transport failure
     */
    public static function call(string $service, string $function, array $args = [], ?array $userOverride = null): mixed
    {
        if (!isset(self::$services[$service])) {
            throw new RpcError("Unknown microservice '{$service}'", 502);
        }
        $cfg = self::$services[$service];
        $secret = $cfg['secret'] ?? (string) (Env::get('INTERNAL_SERVICE_KEY') ?? Env::get('APP_KEY', ''));

        $user = $userOverride ?? (is_array(Auth::user()) ? Auth::user() : null);
        $claims = ['svc' => self::$selfName];
        if ($user !== null) {
            $claims['user'] = $user;
            if (isset($user['id'])) {
                $claims['sub'] = $user['id'];
            }
        }

        $headers = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'X-Lyn-Rpc' => '1',
            'X-Lyn-Service' => self::$selfName,
        ];
        if ($secret !== '') {
            $headers['Authorization'] = 'Bearer ' . Auth::issueToken($claims, ttlSeconds: 60, secret: $secret);
        }

        $body = json_encode(['fn' => $function, 'args' => $args], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $attempts = $cfg['retries'] + 1;
        $lastError = null;

        for ($try = 1; $try <= $attempts; $try++) {
            try {
                $resp = self::send($cfg['url'], $headers, $body, $cfg['timeoutSeconds']);
                $status = (int) $resp['status'];
                $decoded = json_decode($resp['body'], true);

                if ($status >= 500 && $try < $attempts) {
                    $lastError = new RpcError("Microservice '{$service}' returned HTTP {$status}", 502);
                    usleep(20000 * $try);
                    continue;
                }

                if (is_array($decoded) && ($decoded['ok'] ?? false) === true && array_key_exists('result', $decoded)) {
                    return $decoded['result'];
                }

                $errMsg = is_array($decoded) && isset($decoded['error']) && is_string($decoded['error'])
                    ? $decoded['error']
                    : "Microservice '{$service}' call to {$function}() failed (HTTP {$status})";
                $errStatus = $status >= 400 && $status <= 599 ? $status : 502;
                $errData = is_array($decoded) && isset($decoded['data']) && is_array($decoded['data']) ? $decoded['data'] : null;
                throw new RpcError($errMsg, $errStatus, null, $errData);
            } catch (RpcError $e) {
                throw $e;
            } catch (\Throwable $e) {
                $lastError = new RpcError("Microservice '{$service}' unreachable: {$e->getMessage()}", 502, $e);
                if ($try < $attempts) {
                    usleep(20000 * $try);
                    continue;
                }
            }
        }

        throw $lastError ?? new RpcError("Microservice '{$service}' call failed", 502);
    }

    /**
     * Lists registered services with secrets redacted (for Lyn Studio).
     *
     * @return list<array{name: string, url: string, prefixes: list<string>, timeoutSeconds: int, retries: int, signed: bool}>
     */
    public static function services(): array
    {
        $out = [];
        foreach (self::$services as $svc) {
            $hasSecret = ($svc['secret'] ?? '') !== '' || (string) (Env::get('INTERNAL_SERVICE_KEY') ?? Env::get('APP_KEY', '')) !== '';
            $out[] = [
                'name' => $svc['name'],
                'url' => $svc['url'],
                'prefixes' => $svc['prefixes'],
                'timeoutSeconds' => $svc['timeoutSeconds'],
                'retries' => $svc['retries'],
                'signed' => $hasSecret,
            ];
        }
        return $out;
    }

    /**
     * Sets a custom HTTP transport (for tests or custom clients).
     *
     * @param (callable(string $url, array<string, string> $headers, string $body, int $timeoutSeconds): array{status: int, body: string})|null $transport
     */
    public static function setTransport(?callable $transport): void
    {
        self::$transport = $transport !== null ? Closure::fromCallable($transport) : null;
    }

    public static function reset(): void
    {
        self::$selfName = 'app';
        self::$services = [];
        self::$transport = null;
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    private static function send(string $url, array $headers, string $body, int $timeoutSeconds): array
    {
        if (self::$transport !== null) {
            return (self::$transport)($url, $headers, $body, $timeoutSeconds);
        }

        $headerLines = [];
        foreach ($headers as $k => $v) {
            $headerLines[] = "{$k}: {$v}";
        }
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $headerLines) . "\r\n",
                'content' => $body,
                'timeout' => $timeoutSeconds,
                'ignore_errors' => true,
            ],
        ]);

        $fp = @fopen($url, 'rb', false, $ctx);
        if ($fp === false) {
            throw new RuntimeException("HTTP POST to {$url} failed");
        }
        try {
            $raw = (string) stream_get_contents($fp);
            $meta = stream_get_meta_data($fp);
        } finally {
            fclose($fp);
        }
        $status = 200;
        $respHeaders = $meta['wrapper_data'] ?? [];
        if (is_array($respHeaders)) {
            foreach ($respHeaders as $line) {
                if (is_string($line) && preg_match('/^HTTP\/\S+\s+(\d{3})/', $line, $m) === 1) {
                    $status = (int) $m[1];
                }
            }
        }
        return ['status' => $status, 'body' => $raw];
    }
}
