<?php

declare(strict_types=1);

namespace Lyn\Laravel;

use Lyn\Runtime\RpcError;
use Throwable;

/**
 * Turns Laravel's "you can't do that" exceptions, thrown inside server functions, into responses the
 * browser receives as messages: validation errors (422, with the errors by field in `data.errors`),
 * unauthenticated (401), unauthorized (403), model not found (404) and abort(4xx).
 * Everything else stays an unexpected error: logged, and hidden from the browser unless debug is on.
 */
final class ExceptionMapper
{
    public static function toRpcError(Throwable $e): ?RpcError
    {
        if ($e instanceof \Illuminate\Validation\ValidationException) {
            return new RpcError($e->getMessage(), self::status($e->status ?? 422, 422), $e, ['errors' => $e->errors()]);
        }
        if ($e instanceof \Illuminate\Auth\AuthenticationException) {
            return new RpcError('Unauthenticated.', 401, $e);
        }
        if ($e instanceof \Illuminate\Auth\Access\AuthorizationException) {
            $status = method_exists($e, 'status') ? ($e->status() ?? 403) : 403;
            return new RpcError($e->getMessage() !== '' ? $e->getMessage() : 'This action is unauthorized.', self::status($status, 403), $e);
        }
        if ($e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException) {
            return new RpcError('Not found.', 404, $e);
        }
        if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
            $status = $e->getStatusCode();
            if ($status >= 400 && $status < 500) {
                $message = $e->getMessage() !== '' ? $e->getMessage() : (\Symfony\Component\HttpFoundation\Response::$statusTexts[$status] ?? 'Request refused');
                return new RpcError($message, $status, $e);
            }
        }
        return null;
    }

    private static function status(int $status, int $fallback): int
    {
        return $status >= 400 && $status <= 599 ? $status : $fallback;
    }
}
