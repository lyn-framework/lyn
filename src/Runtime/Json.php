<?php

declare(strict_types=1);

namespace Lyn\Runtime;

use JsonException;
use JsonSerializable;
use stdClass;

/**
 * JSON for what goes to the browser and API clients (state, server function results, endpoint responses): NAN,
 * INF and -INF become null, as JavaScript's JSON.stringify writes them, where json_encode() would fail.
 */
final class Json
{
    /**
     * json_encode() with JSON_THROW_ON_ERROR, writing NAN and INF as null.
     *
     * @throws JsonException for what JSON still can't hold (a resource, a recursive structure)
     */
    public static function encode(mixed $value, int $flags = 0): string
    {
        try {
            return json_encode($value, $flags | JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            if ($e->getCode() !== JSON_ERROR_INF_OR_NAN) {
                throw $e;
            }
            return json_encode(self::finite($value), $flags | JSON_THROW_ON_ERROR);
        }
    }

    /** $value with NAN, INF and -INF replaced by null, in arrays, stdClass and JsonSerializable values too. */
    public static function finite(mixed $value, int $depth = 0): mixed
    {
        if (is_float($value)) {
            return is_finite($value) ? $value : null;
        }
        if ($depth > 512) {
            return $value; // json_encode() refuses this depth anyway
        }
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                if (is_float($v) || is_array($v) || is_object($v)) {
                    $value[$k] = self::finite($v, $depth + 1);
                }
            }
            return $value;
        }
        if ($value instanceof JsonSerializable) {
            return self::finite($value->jsonSerialize(), $depth + 1);
        }
        if ($value instanceof stdClass) {
            $copy = new stdClass();
            foreach (get_object_vars($value) as $k => $v) {
                $copy->{$k} = self::finite($v, $depth + 1);
            }
            return $copy;
        }
        return $value;
    }
}
