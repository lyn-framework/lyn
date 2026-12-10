<?php

declare(strict_types=1);

namespace Lyn\Validation;

use Lyn\Runtime\RpcError;

/**
 * Thrown when input validation fails. Extends RpcError with HTTP 422 and structured field errors,
 * so throwing it inside any server function or JSON endpoint returns a clean 422 response automatically.
 */
final class ValidationError extends RpcError
{
    /**
     * @param array<string, list<string>> $errors field => list of error messages
     */
    public function __construct(
        public readonly array $errors,
        string $message = '',
    ) {
        if ($message === '') {
            $first = self::firstMessage($errors);
            $count = count($errors);
            $message = $first !== null
                ? ($count > 1 ? "{$first} (and " . ($count - 1) . ' more ' . ($count - 1 === 1 ? 'error' : 'errors') . ')' : $first)
                : 'The given data was invalid.';
        }
        parent::__construct($message, 422, null, ['errors' => $errors]);
    }

    /** @return array<string, string> first error per field */
    public function firstByField(): array
    {
        $out = [];
        foreach ($this->errors as $field => $messages) {
            if (isset($messages[0])) {
                $out[$field] = $messages[0];
            }
        }
        return $out;
    }

    /** @param array<string, list<string>> $errors */
    private static function firstMessage(array $errors): ?string
    {
        foreach ($errors as $messages) {
            if (isset($messages[0])) {
                return $messages[0];
            }
        }
        return null;
    }
}
