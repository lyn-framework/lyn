<?php

declare(strict_types=1);

namespace Lyn\Tests;

use RuntimeException;

final class Assert
{
    /** The php binary, for scripts and servers the tests start (under tests/coverage.php, PHP_BINARY is phpdbg). */
    public static function php(): string
    {
        $php = getenv('LYN_PHP');
        return is_string($php) && $php !== '' ? $php : PHP_BINARY;
    }

    /**
     * The command to run a PHP script with, escaped for a shell: under tests/coverage.php, phpdbg recording the
     * lines the script runs.
     */
    public static function phpCommand(): string
    {
        $dir = getenv('LYN_PHP_COVERAGE');
        if (!is_string($dir) || $dir === '') {
            return escapeshellarg(PHP_BINARY);
        }
        $done = $dir . '/done-' . bin2hex(random_bytes(6));
        return 'LYN_COVERAGE_DONE=' . escapeshellarg($done) . ' sh ' . escapeshellarg(__DIR__ . '/coverage-run.sh') . ' '
            . getenv('LYN_PHPDBG') . ' -qrr ' . escapeshellarg(__DIR__ . '/coverage-prepend.php');
    }

    public static int $assertions = 0;

    public static function true(bool $condition, string $message = 'Expected true'): void
    {
        self::$assertions++;
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    public static function same(mixed $expected, mixed $actual, string $message = ''): void
    {
        self::$assertions++;
        if ($expected !== $actual) {
            $expStr = var_export($expected, true);
            $actStr = var_export($actual, true);
            $prefix = $message !== '' ? "{$message}: " : '';
            throw new RuntimeException("{$prefix}Expected {$expStr}, got {$actStr}");
        }
    }

    public static function contains(string $needle, string $haystack, string $message = ''): void
    {
        self::$assertions++;
        if (!str_contains($haystack, $needle)) {
            $prefix = $message !== '' ? "{$message}: " : '';
            throw new RuntimeException("{$prefix}Expected to find '{$needle}' in:\n{$haystack}");
        }
    }

    public static function notContains(string $needle, string $haystack, string $message = ''): void
    {
        self::$assertions++;
        if (str_contains($haystack, $needle)) {
            $prefix = $message !== '' ? "{$message}: " : '';
            throw new RuntimeException("{$prefix}Did not expect to find '{$needle}' in:\n{$haystack}");
        }
    }

    /** $fn must throw, with $fragment in the message. */
    public static function throws(callable $fn, string $fragment, string $message = ''): void
    {
        self::$assertions++;
        try {
            $fn();
        } catch (\Throwable $e) {
            if (!str_contains($e->getMessage(), $fragment)) {
                throw new RuntimeException(($message !== '' ? "{$message}: " : '') . "Expected an exception containing '{$fragment}', got: {$e->getMessage()}");
            }
            return;
        }
        throw new RuntimeException(($message !== '' ? "{$message}: " : '') . "Expected an exception containing '{$fragment}'");
    }

    public static function matches(string $pattern, string $actual, string $message = ''): void
    {
        self::$assertions++;
        if (preg_match($pattern, $actual) !== 1) {
            throw new RuntimeException(($message !== '' ? "{$message}: " : '') . "Expected to match {$pattern}:\n{$actual}");
        }
    }
}
