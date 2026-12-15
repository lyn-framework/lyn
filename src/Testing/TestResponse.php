<?php

declare(strict_types=1);

namespace Lyn\Testing;

use Lyn\Http\Response;
use RuntimeException;

/**
 * Fluent HTTP & RPC response wrapper with chainable test assertions for Lyn apps.
 */
final class TestResponse
{
    public function __construct(
        public readonly Response $response,
    ) {
    }

    public function status(): int
    {
        return $this->response->status;
    }

    public function body(): string
    {
        return $this->response->body;
    }

    public function header(string $name): ?string
    {
        foreach ($this->response->headers as $k => $v) {
            if (strcasecmp($k, $name) === 0) {
                return $v;
            }
        }
        return null;
    }

    public function json(): mixed
    {
        $decoded = json_decode($this->response->body, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException('Response body is not valid JSON: ' . substr($this->response->body, 0, 200));
        }
        return $decoded;
    }

    public function rpcResult(): mixed
    {
        $data = $this->json();
        if (!is_array($data) || ($data['ok'] ?? false) !== true) {
            $err = is_array($data) ? (string) ($data['error'] ?? 'unknown error') : 'non-object RPC response';
            throw new RuntimeException("RPC call failed ({$this->status()}): {$err}");
        }
        return $data['result'] ?? null;
    }

    public function assertStatus(int $expected): self
    {
        if ($this->status() !== $expected) {
            throw new RuntimeException("Expected HTTP {$expected}, got {$this->status()}: " . substr($this->body(), 0, 300));
        }
        return $this;
    }

    public function assertOk(): self { return $this->assertStatus(200); }
    public function assertCreated(): self { return $this->assertStatus(201); }
    public function assertNoContent(): self { return $this->assertStatus(204); }
    public function assertUnauthorized(): self { return $this->assertStatus(401); }
    public function assertForbidden(): self { return $this->assertStatus(403); }
    public function assertNotFound(): self { return $this->assertStatus(404); }

    public function assertRedirect(?string $location = null): self
    {
        if ($this->status() < 300 || $this->status() >= 400) {
            throw new RuntimeException("Expected 3xx redirect, got HTTP {$this->status()}");
        }
        if ($location !== null && $this->header('Location') !== $location) {
            throw new RuntimeException("Expected redirect to '{$location}', got '" . ($this->header('Location') ?? '') . "'");
        }
        return $this;
    }

    public function assertHeader(string $name, ?string $expected = null): self
    {
        $actual = $this->header($name);
        if ($actual === null) {
            throw new RuntimeException("Expected response header '{$name}' to be present");
        }
        if ($expected !== null && !str_contains($actual, $expected)) {
            throw new RuntimeException("Expected header '{$name}' to contain '{$expected}', got '{$actual}'");
        }
        return $this;
    }

    public function assertSee(string $needle): self
    {
        if (!str_contains($this->body(), $needle)) {
            throw new RuntimeException("Expected response body to contain '{$needle}'");
        }
        return $this;
    }

    public function assertDontSee(string $needle): self
    {
        if (str_contains($this->body(), $needle)) {
            throw new RuntimeException("Did not expect response body to contain '{$needle}'");
        }
        return $this;
    }

    /**
     * Asserts that a dot-separated path in the JSON response matches `$expected`.
     */
    public function assertJsonPath(string $path, mixed $expected): self
    {
        $cur = $this->json();
        foreach (explode('.', $path) as $seg) {
            if (!is_array($cur) || !array_key_exists($seg, $cur)) {
                throw new RuntimeException("JSON path '{$path}' does not exist in response");
            }
            $cur = $cur[$seg];
        }
        if ($cur !== $expected) {
            throw new RuntimeException(
                "JSON path '{$path}' mismatch: expected " . json_encode($expected) . ', got ' . json_encode($cur),
            );
        }
        return $this;
    }

    public function assertRpcOk(): self
    {
        $this->assertOk();
        $this->rpcResult();
        return $this;
    }

    public function assertRpcError(?string $contains = null): self
    {
        $data = $this->json();
        if (!is_array($data) || ($data['ok'] ?? true) !== false) {
            throw new RuntimeException('Expected RPC call to fail, but it succeeded: ' . substr($this->body(), 0, 200));
        }
        if ($contains !== null && !str_contains((string) ($data['error'] ?? ''), $contains)) {
            throw new RuntimeException("Expected RPC error containing '{$contains}', got '" . ($data['error'] ?? '') . "'");
        }
        return $this;
    }
}
