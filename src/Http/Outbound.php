<?php

declare(strict_types=1);

namespace Lyn\Http;

use InvalidArgumentException;

/**
 * Stream context settings for the requests Lyn makes to other servers (OAuth providers, S3, mail APIs, Mercure,
 * other services of the mesh): TLS certificates checked against the host name whatever php.ini says, a timeout,
 * and no redirects. PHP's http wrapper follows redirects by default and sends the same headers (Authorization,
 * API keys, signatures) to wherever the redirect points; an API Lyn talks to answers where it was asked.
 *
 * @internal
 */
final class Outbound
{
    /**
     * @param array<string, string> $headers
     * @return array{http: array<string, mixed>, ssl: array<string, mixed>}
     * @throws InvalidArgumentException for a header name or value with CR, LF or NUL (it would add headers)
     */
    public static function options(string $method, array $headers, string $body, float $timeout): array
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $name = (string) $name;
            $value = (string) $value;
            if (preg_match('/[\r\n\0]/', $name . $value) === 1 || preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/', $name) !== 1) {
                throw new InvalidArgumentException("Invalid outgoing HTTP header '" . substr(addcslashes($name, "\r\n\0"), 0, 60) . "'");
            }
            $lines[] = "{$name}: {$value}";
        }
        return [
            'http' => [
                'method' => $method,
                'header' => $lines === [] ? '' : implode("\r\n", $lines) . "\r\n",
                'content' => $body,
                'timeout' => $timeout,
                'ignore_errors' => true,
                'follow_location' => 0,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
            ],
        ];
    }

    /**
     * @param array<string, string> $headers
     * @return resource
     */
    public static function context(string $method, array $headers, string $body, float $timeout)
    {
        return stream_context_create(self::options($method, $headers, $body, $timeout));
    }
}
