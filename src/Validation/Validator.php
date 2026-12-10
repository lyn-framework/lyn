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
            $expandedFields = str_contains($field, '*')
                ? self::expandWildcard($data, $field)
                : [$field];

            if ($expandedFields === [] && str_contains($field, '*')) {
                continue;
            }

            foreach ($expandedFields as $target) {
                [$present, $value] = self::getByDot($data, $target);
                $isNullable = self::hasRule($ruleList, 'nullable');
                $isSometimes = self::hasRule($ruleList, 'sometimes');
                $isRequired = self::hasRule($ruleList, 'required');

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

                    $err = self::evaluateRule($ruleName, $param, $target, $present, $value, $data);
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

    /** @return list<string> */
    private static function splitRules(string $rules): array
    {
        // Avoid splitting on | inside regex:/a|b/
        $parts = [];
        $buf = '';
        $inRegex = false;
        $len = strlen($rules);
        for ($i = 0; $i < $len; $i++) {
            $ch = $rules[$i];
            if (!$inRegex && str_starts_with(substr($rules, $i), 'regex:')) {
                $inRegex = true;
            }
            if ($ch === '|' && !$inRegex) {
                $trimmed = trim($buf);
                if ($trimmed !== '') {
                    $parts[] = $trimmed;
                }
                $buf = '';
            } else {
                $buf .= $ch;
            }
        }
        $trimmed = trim($buf);
        if ($trimmed !== '') {
            $parts[] = $trimmed;
        }
        return $parts;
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
    private static function evaluateRule(string $rule, ?string $param, string $field, bool $present, mixed $value, array $data): ?string
    {
        return match ($rule) {
            'required' => (!$present || $value === null || (is_string($value) && trim($value) === '') || $value === [])
                ? "The {$field} field is required."
                : null,
            'string' => is_string($value) ? null : "The {$field} field must be a string.",
            'int', 'integer' => (is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1))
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
            'uuid' => (is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value) === 1)
                ? null
                : "The {$field} field must be a valid UUID.",
            'ip' => (is_string($value) && filter_var($value, FILTER_VALIDATE_IP) !== false)
                ? null
                : "The {$field} field must be a valid IP address.",
            'alpha' => (is_string($value) && preg_match('/^[\pL\pM]+$/u', $value) === 1)
                ? null
                : "The {$field} field may only contain letters.",
            'alpha_num' => (is_string($value) && preg_match('/^[\pL\pM\pN]+$/u', $value) === 1)
                ? null
                : "The {$field} field may only contain letters and numbers.",
            'slug' => (is_string($value) && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $value) === 1)
                ? null
                : "The {$field} field must be a valid slug.",
            'date' => (is_string($value) && strtotime($value) !== false)
                ? null
                : "The {$field} field must be a valid date.",
            'min' => self::checkMin($field, $value, (float) $param),
            'max' => self::checkMax($field, $value, (float) $param),
            'between' => self::checkBetween($field, $value, (string) $param),
            'in' => in_array((string) $value, array_map('trim', explode(',', (string) $param)), true)
                ? null
                : "The selected {$field} is invalid.",
            'not_in' => !in_array((string) $value, array_map('trim', explode(',', (string) $param)), true)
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

    private static function checkMin(string $field, mixed $value, float $min): ?string
    {
        if (is_int($value) || is_float($value)) {
            return $value >= $min ? null : "The {$field} field must be at least {$min}.";
        }
        if (is_string($value)) {
            return mb_strlen($value, 'UTF-8') >= (int) $min ? null : "The {$field} field must be at least " . (int) $min . ' characters.';
        }
        if (is_array($value)) {
            return count($value) >= (int) $min ? null : "The {$field} field must have at least " . (int) $min . ' items.';
        }
        return "The {$field} field must be at least {$min}.";
    }

    private static function checkMax(string $field, mixed $value, float $max): ?string
    {
        if (is_int($value) || is_float($value)) {
            return $value <= $max ? null : "The {$field} field may not be greater than {$max}.";
        }
        if (is_string($value)) {
            return mb_strlen($value, 'UTF-8') <= (int) $max ? null : "The {$field} field may not be greater than " . (int) $max . ' characters.';
        }
        if (is_array($value)) {
            return count($value) <= (int) $max ? null : "The {$field} field may not have more than " . (int) $max . ' items.';
        }
        return "The {$field} field may not be greater than {$max}.";
    }

    private static function checkBetween(string $field, mixed $value, string $param): ?string
    {
        $parts = array_map('trim', explode(',', $param));
        if (count($parts) !== 2) {
            throw new InvalidArgumentException("Rule 'between' requires two numbers: between:min,max");
        }
        $min = (float) $parts[0];
        $max = (float) $parts[1];
        if (self::checkMin($field, $value, $min) !== null || self::checkMax($field, $value, $max) !== null) {
            return "The {$field} field must be between {$parts[0]} and {$parts[1]}.";
        }
        return null;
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
     * Expands wildcard rules like `items.*.qty` against $data.
     *
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private static function expandWildcard(array $data, string $pattern): array
    {
        $segments = explode('.', $pattern);
        $results = [];
        $walk = static function (mixed $node, int $idx, string $prefix) use (&$walk, &$results, $segments): void {
            if ($idx === count($segments)) {
                $results[] = ltrim($prefix, '.');
                return;
            }
            $seg = $segments[$idx];
            if ($seg === '*') {
                if (!is_array($node)) {
                    return;
                }
                foreach (array_keys($node) as $k) {
                    $walk($node[$k], $idx + 1, $prefix . '.' . $k);
                }
                return;
            }
            if (is_array($node) && array_key_exists($seg, $node)) {
                $walk($node[$seg], $idx + 1, $prefix . '.' . $seg);
            } elseif ($idx === count($segments) - 1 && is_array($node)) {
                $results[] = ltrim($prefix . '.' . $seg, '.');
            }
        };
        $walk($data, 0, '');
        return $results;
    }
}
