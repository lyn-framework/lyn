<?php

declare(strict_types=1);

namespace Lyn\Runtime;

/**
 * error_log() for text that holds what a visitor sent, such as the message of an exception that quotes their input.
 * One entry stays one line: a line break in it can't start an entry that never happened, and an escape sequence can't
 * hide or rewrite lines in the terminal of whoever reads the log.
 *
 * @internal
 */
final class ErrorLog
{
    public static function write(string $message): void
    {
        error_log(self::clean($message));
    }

    /** $text with its control characters shown as \n, \r, \t or \x1B. */
    public static function clean(string $text): string
    {
        // (also the C1 controls U+0080 to U+009F, two bytes in UTF-8, which terminals read as escapes too)
        return (string) preg_replace_callback(
            '/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]/',
            static fn (array $m): string => match ($m[0]) {
                "\n" => '\n',
                "\r" => '\r',
                "\t" => '\t',
                default => '\x' . strtoupper(bin2hex($m[0][-1])),
            },
            $text,
        );
    }
}
