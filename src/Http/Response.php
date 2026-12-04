<?php

declare(strict_types=1);

namespace Lyn\Http;

/** An HTTP response, kept as data so frameworks can convert it to their own. */
final readonly class Response
{
    /** @param array<string, string> $headers */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body,
    ) {
    }

    /**
     * A JSON response. Return one from a JSON endpoint to choose the status or add headers.
     *
     * @param array<string, string> $headers
     * @throws \JsonException when $data can't be encoded
     */
    public static function json(mixed $data, int $status = 200, array $headers = []): self
    {
        return new self($status, $headers + [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** Sends it with PHP's header() and echo. */
    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}");
        }
        echo $this->body;
    }
}
