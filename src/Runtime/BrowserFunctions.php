<?php

declare(strict_types=1);

namespace Lyn\Runtime;

use RuntimeException;

/**
 * The PHP functions browser code calls (strlen, array_map, number_format, ...), sent with the components that
 * call them rather than in lyn.js. Compiled code names each one as __pe.php.<name>, so the page's component
 * code says exactly which it needs; those, and the ones they call, are taken from runtime/dist/php.json (built
 * from runtime/php.js, each one minified on its own) and put in front of the components as __pe.php.extend(...).
 */
final class BrowserFunctions
{
    /** @var array{params: string, helpers: array<string, string>, functions: array<string, string>, needs: array<string, list<string>>}|null */
    private static ?array $parsed = null;

    public static function path(): string
    {
        return BrowserRuntime::dir() . '/php.json';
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
        return '__pe.php.extend((' . $file['params'] . ')=>{' . implode('', $helpers) . 'return{' . implode(',', $functions) . '}});';
    }

    /** @return array{params: string, helpers: array<string, string>, functions: array<string, string>, needs: array<string, list<string>>} */
    public static function parsedData(): array
    {
        return self::parsed();
    }

    /** @return array{params: string, helpers: array<string, string>, functions: array<string, string>, needs: array<string, list<string>>} */
    private static function parsed(): array
    {
        $bundle = BrowserRuntime::frozenBundle();
        if ($bundle !== null && isset($bundle['php']['params'], $bundle['php']['functions'])) {
            return $bundle['php'];
        }
        if (self::$parsed !== null) {
            return self::$parsed;
        }
        $data = json_decode((string) @file_get_contents(self::path()), true);
        if (!is_array($data) || !is_string($data['params'] ?? null) || !is_array($data['functions'] ?? null)) {
            throw new RuntimeException('runtime/dist/php.json is missing or broken: run `npm run build`');
        }
        return self::$parsed = [
            'params' => $data['params'],
            'helpers' => $data['helpers'] ?? [],
            'functions' => $data['functions'],
            'needs' => $data['needs'] ?? [],
        ];
    }
}
