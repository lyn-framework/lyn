<?php

declare(strict_types=1);

namespace Lyn\Compiler\Client;

/**
 * PHP functions that Lyn can run in the browser. Each one is implemented with PHP semantics in
 * runtime/php.js as __pe.php.<name>, and a page gets only the ones its components call (BrowserFunctions).
 *
 * Entry: [min args, max args (-1 = any), return type, callable-arg positions, mutates first arg]
 * Return types: num, str, bool, arr, any.
 */
final class Builtins
{
    /** @var array<string, array{0: int, 1: int, 2: string, 3: list<int>, 4: bool}> */
    public const FUNCTIONS = [
        // Strings
        'strlen' => [1, 1, 'num', [], false],
        'mb_strlen' => [1, 2, 'num', [], false],
        'trim' => [1, 2, 'str', [], false],
        'ltrim' => [1, 2, 'str', [], false],
        'rtrim' => [1, 2, 'str', [], false],
        'strtolower' => [1, 1, 'str', [], false],
        'strtoupper' => [1, 1, 'str', [], false],
        'mb_strtolower' => [1, 2, 'str', [], false],
        'mb_strtoupper' => [1, 2, 'str', [], false],
        'ucfirst' => [1, 1, 'str', [], false],
        'lcfirst' => [1, 1, 'str', [], false],
        'ucwords' => [1, 2, 'str', [], false],
        'urlencode' => [1, 1, 'str', [], false],
        'rawurlencode' => [1, 1, 'str', [], false],
        'http_build_query' => [1, 1, 'str', [], false],
        'str_contains' => [2, 2, 'bool', [], false],
        'str_starts_with' => [2, 2, 'bool', [], false],
        'str_ends_with' => [2, 2, 'bool', [], false],
        'str_replace' => [3, 3, 'any', [], false],
        'str_repeat' => [2, 2, 'str', [], false],
        'str_pad' => [2, 4, 'str', [], false],
        'str_split' => [1, 2, 'arr', [], false],
        'substr' => [2, 3, 'str', [], false],
        'mb_substr' => [2, 4, 'str', [], false],
        'mb_str_split' => [1, 3, 'arr', [], false],
        'strpos' => [2, 3, 'any', [], false],
        'mb_strpos' => [2, 4, 'any', [], false],
        'stripos' => [2, 3, 'any', [], false],
        'strrev' => [1, 1, 'str', [], false],
        'strcmp' => [2, 2, 'num', [], false],
        'strcasecmp' => [2, 2, 'num', [], false],
        'substr_count' => [2, 2, 'num', [], false],
        'implode' => [1, 2, 'str', [], false],
        'join' => [1, 2, 'str', [], false],
        'explode' => [2, 3, 'arr', [], false],
        'sprintf' => [1, -1, 'str', [], false],
        'number_format' => [1, 4, 'str', [], false],
        'htmlspecialchars' => [1, 4, 'str', [], false],
        'nl2br' => [1, 2, 'str', [], false],
        // Conversion and type checks
        'strval' => [1, 1, 'str', [], false],
        'intval' => [1, 2, 'num', [], false],
        'floatval' => [1, 1, 'num', [], false],
        'boolval' => [1, 1, 'bool', [], false],
        'json_encode' => [1, 2, 'str', [], false],
        'json_decode' => [1, 4, 'any', [], false],
        'is_numeric' => [1, 1, 'bool', [], false],
        'is_string' => [1, 1, 'bool', [], false],
        'is_int' => [1, 1, 'bool', [], false],
        'is_integer' => [1, 1, 'bool', [], false],
        'is_float' => [1, 1, 'bool', [], false],
        'is_bool' => [1, 1, 'bool', [], false],
        'is_array' => [1, 1, 'bool', [], false],
        'is_null' => [1, 1, 'bool', [], false],
        'is_scalar' => [1, 1, 'bool', [], false],
        // Arrays
        'count' => [1, 2, 'num', [], false],
        'sizeof' => [1, 2, 'num', [], false],
        'array_map' => [2, -1, 'arr', [0], false],
        'array_filter' => [1, 2, 'arr', [1], false],
        'array_reduce' => [2, 3, 'any', [1], false],
        'array_values' => [1, 1, 'arr', [], false],
        'array_keys' => [1, 3, 'arr', [], false],
        'array_merge' => [0, -1, 'arr', [], false],
        'array_slice' => [2, 4, 'arr', [], false],
        'array_reverse' => [1, 2, 'arr', [], false],
        'array_sum' => [1, 1, 'num', [], false],
        'array_product' => [1, 1, 'num', [], false],
        'array_unique' => [1, 1, 'arr', [], false],
        'array_search' => [2, 3, 'any', [], false],
        'in_array' => [2, 3, 'bool', [], false],
        'array_key_exists' => [2, 2, 'bool', [], false],
        'key_exists' => [2, 2, 'bool', [], false],
        'array_column' => [2, 3, 'arr', [], false],
        'array_fill' => [3, 3, 'arr', [], false],
        'array_chunk' => [2, 3, 'arr', [], false],
        'array_diff' => [2, -1, 'arr', [], false],
        'array_intersect' => [2, -1, 'arr', [], false],
        'array_flip' => [1, 1, 'arr', [], false],
        'array_count_values' => [1, 1, 'arr', [], false],
        'array_combine' => [2, 2, 'arr', [], false],
        'array_key_first' => [1, 1, 'any', [], false],
        'array_key_last' => [1, 1, 'any', [], false],
        'array_is_list' => [1, 1, 'bool', [], false],
        'range' => [2, 3, 'arr', [], false],
        'array_push' => [1, -1, 'num', [], true],
        'array_pop' => [1, 1, 'any', [], true],
        'array_shift' => [1, 1, 'any', [], true],
        'array_unshift' => [1, -1, 'num', [], true],
        'sort' => [1, 2, 'bool', [], true],
        'rsort' => [1, 2, 'bool', [], true],
        'usort' => [2, 2, 'bool', [1], true],
        // Math
        'min' => [1, -1, 'any', [], false],
        'max' => [1, -1, 'any', [], false],
        'abs' => [1, 1, 'num', [], false],
        'round' => [1, 2, 'num', [], false],
        'floor' => [1, 1, 'num', [], false],
        'ceil' => [1, 1, 'num', [], false],
        'intdiv' => [2, 2, 'num', [], false],
        'fmod' => [2, 2, 'num', [], false],
        'sqrt' => [1, 1, 'num', [], false],
        'pow' => [2, 2, 'num', [], false],
        'pi' => [0, 0, 'num', [], false],
        'rand' => [0, 2, 'num', [], false],
        'mt_rand' => [0, 2, 'num', [], false],
        'random_int' => [2, 2, 'num', [], false],
        'time' => [0, 0, 'num', [], false],
        // UI Z-Index layer manager
        'z_index' => [0, 2, 'num', [], false],
        'z_index_next' => [0, 1, 'num', [], false],
        'z_index_current' => [0, 1, 'num', [], false],
        'z_index_release' => [2, 2, 'bool', [], false],
        // Granular RBAC permissions
        'is_allowed' => [1, 1, 'bool', [], false],
        'isallowed' => [1, 1, 'bool', [], false],
    ];

    /** Different PHP names for the same function. */
    public const ALIASES = [
        'sizeof' => 'count',
        'join' => 'implode',
        'key_exists' => 'array_key_exists',
        'is_integer' => 'is_int',
        'mt_rand' => 'rand',
        'isallowed' => 'is_allowed',
    ];

    /** Functions that can return something else for the same arguments. */
    public const IMPURE = ['rand', 'mt_rand', 'random_int', 'time', 'z_index_next', 'z_index_current', 'z_index_release', 'is_allowed', 'isallowed'];

    /** PHP constants usable in browser code, with their JS value. */
    public const CONSTANTS = [
        'PHP_EOL' => '"\n"',
        'PHP_INT_MAX' => 'Number.MAX_SAFE_INTEGER',
        'PHP_INT_MIN' => 'Number.MIN_SAFE_INTEGER',
        'PHP_FLOAT_EPSILON' => 'Number.EPSILON',
        'PHP_FLOAT_MAX' => 'Number.MAX_VALUE',
        'M_PI' => 'Math.PI',
        'M_E' => 'Math.E',
        'SORT_REGULAR' => '0',
        'SORT_NUMERIC' => '1',
        'SORT_STRING' => '2',
        'COUNT_RECURSIVE' => '1',
        'JSON_PRETTY_PRINT' => '128',
        'JSON_THROW_ON_ERROR' => '4194304',
        'JSON_UNESCAPED_UNICODE' => '256',
        'JSON_UNESCAPED_SLASHES' => '64',
        'ENT_QUOTES' => '3',
        'STR_PAD_RIGHT' => '1',
        'STR_PAD_LEFT' => '0',
        'STR_PAD_BOTH' => '2',
    ];

    /** Browser globals that event handlers may use directly. */
    public const JS_GLOBALS = [
        'window', 'document', 'console', 'navigator', 'location', 'history',
        'localStorage', 'sessionStorage', 'Math', 'JSON', 'Date', 'Number', 'String', 'Boolean',
        'Array', 'Object', 'Promise', 'URL', 'URLSearchParams', 'Intl', 'Error',
    ];

    /** Browser functions that event handlers may call directly. */
    public const JS_FUNCTIONS = [
        'alert', 'confirm', 'prompt', 'setTimeout', 'clearTimeout', 'setInterval', 'clearInterval',
        'requestAnimationFrame', 'queueMicrotask', 'structuredClone', 'fetch',
        'encodeURIComponent', 'decodeURIComponent', 'parseInt', 'parseFloat', 'isNaN', 'isFinite',
    ];

    /** @return array{0: int, 1: int, 2: string, 3: list<int>, 4: bool}|null */
    public static function get(string $lowerName): ?array
    {
        return self::FUNCTIONS[$lowerName] ?? null;
    }

    public static function jsName(string $lowerName): string
    {
        return self::ALIASES[$lowerName] ?? $lowerName;
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::FUNCTIONS);
    }
}
