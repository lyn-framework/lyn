<?php

declare(strict_types=1);

namespace Lyn\Runtime;

use RuntimeException;

/**
 * The PHP functions browser code calls (strlen, array_map, number_format, ...), sent with the components that
 * call them rather than in lyn.js. Compiled code names each one as __pe.php.<name>, so the page's component
 * code says exactly which it needs; those, and the ones they call, are cut from runtime/php.js and put in
 * front of the components as __pe.php.extend(...).
 */
final class BrowserFunctions
{
    /** @var array{params: string, helpers: array<string, string>, functions: array<string, string>, needs: array<string, list<string>>}|null */
    private static ?array $parsed = null;

    public static function path(): string
    {
        return dirname(__DIR__, 2) . '/runtime/php.js';
    }

    /** The code that defines what $componentJs calls, or '' when it calls none of them. */
    public static function for(string $componentJs): string
    {
        if (!str_contains($componentJs, '__pe.php.')) {
            return '';
        }
        $file = self::parsed();
        preg_match_all('/__pe\.php\.([A-Za-z_]\w*)/', $componentJs, $m);
        $wanted = array_values(array_filter(array_unique($m[1]), static fn (string $n): bool => isset($file['functions'][$n])));
        return $wanted === [] ? '' : self::code($wanted);
    }

    /** Every function (tests, and code that isn't compiled by Lyn). */
    public static function all(): string
    {
        return self::code(array_keys(self::parsed()['functions']));
    }

    /** @return list<string> the names runtime/php.js defines */
    public static function names(): array
    {
        return array_keys(self::parsed()['functions']);
    }

    /** @param list<string> $wanted */
    private static function code(array $wanted): string
    {
        $file = self::parsed();
        // Everything they need, in the file's order
        $todo = $wanted;
        $take = [];
        while ($todo !== []) {
            $name = array_pop($todo);
            if (isset($take[$name])) {
                continue;
            }
            $take[$name] = true;
            foreach ($file['needs'][$name] ?? [] as $dep) {
                $todo[] = $dep;
            }
        }
        $helpers = array_intersect_key($file['helpers'], $take);
        $functions = array_intersect_key($file['functions'], $take);

        $out = '__pe.php.extend(' . $file['params'] . " => {\n";
        foreach ($helpers as $code) {
            $out .= $code . "\n\n";
        }
        return $out . "  return {\n" . implode("\n", $functions) . "\n  };\n});";
    }

    /** @return array{params: string, helpers: array<string, string>, functions: array<string, string>, needs: array<string, list<string>>} */
    private static function parsed(): array
    {
        if (self::$parsed !== null) {
            return self::$parsed;
        }
        $source = @file_get_contents(self::path());
        if (!is_string($source) || !preg_match('/^\(\((\{[^}]*\})\) => \{$/m', $source, $p)) {
            throw new RuntimeException('runtime/php.js is missing or not in the expected shape');
        }
        $lines = preg_split('/\R/', $source) ?: [];

        $helpers = [];
        $functions = [];
        $current = null;
        $kind = null;
        foreach ($lines as $line) {
            if (preg_match('/^  function ([A-Za-z_]\w*)\(/', $line, $m)) {
                [$kind, $current] = ['helper', $m[1]];
                $helpers[$current] = $line;
                continue;
            }
            if ($kind === 'helper') {
                $helpers[$current] .= "\n" . $line;
                if ($line === '  }') {
                    [$kind, $current] = [null, null];
                }
                continue;
            }
            if (preg_match('/^    ([A-Za-z_]\w*)(?:\(|,$|: )/', $line, $m)) {
                [$kind, $current] = ['function', $m[1]];
                $functions[$current] = $line;
                continue;
            }
            if ($kind === 'function') {
                if ($line === '  };' || str_starts_with($line, '    // ')) {
                    [$kind, $current] = [null, null];
                    continue;
                }
                $functions[$current] .= "\n" . $line;
            }
        }
        foreach ($functions as $name => $code) {
            $functions[$name] = rtrim($code);
        }

        // What each one calls: other functions as php.name, helpers by name
        $needs = [];
        foreach ($helpers + $functions as $name => $code) {
            $deps = [];
            preg_match_all('/\bphp\.([A-Za-z_]\w*)/', $code, $m);
            foreach ($m[1] as $called) {
                if ($called !== $name && isset($functions[$called])) {
                    $deps[] = $called;
                }
            }
            foreach (array_keys($helpers) as $helper) {
                if ($helper !== $name && preg_match('/(?<![\w$.])' . preg_quote($helper, '/') . '\b/', $code)) {
                    $deps[] = $helper;
                }
            }
            $needs[$name] = array_values(array_unique($deps));
        }
        return self::$parsed = ['params' => '(' . $p[1] . ')', 'helpers' => $helpers, 'functions' => $functions, 'needs' => $needs];
    }
}
