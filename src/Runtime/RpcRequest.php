<?php

declare(strict_types=1);

namespace Lyn\Runtime;

/**
 * The parts of an HTTP request the RPC endpoint looks at.
 */
final readonly class RpcRequest
{
    /**
     * @param array<string, string> $headers lowercase header name => value
     */
    public function __construct(
        public string $method,
        public array $headers,
        public string $body,
    ) {
    }

    /** Builds the request from PHP's globals, reading at most $maxBodyBytes + 1 bytes of body. */
    public static function fromGlobals(int $maxBodyBytes): self
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
            } elseif ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $headers[strtolower(str_replace('_', '-', $key))] = $value;
            }
        }
        $body = (string) file_get_contents('php://input', false, null, 0, $maxBodyBytes + 1);

        return new self(strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')), $headers, $body);
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
