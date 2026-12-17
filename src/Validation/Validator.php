<?php

declare(strict_types=1);

namespace Lyn\Validation;

use Closure;
use InvalidArgumentException;
use Lyn\Db\Db;

/**
 * Hardened declarative validator. Returns ONLY the validated subset of data (preventing mass assignment)
 * and throws ValidationError (HTTP 422 RpcError) on failure.
 *
 *     $clean = Validator::validate($input, [
 *         'email' => 'required|email|unique:users,email',
 *         'password' => 'required|string|min:8|confirmed',
 *         'role' => 'sometimes|in:member,admin',
 *     ]);
 */
final class Validator
{
    /**
     * Validates $data against $rules and returns only the validated fields.
     *
     * @param array<string, mixed> $data
     * @param array<string, string|list<string|Closure>> $rules
     * @param array<string, string> $messages custom messages keyed by "field.rule" or "field"
     * @return array<string, mixed>
     * @throws ValidationError
     */
    public static function validate(array $data, array $rules, array $messages = []): array
    {
        [$validated, $errors] = self::check($data, $rules, $messages);
        if ($errors !== []) {
            throw new ValidationError($errors);
        }
        return $validated;
    }

    /**
     * Validates without throwing, returning [$validated, $errors].
     *
     * @param array<string, mixed> $data
     * @param array<string, string|list<string|Closure>> $rules
     * @param array<string, string> $messages
     * @return array{0: array<string, mixed>, 1: array<string, list<string>>}
     */
    public static function check(array $data, array $rules, array $messages = []): array
    {
        $errors = [];
        $validated = [];

        foreach ($rules as $field => $fieldRules) {
            $ruleList = is_string($fieldRules) ? self::splitRules($fieldRules) : $fieldRules;
            $isNullable = self::hasRule($ruleList, 'nullable');
            $isSometimes = self::hasRule($ruleList, 'sometimes');
            $isRequired = self::hasRule($ruleList, 'required');
            // With a numeric type rule, min/max/between compare the number: form input is always a string,
            // and "999" is only 3 characters long
            $isNumeric = self::hasRule($ruleList, 'int') || self::hasRule($ruleList, 'integer')
                || self::hasRule($ruleList, 'numeric') || self::hasRule($ruleList, 'float');
            $isArray = self::hasRule($ruleList, 'array');

            $gaps = [];
            $expandedFields = str_contains($field, '*')
                ? self::expandWildcard($data, $field, $gaps)
                : [$field];

            // items.*.qty => required means there must be items to check: a missing `items`, or a value where a
            // list should be, would otherwise expand to nothing and pass
            if ($isRequired && !$isSometimes) {
                foreach ($gaps as [$path, $present]) {
                    $msg = $messages["{$path}.required"] ?? $messages["{$field}.required"]
                        ?? ($present ? "The {$path} field must be an array." : "The {$path} field is required.");
                    if (!in_array($msg, $errors[$path] ?? [], true)) {
                        $errors[$path][] = $msg;
                    }
                }
            }

            foreach ($expandedFields as $target) {
                [$present, $value] = self::getByDot($data, $target);

                if ($isSometimes && !$present) {
                    continue;
                }

                if ($present) {
                    self::setByDot($validated, $target, $value);
                }

                if ($isNullable && ($value === null || $value === '')) {
                    continue;
                }

                if (!$isRequired && (!$present || $value === null || $value === '')) {
                    continue;
                }

                foreach ($ruleList as $rule) {
                    if ($rule instanceof Closure) {
                        $failMsg = null;
                        $fail = static function (string $msg) use (&$failMsg): void {
                            $failMsg = $msg;
                        };
                        $res = $rule($target, $value, $fail, $data);
                        if ($failMsg !== null) {
                            $errors[$target][] = $failMsg;
                        } elseif (is_string($res)) {
                            $errors[$target][] = $res;
                        } elseif ($res === false) {
                            $errors[$target][] = $messages[$target] ?? "The {$target} field is invalid.";
                        }
                        continue;
                    }

                    [$ruleName, $param] = self::parseRule((string) $rule);
                    if ($ruleName === 'nullable' || $ruleName === 'sometimes') {
                        continue;
                    }

                    $err = self::evaluateRule($ruleName, $param, $target, $present, $value, $data, $isNumeric, $isArray);
                    if ($err !== null) {
                        $custom = $messages["{$target}.{$ruleName}"] ?? $messages["{$field}.{$ruleName}"] ?? $messages[$target] ?? null;
                        $errors[$target][] = $custom ?? $err;
                        if ($ruleName === 'required') {
                            break; // don't pile on type/min errors when required failed
                        }
                    }
                }
            }
        }

        return [$validated, $errors];
    }

    /**
     * Splits 'required|regex:/^(a|b)$/i|max:5' into rules. A | between a regex's delimiters belongs to the
     * pattern; the first | after the closing delimiter (and any modifiers) ends the rule, so the rules after
     * it still run. A pattern with no closing delimiter takes the rest of the string, as it always did.
     *
     * @return list<string>
     */
    private static function splitRules(string $rules): array
    {
        $parts = [];
        $len = strlen($rules);
        $i = 0;
        while ($i < $len) {
            $end = self::ruleEnd($rules, $i);
            $part = trim(substr($rules, $i, $end - $i));
            if ($part !== '') {
                $parts[] = $part;
            }
            $i = $end + 1;
        }
        return $parts;
    }

    /** Index of the | that ends the rule starting at $start (or the string's length). */
    private static function ruleEnd(string $rules, int $start): int
    {
        $len = strlen($rules);
        $i = $start;
        while ($i < $len && ctype_space($rules[$i])) {
            $i++;
        }
        if (strncasecmp(substr($rules, $i, 6), 'regex:', 6) === 0) {
            $close = self::regexEnd($rules, $i + 6);
            if ($close === null) {
                return $len;
            }
            $i = $close + 1;
        }
        $pipe = strpos($rules, '|', $i);
        return $pipe === false ? $len : $pipe;
    }

    /** Index of the delimiter closing the pattern that opens at $i, following PHP's own delimiter rules. */
    private static function regexEnd(string $rules, int $i): ?int
    {
        $len = strlen($rules);
        if ($i >= $len) {
            return null;
        }
        $open = $rules[$i];
        if (ctype_alnum($open) || ctype_space($open) || $open === '\\') {
            return null;
        }
        $close = ['(' => ')', '[' => ']', '{' => '}', '<' => '>'][$open] ?? $open;
        $depth = 1;
        for ($j = $i + 1; $j < $len; $j++) {
            $ch = $rules[$j];
            if ($ch === '\\') {
                $j++; // an escaped character never closes the pattern
            } elseif ($ch === $close && --$depth === 0) {
                return $j;
            } elseif ($ch === $open && $close !== $open) {
                $depth++;
            }
        }
        return null;
    }

    /** @param list<string|Closure> $rules */
    private static function hasRule(array $rules, string $name): bool
    {
        foreach ($rules as $r) {
            if (is_string($r) && strtolower(trim(explode(':', $r, 2)[0])) === $name) {
                return true;
            }
        }
        return false;
    }

    /** @return array{0: string, 1: ?string} */
    private static function parseRule(string $rule): array
    {
        $colon = strpos($rule, ':');
        if ($colon === false) {
            return [strtolower(trim($rule)), null];
        }
        return [strtolower(trim(substr($rule, 0, $colon))), substr($rule, $colon + 1)];
    }

    /** @param array<string, mixed> $data */
    private static function evaluateRule(
        string $rule,
        ?string $param,
        string $field,
        bool $present,
        mixed $value,
        array $data,
        bool $isNumeric = false,
        bool $isArray = false,
    ): ?string
    {
        return match ($rule) {
            'required' => (!$present || $value === null || (is_string($value) && trim($value) === '') || $value === [])
                ? "The {$field} field is required."
                : null,
            'string' => is_string($value) ? null : "The {$field} field must be a string.",
            'int', 'integer' => (is_int($value) || (is_string($value) && preg_match('/^-?\d+\z/', $value) === 1))
                ? null
                : "The {$field} field must be an integer.",
            'float', 'numeric' => (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)))
                ? null
                : "The {$field} field must be a number.",
            'bool', 'boolean' => (is_bool($value) || in_array($value, [0, 1, '0', '1', 'true', 'false'], true))
                ? null
                : "The {$field} field must be a boolean.",
            'array' => is_array($value) ? null : "The {$field} field must be an array.",
            'email' => (is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false)
                ? null
                : "The {$field} field must be a valid email address.",
            'url' => (is_string($value) && filter_var($value, FILTER_VALIDATE_URL) !== false && preg_match('/^https?:\/\//i', $value) === 1)
                ? null
                : "The {$field} field must be a valid URL.",
            'uuid' => (is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i', $value) === 1)
                ? null
                : "The {$field} field must be a valid UUID.",
            'ip' => (is_string($value) && filter_var($value, FILTER_VALIDATE_IP) !== false)
                ? null
                : "The {$field} field must be a valid IP address.",
            'alpha' => (is_string($value) && preg_match('/^[\pL\pM]+\z/u', $value) === 1)
                ? null
                : "The {$field} field may only contain letters.",
            'alpha_num' => (is_string($value) && preg_match('/^[\pL\pM\pN]+\z/u', $value) === 1)
                ? null
                : "The {$field} field may only contain letters and numbers.",
            'slug' => (is_string($value) && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*\z/', $value) === 1)
                ? null
                : "The {$field} field must be a valid slug.",
            // (strtotime() takes time that grows with the square of some long texts)
            // (a date that doesn't exist, 2026-02-30, is one strtotime() would move on to March: date_parse() warns)
            'date' => (is_string($value) && strlen($value) <= 100 && strtotime($value) !== false && date_parse($value)['warning_count'] === 0)
                ? null
                : "The {$field} field must be a valid date.",
            'min' => self::checkMin($field, self::measure($value, $isNumeric, $isArray), (float) $param),
            'max' => self::checkMax($field, self::measure($value, $isNumeric, $isArray), (float) $param),
            'between' => self::checkBetween($field, self::measure($value, $isNumeric, $isArray), (string) $param),
            'in' => is_scalar($value) && in_array((string) $value, array_map('trim', explode(',', (string) $param)), true)
                ? null
                : "The selected {$field} is invalid.",
            'not_in' => is_scalar($value) && !in_array((string) $value, array_map('trim', explode(',', (string) $param)), true)
                ? null
                : "The selected {$field} is invalid.",
            'regex' => (is_string($value) && $param !== null && @preg_match($param, $value) === 1)
                ? null
                : "The {$field} field format is invalid.",
            'confirmed' => (self::getByDot($data, $field . '_confirmation')[1] === $value)
                ? null
                : "The {$field} confirmation does not match.",
            'same' => (self::getByDot($data, (string) $param)[1] === $value)
                ? null
                : "The {$field} and {$param} must match.",
            'different' => (self::getByDot($data, (string) $param)[1] !== $value)
                ? null
                : "The {$field} and {$param} must be different.",
            'unique' => self::checkUnique($field, $value, (string) $param),
            'exists' => self::checkExists($field, $value, (string) $param),
            default => throw new InvalidArgumentException("Unknown validation rule: '{$rule}'"),
        };
    }

    /**
     * What min, max and between compare: [size, 'number'|'string'|'array'], or [null, 'skip'] when the type
     * rule has already failed, or null when the value can't be sized.
     *
     * @return array{0: int|float|null, 1: string}|null
     */
    private static function measure(mixed $value, bool $isNumeric, bool $isArray): ?array
    {
        if (is_int($value) || is_float($value)) {
            return [$value, 'number'];
        }
        if (is_string($value)) {
            if ($isNumeric) {
                return is_numeric($value) ? [$value + 0, 'number'] : [null, 'skip'];
            }
            return [self::length($value), 'string'];
        }
        // Only a field declared `array` is sized by its item count: otherwise `required|min:8` on a password
        // would accept a list of eight values sent as password[]=
        if (is_array($value) && $isArray) {
            return [count($value), 'array'];
        }
        return null;
    }

    /** @param array{0: int|float|null, 1: string}|null $size */
    private static function checkMin(string $field, ?array $size, float $min): ?string
    {
        if ($size === null) {
            return "The {$field} field must be a single value of at least {$min}.";
        }
        return match (true) {
            $size[1] === 'skip', $size[0] >= $min => null,
            $size[1] === 'string' => "The {$field} field must be at least " . (int) $min . ' characters.',
            $size[1] === 'array' => "The {$field} field must have at least " . (int) $min . ' items.',
            default => "The {$field} field must be at least {$min}.",
        };
    }

    /** @param array{0: int|float|null, 1: string}|null $size */
    private static function checkMax(string $field, ?array $size, float $max): ?string
    {
        if ($size === null) {
            return "The {$field} field must be a single value of at most {$max}.";
        }
        return match (true) {
            $size[1] === 'skip', $size[0] <= $max => null,
            $size[1] === 'string' => "The {$field} field may not be greater than " . (int) $max . ' characters.',
            $size[1] === 'array' => "The {$field} field may not have more than " . (int) $max . ' items.',
            default => "The {$field} field may not be greater than {$max}.",
        };
    }

    /** @param array{0: int|float|null, 1: string}|null $size */
    private static function checkBetween(string $field, ?array $size, string $param): ?string
    {
        $parts = array_map('trim', explode(',', $param));
        if (count($parts) !== 2) {
            throw new InvalidArgumentException("Rule 'between' requires two numbers: between:min,max");
        }
        $min = (float) $parts[0];
        $max = (float) $parts[1];
        if (self::checkMin($field, $size, $min) !== null || self::checkMax($field, $size, $max) !== null) {
            return "The {$field} field must be between {$parts[0]} and {$parts[1]}.";
        }
        return null;
    }

    /** Length in characters. ext-mbstring is only suggested, so without it count UTF-8 characters, not bytes. */
    private static function length(string $value): int
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($value, 'UTF-8');
        }
        $count = preg_match_all('/./su', $value);
        return $count === false ? strlen($value) : $count; // invalid UTF-8: fall back to bytes
    }

    private static function checkUnique(string $field, mixed $value, string $param): ?string
    {
        $parts = array_map('trim', explode(',', $param));
        $table = $parts[0] ?? '';
        $column = $parts[1] ?? $field;
        $exceptId = $parts[2] ?? null;
        $idCol = $parts[3] ?? 'id';

        $q = Db::table($table)->where($column, $value);
        if ($exceptId !== null && $exceptId !== '') {
            $q = $q->where($idCol, '!=', $exceptId);
        }
        return $q->exists() ? "The {$field} has already been taken." : null;
    }

    private static function checkExists(string $field, mixed $value, string $param): ?string
    {
        $parts = array_map('trim', explode(',', $param));
        $table = $parts[0] ?? '';
        $column = $parts[1] ?? $field;

        return Db::table($table)->where($column, $value)->exists()
            ? null
            : "The selected {$field} is invalid.";
    }

    /**
     * @param array<string, mixed> $data
     * @return array{0: bool, 1: mixed}
     */
    private static function getByDot(array $data, string $path): array
    {
        if (array_key_exists($path, $data)) {
            return [true, $data[$path]];
        }
        $segments = explode('.', $path);
        $cur = $data;
        foreach ($segments as $seg) {
            if (!is_array($cur) || !array_key_exists($seg, $cur)) {
                return [false, null];
            }
            $cur = $cur[$seg];
        }
        return [true, $cur];
    }

    /** @param array<string, mixed> $target */
    private static function setByDot(array &$target, string $path, mixed $value): void
    {
        $segments = explode('.', $path);
        $ref = &$target;
        foreach ($segments as $i => $seg) {
            if ($i === count($segments) - 1) {
                $ref[$seg] = $value;
            } else {
                if (!isset($ref[$seg]) || !is_array($ref[$seg])) {
                    $ref[$seg] = [];
                }
                $ref = &$ref[$seg];
            }
        }
    }

    /**
     * Expands wildcard rules like `items.*.qty` against $data. $gaps receives each place the walk couldn't go
     * on: [path, false] for a missing key, [path, true] for a value standing where a list should be.
     *
     * @param array<string, mixed> $data
     * @param list<array{0: string, 1: bool}> $gaps
     * @return list<string>
     */
    private static function expandWildcard(array $data, string $pattern, array &$gaps = []): array
    {
        $segments = explode('.', $pattern);
        $last = count($segments) - 1;
        $results = [];
        $walk = static function (mixed $node, int $idx, string $prefix) use (&$walk, &$results, &$gaps, $segments, $last): void {
            if ($idx > $last) {
                $results[] = ltrim($prefix, '.');
                return;
            }
            if (!is_array($node)) {
                $gaps[] = [ltrim($prefix, '.'), $node !== null];
                return;
            }
            $seg = $segments[$idx];
            if ($seg === '*') {
                foreach (array_keys($node) as $k) {
                    $walk($node[$k], $idx + 1, $prefix . '.' . $k);
                }
                return;
            }
            if (array_key_exists($seg, $node)) {
                $walk($node[$seg], $idx + 1, $prefix . '.' . $seg);
            } elseif ($idx === $last) {
                $results[] = ltrim($prefix . '.' . $seg, '.'); // the rules themselves report a missing last key
            } else {
                $gaps[] = [ltrim($prefix . '.' . $seg, '.'), false];
            }
        };
        $walk($data, 0, '');
        return $results;
    }
}
