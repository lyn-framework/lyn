<?php

declare(strict_types=1);

namespace Lyn\Cache;

use UnexpectedValueException;

/** @internal */
final class Number
{
    /** $text + $by, refused when $text isn't a whole number or the sum doesn't fit one. */
    public static function add(string $text, int $by, string $key): int
    {
        $old = filter_var($text, FILTER_VALIDATE_INT);
        if ($old === false) {
            throw self::notANumber($key);
        }
        $new = $old + $by;
        if (!is_int($new)) {
            throw new UnexpectedValueException("The cache value '{$key}' can't grow further: it is the largest number PHP has");
        }
        return $new;
    }

    public static function notANumber(string $key): UnexpectedValueException
    {
        return new UnexpectedValueException("The cache value '{$key}' isn't a whole number, so nothing can be added to it");
    }
}
