<?php

declare(strict_types=1);

namespace Lyn\Lsp;

/**
 * The php CLI binary to run child processes with (`php -l` for the analyzer's lint).
 *
 * Usually that is PHP_BINARY, the one running lyn. Under phpdbg (`phpdbg bin/lyn lsp`, or the coverage report
 * in tests/coverage.php) PHP_BINARY is phpdbg, whose flags mean other things (-l lists source instead of
 * linting, -S sets the SAPI name), so the php CLI installed next to it is used instead.
 * Same rule as Cli\Application's dev server.
 */
final class PhpCli
{
    public static function binary(): string
    {
        $cli = PHP_BINDIR . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php');
        return PHP_SAPI === 'phpdbg' && is_file($cli) ? $cli : PHP_BINARY;
    }
}
