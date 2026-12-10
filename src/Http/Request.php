<?php

declare(strict_types=1);

namespace Lyn\Http;

use JsonException;

/**
 * Immutable HTTP request object passed through middleware and available to handlers.
 */
final class Request
{
    public readonly string $method;
    public readonly string $path;

    /** @var array<string, string> lowercase header names */
    public readonly array $headers;

    /** @var array<string, mixed> */
    private array $attributes;

    /**
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     * @param array<string, mixed> $attributes
     */
    public function __construct(
        string $method,
        public readonly string $uri,
        public readonly array $query = [],
        array $headers = [],
        public readonly string $body = '',
        public readonly array $cookies = [],
        public readonly string $ip = '127.0.0.1',
        array $attributes = [],
    ) {
        $this->method = strtoupper($method);
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?? '/');
        $this->path = $path === '' ? '/' : $path;
        $normalized = [];
        foreach ($headers as $k => $v) {
            $normalized[strtolower($k)] = $v;
        }
        $this->headers = $normalized;
        $this->attributes = $attributes;
    }

    /**
     * Builds a Request from PHP globals ($_SERVER, $_GET, $_COOKIE, php://input).
     */
    public static function fromGlobals(int $maxBodyBytes = 1048576): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        parse_str((string) (parse_url($uri, PHP_URL_QUERY) ?? ''), $query);

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = $value;
            } elseif ($key === 'CONTENT_TYPE') {
                $headers['content-type'] = $value;
            } elseif ($key === 'CONTENT_LENGTH') {
                $headers['content-length'] = $value;
            }
        }

        $body = '';
        $stream = fopen('php://input', 'rb');
        if ($stream !== false) {
            $body = (string) stream_get_contents($stream, $maxBodyBytes + 1);
            fclose($stream);
        }

        $cookies = [];
        foreach ($_COOKIE as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $cookies[$k] = $v;
            }
        }

        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');

        return new self($method, $uri, $query, $headers, $body, $cookies, $ip);
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function bearerToken(): ?string
    {
        $auth = $this->header('authorization');
        if ($auth !== null && preg_match('/^Bearer\s+(.+)$/i', trim($auth), $m) === 1) {
            return trim($m[1]);
        }
        return null;
    }

    public function expectsJson(): bool
    {
        $accept = strtolower((string) $this->header('accept', ''));
        $ct = strtolower((string) $this->header('content-type', ''));
        return str_contains($accept, 'application/json')
            || str_contains($ct, 'application/json')
            || $this->header('x-lyn-rpc') === '1';
    }

    /**
     * Decodes the JSON request body (returns null if empty or invalid).
     *
     * @return array<string, mixed>|null
     */
    public function json(): ?array
    {
        if (trim($this->body) === '') {
            return null;
        }
        try {
            $decoded = json_decode($this->body, true, 64, JSON_THROW_ON_ERROR);
            return is_array($decoded) ? $decoded : null;
        } catch (JsonException) {
            return null;
        }
    }

    public function withAttribute(string $key, mixed $value): self
    {
        $clone = clone $this;
        $clone->attributes[$key] = $value;
        return $clone;
    }

    public function attribute(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }
}
