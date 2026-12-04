<?php

/**
 * Finds variables a function reads but never sets, in the PHP the Lyn compiler emits. That PHP keeps the
 * .lyn file's line numbers, so each finding is mapped back to the same line of the source.
 *
 * It only reports what is certain: a variable read in a function where nothing sets it anywhere (not a
 * parameter, `use` variable, assignment, foreach, catch, global/static, list() or by-reference argument).
 * A function that uses extract(), $$name, eval, include or compact-style tricks is skipped. Reads inside
 * isset()/empty() or before `??` are allowed, as PHP allows them.
 */

declare(strict_types=1);

final class LynUndefinedVariables
{
    private const IGNORED = ['$this', '$GLOBALS', '$_GET', '$_POST', '$_COOKIE', '$_FILES', '$_SERVER', '$_ENV', '$_REQUEST', '$_SESSION', '$http_response_header', '$argc', '$argv'];

    /** @var array<int, mixed> */
    private array $t = [];

    /** @var array<int, int> index of the matching bracket, both ways */
    private array $match = [];

    /** @var array<string, list<int>|null> by-reference parameter positions per lowercase function name, null: unknown */
    private array $byRef = [];

    /** @var callable(string): (list<int>|null) */
    private $lookup;

    /**
     * @param callable(string): (list<int>|null) $lookup by-reference parameter positions of a function
     *        declared elsewhere in the project, or null when it isn't known
     */
    public function __construct(callable $lookup)
    {
        $this->lookup = $lookup;
    }

    /**
     * @return list<array{name: string, line: int, suggestion: ?string}>
     */
    public function find(string $php): array
    {
        $raw = @token_get_all($php);
        $this->t = [];
        foreach ($raw as $tok) {
            if (is_array($tok) && in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $this->t[] = $tok;
        }
        $this->pairBrackets();
        $this->collectDeclaredSignatures();

        $found = [];
        $n = count($this->t);
        for ($i = 0; $i < $n; $i++) {
            if ($this->is($i, T_FUNCTION) && !$this->is($i - 1, T_USE)) {
                foreach ($this->checkFunction($i) as $hit) {
                    $found[] = $hit;
                }
            }
        }
        usort($found, static fn ($a, $b) => $a['line'] <=> $b['line']);
        return $found;
    }

    /** @return list<array{name: string, line: int, suggestion: ?string}> */
    private function checkFunction(int $fn): array
    {
        // function [&] [name] ( params ) [use ( vars )] [: type] { body }
        $i = $fn + 1;
        while ($i < count($this->t) && $this->t[$i] !== '(' && $this->t[$i] !== ';' && $this->t[$i] !== '{') {
            $i++;
        }
        if (($this->t[$i] ?? null) !== '(' || !isset($this->match[$i])) {
            return [];
        }
        $defined = [];
        for ($j = $i + 1; $j < $this->match[$i]; $j++) {
            if ($this->is($j, T_VARIABLE)) {
                $defined[$this->t[$j][1]] = true;
            }
        }
        $i = $this->match[$i] + 1;
        if ($this->is($i, T_USE) && ($this->t[$i + 1] ?? null) === '(' && isset($this->match[$i + 1])) {
            for ($j = $i + 2; $j < $this->match[$i + 1]; $j++) {
                if ($this->is($j, T_VARIABLE)) {
                    $defined[$this->t[$j][1]] = true;
                }
            }
            $i = $this->match[$i + 1] + 1;
        }
        while ($i < count($this->t) && $this->t[$i] !== '{' && $this->t[$i] !== ';') {
            $i++;
        }
        if (($this->t[$i] ?? null) !== '{' || !isset($this->match[$i])) {
            return []; // abstract or interface method
        }
        $start = $i + 1;
        $end = $this->match[$i];

        /** @var array<string, int> first unguarded read => line */
        $reads = [];
        for ($j = $start; $j < $end; $j++) {
            $tok = $this->t[$j];
            // A nested function has its own scope (checked on its own); arrow functions see this one.
            if ($this->is($j, T_FUNCTION) && !$this->is($j - 1, T_USE)) {
                $j = $this->skipFunction($j);
                continue;
            }
            if ($tok === '$' || $this->is($j, T_EVAL) || $this->is($j, T_INCLUDE) || $this->is($j, T_INCLUDE_ONCE)
                || $this->is($j, T_REQUIRE) || $this->is($j, T_REQUIRE_ONCE)
                || ($this->isName($j) && in_array(strtolower(ltrim($tok[1], '\\')), ['extract', 'parse_str', 'mb_parse_str'], true))) {
                return []; // variables can come from anywhere
            }
            if ($this->is($j, T_FN) && ($this->t[$j + 1] ?? null) === '(' && isset($this->match[$j + 1])) {
                for ($k = $j + 2; $k < $this->match[$j + 1]; $k++) {
                    if ($this->is($k, T_VARIABLE)) {
                        $defined[$this->t[$k][1]] = true;
                    }
                }
                continue;
            }
            if ($this->is($j, T_AS)) {
                // foreach (... as $k => $v): up to the foreach's closing paren
                for ($k = $j + 1; $k < $end && $this->t[$k] !== ')'; $k++) {
                    if ($this->t[$k] === '[' || $this->is($k, T_LIST)) {
                        $close = $this->t[$k] === '[' ? ($this->match[$k] ?? $k) : ($this->match[$k + 1] ?? $k);
                        for ($m = $k; $m <= $close; $m++) {
                            if ($this->is($m, T_VARIABLE)) {
                                $defined[$this->t[$m][1]] = true;
                            }
                        }
                        $k = $close;
                        continue;
                    }
                    if ($this->is($k, T_VARIABLE)) {
                        $defined[$this->t[$k][1]] = true;
                    }
                }
                continue;
            }
            if ($this->is($j, T_CATCH) && ($this->t[$j + 1] ?? null) === '(' && isset($this->match[$j + 1])) {
                for ($k = $j + 2; $k < $this->match[$j + 1]; $k++) {
                    if ($this->is($k, T_VARIABLE)) {
                        $defined[$this->t[$k][1]] = true;
                    }
                }
                continue;
            }
            if (($this->is($j, T_GLOBAL) || ($this->is($j, T_STATIC) && $this->is($j + 1, T_VARIABLE)))) {
                for ($k = $j + 1; $k < $end && $this->t[$k] !== ';'; $k++) {
                    if ($this->is($k, T_VARIABLE) && in_array($this->t[$k - 1], [',', $this->t[$j]], true)) {
                        $defined[$this->t[$k][1]] = true;
                    }
                }
                continue;
            }
            if ($tok === '=' && in_array($this->t[$j - 1] ?? null, [']', ')'], true) && isset($this->match[$j - 1])) {
                // [$a, $b] = ... or list($a, $b) = ...
                $open = $this->match[$j - 1];
                $destructure = ($this->t[$open] === '[' && !$this->endsOperand($open - 1))
                    || ($this->t[$open] === '(' && $this->is($open - 1, T_LIST));
                if ($destructure) {
                    for ($k = $open; $k < $j; $k++) {
                        if ($this->is($k, T_VARIABLE)) {
                            $defined[$this->t[$k][1]] = true;
                        }
                    }
                }
                continue;
            }
            if (!$this->is($j, T_VARIABLE)) {
                continue;
            }

            $name = $tok[1];
            if ($this->isAssigned($j) || $this->isByRefArgument($j) || $this->isAmpersand($j - 1)) {
                $defined[$name] = true;
                continue;
            }
            if (in_array($name, self::IGNORED, true) || $this->isGuarded($j, $start)
                || $this->is($j - 1, T_DOUBLE_COLON) || $this->is($j - 1, T_PAAMAYIM_NEKUDOTAYIM)) {
                continue;
            }
            $reads[$name] ??= $tok[2];
        }

        $hits = [];
        foreach ($reads as $name => $line) {
            if (!isset($defined[$name])) {
                $hits[] = ['name' => $name, 'line' => $line, 'suggestion' => $this->closest($name, array_keys($defined))];
            }
        }
        return $hits;
    }

    /** Index of the last token of the function starting at $fn. */
    private function skipFunction(int $fn): int
    {
        for ($i = $fn + 1; $i < count($this->t); $i++) {
            if ($this->t[$i] === '{' && isset($this->match[$i])) {
                return $this->match[$i];
            }
            if ($this->t[$i] === ';') {
                return $i;
            }
            if (($this->t[$i] === '(') && isset($this->match[$i])) {
                $i = $this->match[$i];
            }
        }
        return $fn;
    }

    /** $x = ..., $x[...] = ..., $x .= ..., $x++ and the like. */
    private function isAssigned(int $i): bool
    {
        $k = $i + 1;
        while (($this->t[$k] ?? null) === '[' && isset($this->match[$k])) {
            $k = $this->match[$k] + 1;
        }
        $next = $this->t[$k] ?? null;
        if ($next === '=') {
            return true;
        }
        if (is_array($next) && in_array($next[0], [T_PLUS_EQUAL, T_MINUS_EQUAL, T_MUL_EQUAL, T_DIV_EQUAL, T_CONCAT_EQUAL,
            T_MOD_EQUAL, T_AND_EQUAL, T_OR_EQUAL, T_XOR_EQUAL, T_SL_EQUAL, T_SR_EQUAL, T_POW_EQUAL, T_COALESCE_EQUAL,
            T_INC, T_DEC], true)) {
            return true;
        }
        return $this->is($i - 1, T_INC) || $this->is($i - 1, T_DEC);
    }

    /** An argument PHP may set: passed alone to a by-reference parameter, or to a function it can't see. */
    private function isByRefArgument(int $i): bool
    {
        $next = $this->t[$i + 1] ?? null;
        $prev = $this->t[$i - 1] ?? null;
        if (($next !== ',' && $next !== ')') || ($prev !== '(' && $prev !== ',')) {
            return false;
        }
        // Back to the call's opening paren, counting the argument's position
        $pos = 0;
        $k = $i - 1;
        while ($k >= 0) {
            $tok = $this->t[$k];
            if (($tok === ')' || $tok === ']' || $tok === '}') && isset($this->match[$k])) {
                $k = $this->match[$k] - 1;
                continue;
            }
            if ($tok === '(') {
                break;
            }
            if ($tok === ',') {
                $pos++;
            } elseif ($tok === '[' || $tok === '{' || $tok === ';' || $this->is($k, T_DOUBLE_ARROW)) {
                return false;
            }
            $k--;
        }
        $callee = $k - 1;
        if ($k < 0 || !$this->isName($callee)) {
            // $fn(...), (...)(...), $obj->$m(...): can't tell. A grouping paren or a construct: not an argument.
            return $k >= 0 && ($this->is($callee, T_VARIABLE) || in_array($this->t[$callee] ?? null, [')', ']', '}'], true));
        }
        if ($this->is($callee - 1, T_FUNCTION) || $this->is($callee - 1, T_FN)) {
            return false;
        }
        if ($this->is($callee - 1, T_NEW) || $this->is($callee - 1, T_OBJECT_OPERATOR)
            || $this->is($callee - 1, T_NULLSAFE_OBJECT_OPERATOR) || $this->is($callee - 1, T_DOUBLE_COLON)) {
            return true; // a constructor or method: can't tell
        }
        $refs = $this->byRefPositions($this->t[$callee][1]);
        if ($refs === null || in_array($pos, $refs, true)) {
            return true;
        }
        // A by-reference variadic: every position from it on
        return in_array(-1, $refs, true) && $pos >= max($refs);
    }

    /** @return list<int>|null by-reference parameter positions (-1 after the last: a by-reference variadic) */
    private function byRefPositions(string $name): ?array
    {
        $short = strtolower(substr($name, (int) strrpos('\\' . $name, '\\')));
        $key = strtolower(ltrim($name, '\\'));
        if (array_key_exists($key, $this->byRef)) {
            return $this->byRef[$key];
        }
        if (array_key_exists($short, $this->byRef)) {
            return $this->byRef[$short];
        }
        foreach ([$key, $short] as $candidate) {
            if (function_exists($candidate)) {
                $fn = new ReflectionFunction($candidate);
                if ($fn->isInternal()) {
                    $refs = [];
                    foreach ($fn->getParameters() as $p) {
                        if ($p->isPassedByReference()) {
                            $refs[] = $p->getPosition();
                            if ($p->isVariadic()) {
                                $refs[] = -1;
                            }
                        }
                    }
                    return $this->byRef[$key] = $refs;
                }
            }
        }
        return $this->byRef[$key] = ($this->lookup)($name);
    }

    /** By-reference parameters of the functions this PHP declares. */
    private function collectDeclaredSignatures(): void
    {
        $this->byRef = [];
        $n = count($this->t);
        for ($i = 0; $i < $n; $i++) {
            if (!$this->is($i, T_FUNCTION)) {
                continue;
            }
            $j = $i + 1;
            if ($this->isAmpersand($j)) {
                $j++;
            }
            if (!$this->is($j, T_STRING) || ($this->t[$j + 1] ?? null) !== '(' || !isset($this->match[$j + 1])) {
                continue;
            }
            $refs = [];
            $pos = 0;
            for ($k = $j + 2; $k < $this->match[$j + 1]; $k++) {
                $tok = $this->t[$k];
                if (in_array($tok, ['(', '['], true) && isset($this->match[$k])) {
                    $k = $this->match[$k];
                } elseif ($tok === ',') {
                    $pos++;
                } elseif ($this->isAmpersand($k)) {
                    $refs[] = $pos;
                    if ($this->is($k + 1, T_ELLIPSIS)) {
                        $refs[] = -1;
                    }
                }
            }
            $this->byRef[strtolower($this->t[$j][1])] = $refs;
        }
    }

    /** Inside isset()/empty()/unset(), or read before `??`: PHP allows undefined variables there. */
    private function isGuarded(int $i, int $start): bool
    {
        $k = $i + 1;
        while (true) {
            $tok = $this->t[$k] ?? null;
            if (($tok === '[' || $tok === '{') && isset($this->match[$k])) {
                $k = $this->match[$k] + 1;
            } elseif (($this->is($k, T_OBJECT_OPERATOR) || $this->is($k, T_NULLSAFE_OBJECT_OPERATOR)) && $this->isName($k + 1)) {
                $k += 2;
            } else {
                break;
            }
        }
        if ($this->is($k, T_COALESCE) || $this->is($k, T_COALESCE_EQUAL)) {
            return true;
        }
        for ($k = $i - 1; $k >= $start; $k--) {
            if ($this->t[$k] === '(' && isset($this->match[$k]) && $this->match[$k] > $i
                && ($this->is($k - 1, T_ISSET) || $this->is($k - 1, T_EMPTY) || $this->is($k - 1, T_UNSET))) {
                return true;
            }
            if ($this->t[$k] === ';' || $this->t[$k] === '{') {
                break;
            }
        }
        return false;
    }

    /** Whether the token at $i ends an operand, so a following `[` indexes it. */
    private function endsOperand(int $i): bool
    {
        $tok = $this->t[$i] ?? null;
        // Not `}`: a block ends there far more often than $obj->{...}
        return in_array($tok, [')', ']'], true)
            || $this->is($i, T_VARIABLE) || $this->isName($i) || $this->is($i, T_CONSTANT_ENCAPSED_STRING);
    }

    private function closest(string $name, array $defined): ?string
    {
        $best = null;
        $bestDistance = PHP_INT_MAX;
        foreach ($defined as $candidate) {
            if (str_starts_with($candidate, '$__')) {
                continue;
            }
            $d = levenshtein(strtolower($name), strtolower($candidate));
            if ($d < $bestDistance) {
                $best = $candidate;
                $bestDistance = $d;
            }
        }
        return $best !== null && $bestDistance <= max(1, intdiv(strlen($name), 3)) ? $best : null;
    }

    private function pairBrackets(): void
    {
        $this->match = [];
        $stack = [];
        $close = [')' => '(', ']' => '[', '}' => '{'];
        foreach ($this->t as $i => $tok) {
            $open = is_array($tok) ? (in_array($tok[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true) ? '{' : null) : $tok;
            if ($open === '(' || $open === '[' || $open === '{') {
                $stack[] = [$open, $i];
            } elseif (is_string($tok) && isset($close[$tok])) {
                for ($s = count($stack) - 1; $s >= 0; $s--) {
                    if ($stack[$s][0] === $close[$tok]) {
                        $this->match[$i] = $stack[$s][1];
                        $this->match[$stack[$s][1]] = $i;
                        array_splice($stack, $s);
                        break;
                    }
                }
            }
        }
    }

    private function is(int $i, int $type): bool
    {
        return isset($this->t[$i]) && is_array($this->t[$i]) && $this->t[$i][0] === $type;
    }

    /** `&` is a token of its own before a variable or `...` since PHP 8.1. */
    private function isAmpersand(int $i): bool
    {
        return ($this->t[$i] ?? null) === '&'
            || (defined('T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG') && $this->is($i, T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG))
            || (defined('T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG') && $this->is($i, T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG));
    }

    private function isName(int $i): bool
    {
        return $this->is($i, T_STRING) || $this->is($i, T_NAME_QUALIFIED) || $this->is($i, T_NAME_FULLY_QUALIFIED)
            || $this->is($i, T_NAME_RELATIVE);
    }
}
