<?php

declare(strict_types=1);

namespace Lyn\Dev;

use Lyn\Auth;
use Lyn\Context;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Project;
use Throwable;

/**
 * Dev-only ring-buffer profiler stored in the project's cache directory so Lyn Studio can inspect
 * complete HTTP/RPC request details: params, headers, payload, route, context, active user,
 * response metadata, SQL queries with bindings, and exceptions.
 *
 * Sensitive headers (Cookie, Authorization, X-CSRF-Token) and sensitive payload keys (password,
 * token, secret, api_key, etc.) are automatically redacted before persistence. Server function arguments are
 * sent by position, so they are matched to the function's parameter names first. SQL bindings are redacted
 * when they go to a sensitive column, look like a password hash, or repeat a value redacted from the request.
 */
final class Profiler
{
    private const MAX_ENTRIES = 80;
    private const MAX_BODY_CHARS = 4096;

    /** @var list<string> */
    private const REDACT_HEADERS = ['cookie', 'set-cookie', 'authorization', 'x-csrf-token', 'x-api-key', 'proxy-authorization'];

    /** @var list<string> */
    private const REDACT_KEYS = ['password', 'password_confirmation', 'passwd', 'pwd', 'passphrase', 'secret', 'token', 'access_token', 'refresh_token', 'api_key', 'apikey', 'private_key', 'credit_card', 'cvv', 'ssn'];

    private const MASK = '••••••••';

    /** @var array<string, true> values redacted from the current request, to redact again in SQL bindings */
    private array $secrets = [];

    public function __construct(
        private readonly string $cacheDir,
    ) {
    }

    /**
     * Records a full HTTP/RPC request with all details, context, params, response metadata, and SQL queries.
     *
     * @param list<array{connection: string, sql: string, bindings: array<int|string, mixed>, durationMs: float, rows: int, time: float}> $queries
     * @param array<string, mixed>|null $routeInfo
     */
    public function recordRequest(
        Request $request,
        ?Response $response,
        float $durationMs,
        array $queries = [],
        ?array $routeInfo = null,
        ?string $error = null,
    ): void {
        $status = $response?->status ?? 500;
        $totalSqlMs = 0.0;
        foreach ($queries as $q) {
            $totalSqlMs += (float) ($q['durationMs'] ?? 0);
        }

        $this->secrets = [];
        $parsedBody = $this->extractBody($request->body, (string) $request->header('content-type', ''));
        $rpc = null;
        if (is_array($parsedBody) && (isset($parsedBody['fn']) || isset($parsedBody['batch']))) {
            $parsedBody = $this->redactRpc($parsedBody);
            $rpc = $parsedBody;
        }

        $userSnapshot = $this->captureUser();
        $contextSnapshot = self::sanitizeValue(Context::snapshot());

        $responseHeaders = $response !== null ? self::redactHeaders($response->headers) : [];
        $responseBody = $response?->body ?? '';
        $responseSize = strlen($responseBody);
        $responsePreview = $this->extractResponsePreview($responseBody, $response?->headers['Content-Type'] ?? $response?->headers['content-type'] ?? '');

        $entry = [
            'id' => bin2hex(random_bytes(4)),
            'time' => date('H:i:s'),
            'timestamp' => microtime(true),
            'method' => $request->method,
            'uri' => $request->uri,
            'path' => $request->path,
            'ip' => $request->ip,
            'status' => $status,
            'durationMs' => round($durationMs, 2),
            'memoryMb' => round(memory_get_peak_usage(true) / 1048576, 2),
            'route' => $routeInfo,
            'params' => [
                'query' => self::sanitizeValue($request->query),
                'route' => self::sanitizeValue($routeInfo['params'] ?? []),
                'body' => $parsedBody,
                'rpc' => $rpc,
            ],
            'headers' => self::redactHeaders($request->headers),
            'context' => [
                'user' => $userSnapshot,
                'isImpersonating' => Auth::isImpersonating(),
                'values' => $contextSnapshot,
            ],
            'response' => [
                'status' => $status,
                'size' => $responseSize,
                'headers' => $responseHeaders,
                'preview' => $responsePreview,
            ],
            'queryCount' => count($queries),
            'totalSqlMs' => round($totalSqlMs, 2),
            'queries' => array_map(fn (array $q): array => $this->redactQuery($q), array_slice($queries, 0, 50)),
            'error' => $error,
        ];

        $this->appendAtomic($entry);
    }

    /**
     * @param list<array{connection: string, sql: string, bindings: array<int|string, mixed>, durationMs: float, rows: int, time: float}> $queries
     * @param array<string, mixed>|null $routeInfo
     */
    public function recordException(
        Throwable $e,
        Project $project,
        Request $request,
        float $durationMs,
        array $queries = [],
        ?array $routeInfo = null,
    ): void {
        $file = $project->sourceOfCompiled($e->getFile()) ?? $e->getFile();
        $msg = get_class($e) . ': ' . $e->getMessage() . " ({$file}:{$e->getLine()})";
        $this->recordRequest($request, null, $durationMs, $queries, $routeInfo, $msg);
    }

    /** @return list<array<string, mixed>> */
    public function entries(): array
    {
        $path = $this->filePath();
        if (!is_file($path)) {
            return [];
        }
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? array_values($decoded) : [];
    }

    public function clear(): void
    {
        $path = $this->filePath();
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /** Records the latest compile run timing (in ms) and file count for Lyn Studio. */
    public function recordCompile(float $durationMs, int $compiledFiles, int $totalFiles): void
    {
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0775, true);
        }
        $path = $this->compileFilePath();
        $data = [
            'durationMs' => round($durationMs, 2),
            'compiledFiles' => $compiledFiles,
            'totalFiles' => $totalFiles,
            'time' => date('H:i:s'),
            'timestamp' => microtime(true),
        ];
        @file_put_contents(
            $path,
            json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            LOCK_EX,
        );
        @chmod($path, 0600);
    }

    /** @return array{durationMs: float, compiledFiles: int, totalFiles: int, time: string, timestamp: float}|null */
    public function lastCompile(): ?array
    {
        $path = $this->compileFilePath();
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    /** @return array<string, mixed>|null */
    private function captureUser(): ?array
    {
        try {
            $u = Auth::user();
            if (!is_array($u)) {
                return null;
            }
            $summary = [];
            foreach (['id', 'name', 'fullName', 'email', 'role', 'status'] as $k) {
                if (array_key_exists($k, $u)) {
                    $summary[$k] = $u[$k];
                }
            }
            return $summary !== [] ? $summary : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function extractBody(string $body, string $contentType): mixed
    {
        if (trim($body) === '') {
            return null;
        }
        if (str_contains(strtolower($contentType), 'json') || str_starts_with(ltrim($body), '{') || str_starts_with(ltrim($body), '[')) {
            $decoded = json_decode($body, true);
            if (is_array($decoded)) {
                $this->collectSecrets($decoded);
                return self::sanitizeValue($decoded);
            }
        }
        if (str_contains(strtolower($contentType), 'application/x-www-form-urlencoded')) {
            parse_str($body, $form);
            $this->collectSecrets($form);
            return self::sanitizeValue($form);
        }
        return strlen($body) > self::MAX_BODY_CHARS
            ? substr($body, 0, self::MAX_BODY_CHARS) . '… (truncated)'
            : $body;
    }

    private function extractResponsePreview(string $body, string $contentType): mixed
    {
        if ($body === '') {
            return null;
        }
        if (str_contains(strtolower($contentType), 'json')) {
            $decoded = json_decode($body, true);
            if (is_array($decoded)) {
                return self::sanitizeValue($decoded);
            }
        }
        return strlen($body) > 512 ? substr($body, 0, 512) . '…' : $body;
    }

    /**
     * Redacts the arguments of {"fn": ..., "args": [...]} (and each call of a batch) by the server function's
     * parameter names: the browser sends them by position, so their keys say nothing.
     *
     * @param array<int|string, mixed> $payload already sanitized
     * @return array<int|string, mixed>
     */
    private function redactRpc(array $payload): array
    {
        if (isset($payload['batch']) && is_array($payload['batch'])) {
            foreach ($payload['batch'] as $i => $call) {
                if (is_array($call)) {
                    $payload['batch'][$i] = $this->redactRpc($call);
                }
            }
            return $payload;
        }
        $fn = $payload['fn'] ?? null;
        $args = $payload['args'] ?? null;
        if (!is_string($fn) || !is_array($args) || !array_is_list($args)) {
            return $payload;
        }
        $names = self::parameterNames($fn);
        foreach ($args as $i => $value) {
            // A function that isn't loaded can't be matched by name: keep nothing that could be a secret
            $name = $names === null ? null : ($names[$i] ?? $names[count($names) - 1] ?? null);
            if ($names === null ? is_string($value) : ($name !== null && self::isSensitiveKey($name))) {
                $this->rememberSecret($value);
                $args[$i] = self::MASK;
            }
        }
        $payload['args'] = $args;
        return $payload;
    }

    /** @return list<string>|null the parameter names of server function $fn, or null if it isn't loaded */
    private static function parameterNames(string $fn): ?array
    {
        $norm = ltrim($fn, '\\');
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/', $norm) !== 1 || !function_exists($norm)) {
            return null;
        }
        return array_map(
            static fn (\ReflectionParameter $p): string => $p->getName(),
            (new \ReflectionFunction($norm))->getParameters(),
        );
    }

    /**
     * Redacts a query's bindings that go to a sensitive column (`password = ?`, `:token`, an INSERT column
     * list), look like a password hash, or repeat a value redacted from the request.
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private function redactQuery(array $query): array
    {
        $bindings = $query['bindings'] ?? null;
        if (!is_array($bindings) || $bindings === []) {
            return $query;
        }
        $columns = self::placeholderColumns((string) ($query['sql'] ?? ''));
        $position = 0;
        foreach ($bindings as $k => $value) {
            $column = is_string($k) ? ltrim($k, ':') : ($columns[$position++] ?? null);
            $sensitive = ($column !== null && self::isSensitiveKey($column))
                || (is_string($value) && (isset($this->secrets[$value]) || preg_match('/^\$(2[abxy]|argon2i|argon2id)\$/', $value) === 1));
            if ($sensitive) {
                $bindings[$k] = self::MASK;
            }
        }
        $query['bindings'] = $bindings;
        return $query;
    }

    /**
     * The column each positional `?` of $sql is compared with or inserted into, in order (null when unknown).
     *
     * @return list<?string>
     */
    private static function placeholderColumns(string $sql): array
    {
        // Leave out quoted strings so a '?' inside one isn't counted
        $plain = (string) preg_replace("/'(?:[^']|'')*'/", "''", $sql);
        $insertColumns = [];
        if (preg_match('/^\s*INSERT\s+INTO\s+\S+\s*\(([^)]*)\)\s*VALUES/i', $plain, $m) === 1) {
            $insertColumns = array_map(static fn (string $c): string => trim($c, " \t\n\"`[]"), explode(',', $m[1]));
        }
        $valuesAt = $insertColumns !== [] ? (int) stripos($plain, 'VALUES') : -1;
        $columns = [];
        $offset = 0;
        while (($at = strpos($plain, '?', $offset)) !== false) {
            $offset = $at + 1;
            $before = substr($plain, 0, $at);
            $column = null;
            if ($valuesAt >= 0 && $at > $valuesAt
                && preg_match('/\b(ON\s+(DUPLICATE|CONFLICT)|RETURNING)\b/i', substr($before, $valuesAt)) !== 1) {
                // In VALUES (?, ?), (?, ?): the n-th placeholder of each row goes to the n-th column
                $row = substr($before, (int) strrpos($before, '('));
                $column = $insertColumns[substr_count($row, '?')] ?? null;
            } elseif (preg_match('/([A-Za-z_][A-Za-z0-9_]*)["`\]]?\s*(=|<>|!=|<=|>=|<|>|\bLIKE|\bIN\s*\((?:\s*\?\s*,)*)\s*$/i', substr($before, -80), $c) === 1) {
                $column = $c[1];
            }
            $columns[] = $column;
        }
        return $columns;
    }

    /** Remembers the values under sensitive keys of a request body, to redact them again where SQL binds them. */
    private function collectSecrets(mixed $value, ?string $key = null, int $depth = 0): void
    {
        if ($depth > 6) {
            return;
        }
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $this->collectSecrets($v, is_string($k) ? $k : $key, $depth + 1);
            }
            return;
        }
        if ($key !== null && self::isSensitiveKey($key)) {
            $this->rememberSecret($value);
        }
    }

    private function rememberSecret(mixed $value): void
    {
        if (is_string($value) && $value !== '') {
            $this->secrets[$value] = true;
        }
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    private static function redactHeaders(array $headers): array
    {
        $out = [];
        foreach ($headers as $k => $v) {
            $out[$k] = in_array(strtolower($k), self::REDACT_HEADERS, true) ? self::MASK : $v;
        }
        return $out;
    }

    private static function sanitizeValue(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 6) {
            return '…';
        }
        if (is_array($value)) {
            $out = [];
            $count = 0;
            foreach ($value as $k => $v) {
                if (++$count > 100) {
                    $out['…'] = '(' . (count($value) - 100) . ' more)';
                    break;
                }
                if (is_string($k) && self::isSensitiveKey($k)) {
                    $out[$k] = self::MASK;
                } else {
                    $out[$k] = self::sanitizeValue($v, $depth + 1);
                }
            }
            return $out;
        }
        if (is_string($value) && strlen($value) > 1024) {
            return substr($value, 0, 1024) . '…';
        }
        if (is_scalar($value) || $value === null) {
            return $value;
        }
        return get_debug_type($value);
    }

    private static function isSensitiveKey(string $key): bool
    {
        $lower = strtolower($key);
        foreach (self::REDACT_KEYS as $pat) {
            if (str_contains($lower, $pat)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Atomically prepends an entry under an exclusive flock and enforces 0600 file permissions.
     *
     * @param array<string, mixed> $entry
     */
    private function appendAtomic(array $entry): void
    {
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0775, true);
        }
        $path = $this->filePath();
        $fp = @fopen($path, 'c+b');
        if ($fp === false) {
            return;
        }
        try {
            flock($fp, LOCK_EX);
            $raw = stream_get_contents($fp);
            $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
            $entries = is_array($decoded) ? array_values($decoded) : [];
            array_unshift($entries, $entry);
            if (count($entries) > self::MAX_ENTRIES) {
                $entries = array_slice($entries, 0, self::MAX_ENTRIES);
            }
            rewind($fp);
            ftruncate($fp, 0);
            fwrite($fp, (string) json_encode($entries, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
            fflush($fp);
            @chmod($path, 0600);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    private function filePath(): string
    {
        return rtrim($this->cacheDir, '/\\') . DIRECTORY_SEPARATOR . 'studio-profiler.json';
    }

    private function compileFilePath(): string
    {
        return rtrim($this->cacheDir, '/\\') . DIRECTORY_SEPARATOR . 'studio-compile.json';
    }
}
