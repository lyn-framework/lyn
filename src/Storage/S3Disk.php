<?php

declare(strict_types=1);

namespace Lyn\Storage;

use Closure;
use InvalidArgumentException;
use RuntimeException;

/**
 * Zero-dependency pure-PHP S3-compatible storage disk using AWS Signature Version 4 (SigV4).
 *
 * Works with AWS S3, Cloudflare R2, MinIO, DigitalOcean Spaces, and Backblaze B2 without
 * any Composer SDK. Supports `put`, `get`, `exists`, `size`, `delete`, `list`, and real
 * SigV4 presigned `temporaryUrl()` for both downloads (`GET`) and direct browser uploads (`PUT`).
 */
final class S3Disk implements DiskInterface
{
    private readonly string $endpoint;
    private readonly string $publicUrl;

    /** @var ?Closure(string, string, array<string, string>, string): array{status: int, headers: array<string, string>, body: string} */
    private ?Closure $httpSender;

    /**
     * @param string $bucket Bucket name
     * @param string $region AWS region (e.g. `us-east-1` or `auto` for Cloudflare R2)
     * @param string $accessKey Access key ID
     * @param string $secretKey Secret access key
     * @param ?string $endpoint Custom endpoint URL (defaults to `https://s3.{region}.amazonaws.com`)
     * @param bool $pathStyle Use path-style URLs (`endpoint/bucket/key`) — recommended for R2/MinIO
     * @param ?string $publicUrl Optional CDN/public base URL for `url()`
     * @param ?callable(string, string, array<string, string>, string): array{status: int, headers: array<string, string>, body: string} $httpSender
     */
    public function __construct(
        private readonly string $bucket,
        private readonly string $region,
        private readonly string $accessKey,
        private readonly string $secretKey,
        ?string $endpoint = null,
        private readonly bool $pathStyle = true,
        ?string $publicUrl = null,
        private readonly float $timeout = 10.0,
        ?callable $httpSender = null,
    ) {
        if ($bucket === '' || $accessKey === '' || $secretKey === '') {
            throw new InvalidArgumentException('S3Disk requires non-empty bucket, accessKey, and secretKey');
        }
        $this->endpoint = rtrim($endpoint ?? "https://s3.{$region}.amazonaws.com", '/');
        $this->publicUrl = $publicUrl !== null ? rtrim($publicUrl, '/') : '';
        $this->httpSender = $httpSender !== null ? Closure::fromCallable($httpSender) : null;
    }

    public function put(string $path, string $contents, array $metadata = []): bool
    {
        $key = self::normalizeKey($path);
        $extra = ['Content-Type' => $metadata['Content-Type'] ?? 'application/octet-stream'];
        foreach ($metadata as $k => $v) {
            $extra[$k] = $v;
        }
        $res = $this->signedRequest('PUT', $key, [], $contents, $extra);
        return $res['status'] >= 200 && $res['status'] < 300;
    }

    public function get(string $path): ?string
    {
        $res = $this->signedRequest('GET', self::normalizeKey($path));
        if ($res['status'] === 404) {
            return null;
        }
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new RuntimeException("S3 GET failed (HTTP {$res['status']})");
        }
        return $res['body'];
    }

    public function exists(string $path): bool
    {
        $res = $this->signedRequest('HEAD', self::normalizeKey($path));
        return $res['status'] >= 200 && $res['status'] < 300;
    }

    public function size(string $path): ?int
    {
        $res = $this->signedRequest('HEAD', self::normalizeKey($path));
        if ($res['status'] < 200 || $res['status'] >= 300) {
            return null;
        }
        $len = $res['headers']['content-length'] ?? null;
        return is_numeric($len) ? (int) $len : null;
    }

    public function delete(string $path): bool
    {
        $res = $this->signedRequest('DELETE', self::normalizeKey($path));
        return ($res['status'] >= 200 && $res['status'] < 300) || $res['status'] === 404;
    }

    public function list(string $prefix = ''): array
    {
        $query = ['list-type' => '2'];
        $clean = trim($prefix, '/');
        if ($clean !== '') {
            $query['prefix'] = $clean;
        }
        $keys = [];
        $seenTokens = [];
        // ListObjectsV2 returns at most 1,000 keys a page; follow NextContinuationToken until IsTruncated is false.
        while (true) {
            $res = $this->signedRequest('GET', '', $query);
            if ($res['status'] < 200 || $res['status'] >= 300) {
                throw new RuntimeException("S3 ListObjectsV2 failed (HTTP {$res['status']})");
            }
            if (preg_match_all('#<Key>([^<]+)</Key>#', $res['body'], $m)) {
                foreach ($m[1] as $k) {
                    $keys[] = html_entity_decode($k, ENT_QUOTES | ENT_XML1, 'UTF-8');
                }
            }
            if (preg_match('#<IsTruncated>\s*true\s*</IsTruncated>#i', $res['body']) !== 1) {
                break;
            }
            if (preg_match('#<NextContinuationToken>([^<]+)</NextContinuationToken>#', $res['body'], $t) !== 1) {
                throw new RuntimeException('S3 ListObjectsV2 said the listing was truncated but gave no continuation token');
            }
            $token = html_entity_decode($t[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
            // A server that hands back a token it already gave would otherwise keep this loop going forever.
            if (isset($seenTokens[$token])) {
                throw new RuntimeException('S3 ListObjectsV2 repeated a continuation token');
            }
            $seenTokens[$token] = true;
            $query['continuation-token'] = $token;
        }
        sort($keys);
        return $keys;
    }

    public function url(string $path): string
    {
        $key = self::normalizeKey($path);
        $encoded = self::encodeKey($key);
        if ($this->publicUrl !== '') {
            return $this->publicUrl . '/' . $encoded;
        }
        return $this->objectUrl($key)[0];
    }

    public function temporaryUrl(string $path, int $ttlSeconds = 900, string $method = 'GET', ?int $now = null): string
    {
        $key = self::normalizeKey($path);
        $verb = strtoupper($method);
        $ts = $now ?? time();
        $amzDate = gmdate('Ymd\THis\Z', $ts);
        $dateStamp = gmdate('Ymd', $ts);
        $scope = "{$dateStamp}/{$this->region}/s3/aws4_request";
        [$baseUrl, $host, $canonicalUri] = $this->objectUrl($key);

        $query = [
            'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential' => "{$this->accessKey}/{$scope}",
            'X-Amz-Date' => $amzDate,
            'X-Amz-Expires' => (string) max(1, min(604800, $ttlSeconds)),
            'X-Amz-SignedHeaders' => 'host',
        ];
        ksort($query);
        $canonicalQuery = self::canonicalQuery($query);
        $canonicalRequest = implode("\n", [
            $verb,
            $canonicalUri,
            $canonicalQuery,
            "host:{$host}\n",
            'host',
            'UNSIGNED-PAYLOAD',
        ]);

        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $amzDate,
            $scope,
            hash('sha256', $canonicalRequest),
        ]);
        $signature = hash_hmac('sha256', $stringToSign, $this->signingKey($dateStamp));

        return $baseUrl . '?' . $canonicalQuery . '&X-Amz-Signature=' . $signature;
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $extraHeaders
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function signedRequest(
        string $method,
        string $key,
        array $query = [],
        string $body = '',
        array $extraHeaders = [],
        ?int $now = null,
    ): array {
        $verb = strtoupper($method);
        $ts = $now ?? time();
        $amzDate = gmdate('Ymd\THis\Z', $ts);
        $dateStamp = gmdate('Ymd', $ts);
        $scope = "{$dateStamp}/{$this->region}/s3/aws4_request";
        $payloadHash = hash('sha256', $body);

        [$baseUrl, $host, $canonicalUri] = $this->objectUrl($key);
        $canonicalQuery = self::canonicalQuery($query);
        $fullUrl = $canonicalQuery !== '' ? "{$baseUrl}?{$canonicalQuery}" : $baseUrl;

        $headers = [
            'host' => $host,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $amzDate,
        ];
        foreach ($extraHeaders as $k => $v) {
            $headers[strtolower($k)] = trim($v);
        }
        ksort($headers);

        $canonicalHeaders = '';
        foreach ($headers as $k => $v) {
            $canonicalHeaders .= "{$k}:{$v}\n";
        }
        $signedHeaderNames = implode(';', array_keys($headers));
        $canonicalRequest = implode("\n", [
            $verb,
            $canonicalUri,
            $canonicalQuery,
            $canonicalHeaders,
            $signedHeaderNames,
            $payloadHash,
        ]);

        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $amzDate,
            $scope,
            hash('sha256', $canonicalRequest),
        ]);
        $signature = hash_hmac('sha256', $stringToSign, $this->signingKey($dateStamp));

        $sendHeaders = [];
        foreach ($headers as $k => $v) {
            if ($k === 'host') {
                continue;
            }
            $sendHeaders[$k] = $v;
        }
        $sendHeaders['Authorization'] = "AWS4-HMAC-SHA256 Credential={$this->accessKey}/{$scope}, SignedHeaders={$signedHeaderNames}, Signature={$signature}";

        if ($this->httpSender !== null) {
            return ($this->httpSender)($verb, $fullUrl, $sendHeaders, $body);
        }

        $headerLines = [];
        foreach ($sendHeaders as $k => $v) {
            $headerLines[] = "{$k}: {$v}";
        }
        $ctx = stream_context_create([
            'http' => [
                'method' => $verb,
                'header' => implode("\r\n", $headerLines) . "\r\n",
                'content' => $body,
                'timeout' => $this->timeout,
                'ignore_errors' => true,
            ],
        ]);
        $fp = @fopen($fullUrl, 'rb', false, $ctx);
        if (!is_resource($fp)) {
            throw new RuntimeException("S3 request failed to connect to {$fullUrl}");
        }
        $meta = stream_get_meta_data($fp);
        $resBody = (string) stream_get_contents($fp);
        fclose($fp);

        $status = 0;
        $resHeaders = [];
        foreach ((array) ($meta['wrapper_data'] ?? []) as $line) {
            if (!is_string($line)) {
                continue;
            }
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int) $m[1];
            } elseif (str_contains($line, ':')) {
                [$hk, $hv] = explode(':', $line, 2);
                $resHeaders[strtolower(trim($hk))] = trim($hv);
            }
        }
        return ['status' => $status, 'headers' => $resHeaders, 'body' => $resBody];
    }

    /** @return array{0: string, 1: string, 2: string} [url, host, canonicalUri] */
    private function objectUrl(string $key): array
    {
        $parts = parse_url($this->endpoint);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new InvalidArgumentException("Invalid S3 endpoint: {$this->endpoint}");
        }
        $scheme = $parts['scheme'];
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $encodedKey = $key !== '' ? self::encodeKey($key) : '';

        if ($this->pathStyle) {
            $host = $parts['host'] . $port;
            $uri = '/' . rawurlencode($this->bucket) . ($encodedKey !== '' ? '/' . $encodedKey : '');
            return ["{$scheme}://{$host}{$uri}", $host, $uri];
        }
        $host = $this->bucket . '.' . $parts['host'] . $port;
        $uri = '/' . $encodedKey;
        return ["{$scheme}://{$host}{$uri}", $host, $uri];
    }

    private function signingKey(string $dateStamp): string
    {
        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $this->secretKey, true);
        $kRegion = hash_hmac('sha256', $this->region, $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        return hash_hmac('sha256', 'aws4_request', $kService, true);
    }

    /** @param array<string, string> $query */
    private static function canonicalQuery(array $query): string
    {
        if ($query === []) {
            return '';
        }
        ksort($query);
        $pairs = [];
        foreach ($query as $k => $v) {
            $pairs[] = rawurlencode($k) . '=' . rawurlencode($v);
        }
        return implode('&', $pairs);
    }

    /**
     * Cleans a key the way LocalDisk cleans a path, so the same name means the same object on either disk:
     * backslashes become slashes, empty and `.` segments are dropped, and `..` is refused. S3 itself would store
     * `a/../b` as a literal key, but browsers and HTTP clients collapse `..` in URLs, so url() and
     * temporaryUrl() would point at a different object (or one outside the intended prefix).
     */
    private static function normalizeKey(string $path): string
    {
        $norm = str_replace('\\', '/', trim($path));
        if (str_contains($norm, "\0")) {
            throw new InvalidArgumentException('S3 object key contains a null byte');
        }
        $parts = array_values(array_filter(explode('/', $norm), static fn (string $s): bool => $s !== '' && $s !== '.'));
        if (in_array('..', $parts, true)) {
            throw new InvalidArgumentException("Invalid S3 object key, path traversal: '{$path}'");
        }
        if ($parts === []) {
            throw new InvalidArgumentException('S3 object key cannot be empty');
        }
        return implode('/', $parts);
    }

    private static function encodeKey(string $key): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $key)));
    }
}
