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
