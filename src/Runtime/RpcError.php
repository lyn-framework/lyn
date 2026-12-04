<?php

declare(strict_types=1);

namespace Lyn\Runtime;

use RuntimeException;
use Throwable;

/**
 * Throw from a server function to send a message to the browser, for example a validation error:
 *
 *     throw new RpcError('Name is required');
 *
 * Its message reaches the browser as-is (other exceptions are hidden unless debug mode is on), so never put
 * secrets in it. In the browser, the awaited call throws an Error with this message, a `status` property and,
 * if given, a `data` property (for example validation errors by field):
 *
 *     throw new RpcError('Check the form', 422, data: ['email' => 'Email is taken']);
 */
class RpcError extends RuntimeException
{
    /**
     * @param array<array-key, mixed>|null $data sent to the browser as-is (must be JSON-encodable)
     */
    public function __construct(
        string $message,
        public readonly int $status = 400,
        ?Throwable $previous = null,
        public readonly ?array $data = null,
    ) {
        if ($status < 400 || $status > 599) {
            throw new \InvalidArgumentException('RpcError status must be an HTTP error code (400-599)');
        }
        parent::__construct($message, 0, $previous);
    }
}
