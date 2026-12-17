<?php

declare(strict_types=1);

namespace Lyn\Http;

/** An HTTP response, kept as data so frameworks can convert it to their own. */
final readonly class Response
{
    /**
     * The order is (status, headers, body). Response::text() and Response::make() take the body first.
     *
     * @param array<string, string> $headers
     */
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
        ], \Lyn\Runtime\Json::encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * A plain-text response.
     *
     * @param array<string, string> $headers
     */
    public static function text(string $body, int $status = 200, array $headers = []): self
    {
        return self::make($body, 'text/plain; charset=utf-8', $status, $headers);
    }

    /**
     * Any body with its content type: Response::make($xml, 'application/rss+xml; charset=utf-8').
     *
     * @param array<string, string> $headers
     */
    public static function make(string $body, string $contentType = 'text/html; charset=utf-8', int $status = 200, array $headers = []): self
    {
        return new self($status, $headers + ['Content-Type' => $contentType, 'X-Content-Type-Options' => 'nosniff'], $body);
    }

    /** Sends it with PHP's header() and echo. */
    public function send(): void
    {
        http_response_code($this->status);
        // PHP's expose_php adds X-Powered-By: PHP/8.x.y, which tells anyone the exact version to look up
        if (!headers_sent()) {
            header_remove('X-Powered-By');
        }
        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}");
        }
        echo $this->body;
    }
}
