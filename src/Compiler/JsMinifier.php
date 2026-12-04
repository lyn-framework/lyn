<?php

declare(strict_types=1);

namespace Lyn\Compiler;

/**
 * Makes the JavaScript Lyn compiles for components smaller before it is stored for the browser: whitespace
 * goes, except a space where two words or two + or - signs would run together. Strings are copied as they are.
 *
 * Only for code Lyn generates (JsEmitter and Client\Emitter): it ends every statement with a semicolon and
 * has no comments, template literals or regular expressions, so no newline or slash needs a second look.
 * It is not a general JavaScript minifier.
 */
final class JsMinifier
{
    public static function minify(string $js): string
    {
        $out = '';
        $len = strlen($js);
        $space = false;
        for ($i = 0; $i < $len; $i++) {
            $c = $js[$i];
            if ($c === ' ' || $c === "\n" || $c === "\t" || $c === "\r") {
                $space = true;
                continue;
            }
            if ($space && $out !== '' && self::needsSpace($out[strlen($out) - 1], $c)) {
                $out .= ' ';
            }
            $space = false;
            if ($c === '"' || $c === "'" || $c === '`') {
                $end = $i + 1;
                while ($end < $len && $js[$end] !== $c) {
                    $end += $js[$end] === '\\' ? 2 : 1;
                }
                $out .= substr($js, $i, $end - $i + 1);
                $i = $end;
                continue;
            }
            $out .= $c;
        }
        return $out;
    }

    private static function needsSpace(string $before, string $after): bool
    {
        $word = static fn (string $ch): bool => ctype_alnum($ch) || $ch === '_' || $ch === '$' || ord($ch) > 127;
        if ($word($before) && $word($after)) {
            return true;                                    // let x, return s, x in y
        }
        if (($before === '+' || $before === '-') && $before === $after) {
            return true;                                    // a - -b, a + ++b
        }
        return ctype_digit($before) && $after === '.';      // 1 .toString()
    }
}
