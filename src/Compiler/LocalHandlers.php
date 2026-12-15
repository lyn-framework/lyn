<?php

declare(strict_types=1);

namespace Lyn\Compiler;

use Closure;
use Lyn\Compiler\Ast\JsxAttributeNode;
use Lyn\Compiler\Ast\JsxElementNode;
use Lyn\Compiler\Ast\JsxExprNode;

/**
 * Inlines local event-handler functions/variables declared inside a component body into the JSX event
 * attributes that reference them:
 *
 *     $increment = () => { $count++; };
 *     return <button onClick={$increment}>{$count}</button>;
 *
 *     function increment(): void { $count++; }
 *     return <button onClick={increment}>{$count}</button>;
 *
 * Supports `$var = (...) => ...;`, `$var = fn(...) => ...;`, `$var = function (...) { ... };`, and named
 * `function name(...): type { ... }` passed to any `on*` event prop. Pure PHP helper closures called in
 * markup (`{$fmt($count)}`) are left untouched.
 */
final class LocalHandlers
{
    /**
     * @param array<int, JsxElementNode> $nodes
     * @param list<array<string, mixed>> $declarations
     * @param Closure(int): int $toSource
     * @return array{0: string, 1: array<int, JsxElementNode>, 2: list<array<string, mixed>>}
     */
    public static function inline(string $template, array $nodes, array $declarations, Closure $toSource): array
    {
        foreach ($declarations as $dIdx => $decl) {
            if (!($decl['isComponent'] ?? false)) {
                continue;
            }
            $body = (string) $decl['body'];
            $bodyStart = (int) $decl['bodyStartOffset'];
            $paramNames = $decl['paramNames'] ?? [];

            $candidates = self::findHandlerAssignments($body, $paramNames, $bodyStart, $toSource);
            if ($candidates === []) {
                continue;
            }

            // Find JSX root node IDs referenced inside this component body
            $rootIds = [];
            if (preg_match_all('/\/\*__PE_JSX_(\d+)__\*\//', $body, $jm)) {
                foreach ($jm[1] as $id) {
                    $rootIds[(int) $id] = true;
                }
            }

            // Determine which candidate variables/functions are referenced by event handlers
            // (either bare `on*={$var}` / `on*={fnName}` OR called inside inline arrows `on*={() => $var(...)}`)
            $usedInEvent = [];
            foreach (array_keys($rootIds) as $id) {
                if (isset($nodes[$id])) {
                    self::collectEventVars($nodes[$id], $candidates, $usedInEvent);
                }
            }

            $toInline = [];
            foreach ($candidates as $key => $info) {
                if (!isset($usedInEvent[$key])) {
                    continue;
                }
                // For PHP `$var = fn(...)` / `$var = function(...)`, only inline if not also used outside event handlers
                if (!$info['isJsArrow'] && !$info['isNamedFn'] && self::isUsedOutsideRange($body, substr($key, 1), $info['stmtStart'], $info['stmtEnd'])) {
                    continue;
                }
                $toInline[$key] = $info;
            }

            if ($toInline === []) {
                continue;
            }

            // Transitive closure: if a handler calls another local handler (`$increase()` or `increase()`),
            // include that dependency so it is bound inside the calling handler and stripped from the PHP body.
            $depsOf = [];
            do {
                $added = false;
                foreach ($toInline as $key => $info) {
                    foreach ($candidates as $otherKey => $otherInfo) {
                        if ($otherKey === $key) {
                            continue;
                        }
                        if (self::handlerReferences($info['expr'], $otherKey, $otherInfo['isNamedFn'])) {
                            $depsOf[$key][$otherKey] = true;
                            if (!isset($toInline[$otherKey])) {
                                $toInline[$otherKey] = $otherInfo;
                                $added = true;
                            }
                        }
                    }
                }
            } while ($added);

            // Build JsxExprNode replacements pointing to each handler's original .lyn source offset
            $replacements = [];
            foreach ($toInline as $var => $info) {
                if (!isset($usedInEvent[$var])) {
                    continue;
                }
                $resolvedExpr = self::injectHandlerDeps($var, $toInline, $depsOf);
                $srcOffset = $toSource($bodyStart + $info['rhsStart']);
                $replacements[$var] = new JsxExprNode(
                    templateExpr: $resolvedExpr,
                    rawExpr: $resolvedExpr,
                    nestedJsx: [],
                    offset: $srcOffset,
                    placeholders: [],
                );
            }

            // Rewrite JSX trees referenced by this component
            foreach (array_keys($rootIds) as $id) {
                if (isset($nodes[$id])) {
                    $nodes[$id] = self::rewriteNode($nodes[$id], $replacements, $toInline, $depsOf);
                }
            }

            // Blank out the handler variable statements in both $body and $template, preserving byte offsets & newlines
            foreach ($toInline as $info) {
                $len = $info['stmtEnd'] - $info['stmtStart'];
                $slice = substr($body, $info['stmtStart'], $len);
                $blank = (string) preg_replace('/[^\n]/', ' ', $slice);
                $body = substr($body, 0, $info['stmtStart']) . $blank . substr($body, $info['stmtEnd']);
                $template = substr($template, 0, $bodyStart + $info['stmtStart'])
                    . $blank
                    . substr($template, $bodyStart + $info['stmtEnd']);
            }
            $declarations[$dIdx]['body'] = $body;
        }

        return [$template, $nodes, $declarations];
    }

    /**
     * Scans top-level statements in a component body for `$var = <handler>;` and `[async] function name(...)[: type] { ... }`.
     * Keys are `'$var'` for variable handlers and `'name'` for named local functions.
     *
     * @param list<string> $paramNames
     * @return array<string, array{stmtStart: int, stmtEnd: int, rhsStart: int, expr: string, isJsArrow: bool, isNamedFn: bool}>
     */
    private static function findHandlerAssignments(string $body, array $paramNames, int $bodyStart, Closure $toSource): array
    {
        $rawTokens = token_get_all("<?php\n" . $body);
        $toks = [];
        $pos = -6; // offset of "<?php\n"
        foreach ($rawTokens as $t) {
            $text = is_array($t) ? $t[1] : $t;
            $type = is_array($t) ? $t[0] : $t;
            $len = strlen($text);
            if ($pos >= 0 && $type !== T_WHITESPACE && $type !== T_COMMENT && $type !== T_DOC_COMMENT) {
                $toks[] = ['t' => $type, 'v' => $text, 'p' => $pos, 'e' => $pos + $len];
            }
            $pos += $len;
        }

        $out = [];
        $n = count($toks);
        $depth = 0;
        for ($i = 0; $i < $n; $i++) {
            $t = $toks[$i]['t'];
            if ($t === '{' || $t === T_CURLY_OPEN || $t === T_DOLLAR_OPEN_CURLY_BRACES || $t === '(' || $t === '[') {
                $depth++;
                continue;
            }
            if ($t === '}' || $t === ')' || $t === ']') {
                $depth--;
                continue;
            }
            if ($depth !== 0) {
                continue;
            }
            // Must be at statement start (first token or preceded by `;` or `}`)
            if ($i > 0 && !in_array($toks[$i - 1]['t'], [';', '}'], true)) {
                continue;
            }

            // Form A: function name(params)[: returnType] { ... }
            if ($t === T_STRING && strtolower($toks[$i]['v']) === 'async' && ($toks[$i + 1]['t'] ?? null) === T_FUNCTION) {
                throw new CompileError(
                    "'async' is not supported in Lyn: server functions run asynchronously automatically, and external browser calls use [\$data, \$status, \$error, \$loading, \$run] = call(...)",
                    $toSource($bodyStart + $toks[$i]['p']),
                );
            }
            if ($t === T_FUNCTION) {
                $parsedFn = self::matchNamedFunction($body, $toks, $i);
                if ($parsedFn !== null) {
                    $out[$parsedFn['name']] = [
                        'stmtStart' => $toks[$i]['p'],
                        'stmtEnd' => $parsedFn['stmtEnd'],
                        'rhsStart' => $toks[$i]['p'],
                        'expr' => $parsedFn['expr'],
                        'isJsArrow' => false,
                        'isNamedFn' => true,
                    ];
                    $i = $parsedFn['endTok'];
                }
                continue;
            }

            // Form B: $var = <handler>;
            if ($t !== T_VARIABLE || ($toks[$i + 1]['t'] ?? null) !== '=') {
                continue;
            }

            $var = substr($toks[$i]['v'], 1);
            if (in_array($var, $paramNames, true)) {
                continue;
            }

            $rhsIdx = $i + 2;
            if ($rhsIdx >= $n) {
                continue;
            }

            $parsed = self::matchHandlerRhs($body, $toks, $rhsIdx, $bodyStart, $toSource);
            if ($parsed === null) {
                continue;
            }

            $out['$' . $var] = [
                'stmtStart' => $toks[$i]['p'],
                'stmtEnd' => $parsed['stmtEnd'],
                'rhsStart' => $toks[$rhsIdx]['p'],
                'expr' => $parsed['expr'],
                'isJsArrow' => $parsed['isJsArrow'],
                'isNamedFn' => false,
            ];
            $i = $parsed['endTok'];
        }

        return $out;
    }

    /**
     * Matches `[async] function name(params)[: returnType] { ... }` inside a component body.
     *
     * @param list<array{t: int|string, v: string, p: int, e: int}> $toks
     * @return array{name: string, expr: string, stmtEnd: int, endTok: int}|null
     */
    private static function matchNamedFunction(string $body, array $toks, int $fnIdx): ?array
    {
        $n = count($toks);
        $nameTok = $toks[$fnIdx + 1] ?? null;
        if ($nameTok === null || $nameTok['t'] !== T_STRING || ($toks[$fnIdx + 2]['t'] ?? null) !== '(') {
            return null;
        }
        $closeParen = self::matchDelim($toks, $fnIdx + 2, '(', ')');
        if ($closeParen === null) {
            return null;
        }
        $paramsSrc = substr($body, $toks[$fnIdx + 2]['p'], $toks[$closeParen]['e'] - $toks[$fnIdx + 2]['p']);
        $scan = $closeParen + 1;
        // Skip optional return type `: void`, `: mixed`, `: ?string`, etc.
        while ($scan < $n && $toks[$scan]['t'] !== '{') {
            if ($toks[$scan]['t'] === ';') {
                return null;
            }
            $scan++;
        }
        if ($scan >= $n || $toks[$scan]['t'] !== '{') {
            return null;
        }
        $closeBrace = self::matchDelim($toks, $scan, '{', '}');
        if ($closeBrace === null) {
            return null;
        }
        $blockSrc = substr($body, $toks[$scan]['p'], $toks[$closeBrace]['e'] - $toks[$scan]['p']);
        return [
            'name' => $nameTok['v'],
            'expr' => $paramsSrc . ' => ' . $blockSrc,
            'stmtEnd' => $toks[$closeBrace]['e'],
            'endTok' => $closeBrace,
        ];
    }

    /**
     * Matches `(...) => ...;`, `fn(...) => ...;`, or `function (...) [use (...)] { ... };`.
     *
     * @param list<array{t: int|string, v: string, p: int, e: int}> $toks
     * @return array{expr: string, stmtEnd: int, endTok: int, isJsArrow: bool}|null
     */
    private static function matchHandlerRhs(string $body, array $toks, int $rhsIdx, int $bodyStart, Closure $toSource): ?array
    {
        $n = count($toks);
        $cur = $rhsIdx;
        if ($toks[$cur]['t'] === T_STRING && strtolower($toks[$cur]['v']) === 'async') {
            $nextT = $toks[$cur + 1]['t'] ?? null;
            if ($nextT === '(' || $nextT === T_FN || $nextT === T_FUNCTION || ($nextT === T_STRING && ($toks[$cur + 2]['t'] ?? null) === T_DOUBLE_ARROW)) {
                throw new CompileError(
                    "'async' is not supported in Lyn: server functions run asynchronously automatically, and external browser calls use [\$data, \$status, \$error, \$loading, \$run] = call(...)",
                    $toSource($bodyStart + $toks[$cur]['p']),
                );
            }
        }

        $first = $toks[$cur]['t'];

        // 1. JS arrow: [async] (...) => <expr | { ... }>;
        if ($first === '(') {
            $closeParen = self::matchDelim($toks, $cur, '(', ')');
            if ($closeParen === null || ($toks[$closeParen + 1]['t'] ?? null) !== T_DOUBLE_ARROW) {
                return null;
            }
            $semi = self::findStatementSemicolon($toks, $closeParen + 2);
            if ($semi === null) {
                return null;
            }
            $expr = trim(substr($body, $toks[$rhsIdx]['p'], $toks[$semi]['p'] - $toks[$rhsIdx]['p']));
            return ['expr' => $expr, 'stmtEnd' => $toks[$semi]['e'], 'endTok' => $semi, 'isJsArrow' => true];
        }

        // 2. PHP arrow: [async] fn(...) => <expr>;
        if ($first === T_FN && ($toks[$cur + 1]['t'] ?? null) === '(') {
            $closeParen = self::matchDelim($toks, $cur + 1, '(', ')');
            if ($closeParen === null) {
                return null;
            }
            $semi = self::findStatementSemicolon($toks, $closeParen + 1);
            if ($semi === null) {
                return null;
            }
            $expr = trim(substr($body, $toks[$rhsIdx]['p'], $toks[$semi]['p'] - $toks[$rhsIdx]['p']));
            return ['expr' => $expr, 'stmtEnd' => $toks[$semi]['e'], 'endTok' => $semi, 'isJsArrow' => false];
        }

        // 3. PHP closure: [async] function (...) [use (...)] [: type] { ... };
        if ($first === T_FUNCTION && ($toks[$cur + 1]['t'] ?? null) === '(') {
            $closeParen = self::matchDelim($toks, $cur + 1, '(', ')');
            if ($closeParen === null) {
                return null;
            }
            $paramsSrc = substr($body, $toks[$cur + 1]['p'], $toks[$closeParen]['e'] - $toks[$cur + 1]['p']);
            $scan = $closeParen + 1;
            // Skip optional `use (...)`
            if (($toks[$scan]['t'] ?? null) === T_USE && ($toks[$scan + 1]['t'] ?? null) === '(') {
                $useClose = self::matchDelim($toks, $scan + 1, '(', ')');
                if ($useClose === null) {
                    return null;
                }
                $scan = $useClose + 1;
            }
            // Skip optional return type `: void` / `: mixed`
            while ($scan < $n && $toks[$scan]['t'] !== '{') {
                if ($toks[$scan]['t'] === ';') {
                    return null;
                }
                $scan++;
            }
            if ($scan >= $n || $toks[$scan]['t'] !== '{') {
                return null;
            }
            $closeBrace = self::matchDelim($toks, $scan, '{', '}');
            if ($closeBrace === null || ($toks[$closeBrace + 1]['t'] ?? null) !== ';') {
                return null;
            }
            $blockSrc = substr($body, $toks[$scan]['p'], $toks[$closeBrace]['e'] - $toks[$scan]['p']);
            $expr = $paramsSrc . ' => ' . $blockSrc;
            return ['expr' => $expr, 'stmtEnd' => $toks[$closeBrace + 1]['e'], 'endTok' => $closeBrace + 1, 'isJsArrow' => false];
        }

        return null;
    }

    /** @param list<array{t: int|string, v: string, p: int, e: int}> $toks */
    private static function matchDelim(array $toks, int $openIdx, string $open, string $close): ?int
    {
        $n = count($toks);
        $depth = 0;
        for ($i = $openIdx; $i < $n; $i++) {
            $t = $toks[$i]['t'];
            if ($t === $open || ($open === '{' && ($t === T_CURLY_OPEN || $t === T_DOLLAR_OPEN_CURLY_BRACES))) {
                $depth++;
            } elseif ($t === $close) {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }
        return null;
    }

    /** @param list<array{t: int|string, v: string, p: int, e: int}> $toks */
    private static function findStatementSemicolon(array $toks, int $startIdx): ?int
    {
        $n = count($toks);
        $depth = 0;
        for ($i = $startIdx; $i < $n; $i++) {
            $t = $toks[$i]['t'];
            if ($t === '{' || $t === T_CURLY_OPEN || $t === T_DOLLAR_OPEN_CURLY_BRACES || $t === '(' || $t === '[') {
                $depth++;
            } elseif ($t === '}' || $t === ')' || $t === ']') {
                $depth--;
            } elseif ($t === ';' && $depth === 0) {
                return $i;
            }
        }
        return null;
    }

    private static function handlerReferences(string $expr, string $targetKey, bool $isNamedFn): bool
    {
        if ($isNamedFn) {
            return preg_match('/(?<![A-Za-z0-9_\\\\>$])' . preg_quote($targetKey, '/') . '\s*\(/', $expr) === 1;
        }
        return preg_match('/' . preg_quote($targetKey, '/') . '\b/', $expr) === 1;
    }

    /**
     * Prepends any local helper handlers transitively called by $rootKey inside its block body.
     *
     * @param array<string, array{stmtStart: int, stmtEnd: int, rhsStart: int, expr: string, isJsArrow: bool, isNamedFn: bool}> $all
     * @param array<string, array<string, true>> $depsOf
     */
    private static function injectHandlerDeps(string $rootKey, array $all, array $depsOf): string
    {
        $expr = $all[$rootKey]['expr'];
        if (empty($depsOf[$rootKey])) {
            return $expr;
        }

        // Collect transitive dependencies in topological order (callees before callers)
        $ordered = [];
        $visited = [$rootKey => true];
        $visit = static function (string $k) use (&$visit, &$visited, &$ordered, $depsOf): void {
            foreach (array_keys($depsOf[$k] ?? []) as $dep) {
                if (isset($visited[$dep])) {
                    continue;
                }
                $visited[$dep] = true;
                $visit($dep);
                $ordered[] = $dep;
            }
        };
        $visit($rootKey);

        if ($ordered === []) {
            return $expr;
        }

        return self::prependHandlerDeps($expr, $ordered, $all) ?? $expr;
    }

    /**
     * Prepends any local helper handlers transitively referenced by an inline arrow handler expression.
     *
     * @param array<string, array{stmtStart: int, stmtEnd: int, rhsStart: int, expr: string, isJsArrow: bool, isNamedFn: bool}> $all
     * @param array<string, array<string, true>> $depsOf
     */
    private static function injectInlineDeps(string $expr, array $all, array $depsOf): ?string
    {
        $roots = [];
        foreach ($all as $key => $info) {
            if (self::handlerReferences($expr, $key, $info['isNamedFn'])) {
                $roots[] = $key;
            }
        }
        if ($roots === []) {
            return null;
        }
        $ordered = [];
        $visited = [];
        $visit = static function (string $k) use (&$visit, &$visited, &$ordered, $depsOf): void {
            if (isset($visited[$k])) {
                return;
            }
            $visited[$k] = true;
            foreach (array_keys($depsOf[$k] ?? []) as $dep) {
                $visit($dep);
            }
            $ordered[] = $k;
        };
        foreach ($roots as $r) {
            $visit($r);
        }

        return self::prependHandlerDeps($expr, $ordered, $all);
    }

    /**
     * @param list<string> $ordered
     * @param array<string, array{stmtStart: int, stmtEnd: int, rhsStart: int, expr: string, isJsArrow: bool, isNamedFn: bool}> $all
     */
    private static function prependHandlerDeps(string $expr, array $ordered, array $all): ?string
    {
        $rewriteNamedCalls = static function (string $code) use ($ordered, $all): string {
            foreach ($ordered as $depKey) {
                if ($all[$depKey]['isNamedFn']) {
                    $code = (string) preg_replace(
                        '/(?<![A-Za-z0-9_\\\\>$])' . preg_quote($depKey, '/') . '(?=\s*\()/',
                        '$' . $depKey,
                        $code,
                    );
                }
            }
            return $code;
        };

        $preamble = '';
        foreach ($ordered as $depKey) {
            $varName = $all[$depKey]['isNamedFn'] ? '$' . $depKey : $depKey;
            $depExpr = $rewriteNamedCalls($all[$depKey]['expr']);
            $preamble .= "{$varName} = {$depExpr}; ";
        }

        $expr = $rewriteNamedCalls($expr);
        $arrowPos = strpos($expr, '=>');
        if ($arrowPos === false) {
            return null;
        }
        $head = substr($expr, 0, $arrowPos + 2);
        $rhs = ltrim(substr($expr, $arrowPos + 2));
        if (str_starts_with($rhs, '{')) {
            return $head . ' { ' . $preamble . substr($rhs, 1);
        }
        return $head . ' { ' . $preamble . 'return ' . $rhs . '; }';
    }

    private static function isUsedOutsideRange(string $body, string $var, int $start, int $end): bool
    {
        $before = substr($body, 0, $start);
        $after = substr($body, $end);
        $pattern = '/\$' . preg_quote($var, '/') . '\b/';
        return preg_match($pattern, $before) === 1 || preg_match($pattern, $after) === 1;
    }

    /**
     * @param array<string, array{stmtStart: int, stmtEnd: int, rhsStart: int, expr: string, isJsArrow: bool, isNamedFn: bool}> $candidates
     * @param array<string, true> $used
     */
    private static function collectEventVars(JsxElementNode $node, array $candidates, array &$used): void
    {
        foreach ($node->attributes as $attr) {
            if ($attr->isEventHandler() && $attr->expr !== null) {
                $trimmed = trim($attr->expr->templateExpr);
                if (preg_match('/^(\$?[A-Za-z_][A-Za-z0-9_]*)$/', $trimmed, $m) === 1) {
                    $used[$m[1]] = true;
                } else {
                    foreach ($candidates as $key => $info) {
                        if (self::handlerReferences($trimmed, $key, $info['isNamedFn'])) {
                            $used[$key] = true;
                        }
                    }
                }
            }
            if ($attr->expr !== null) {
                foreach ($attr->expr->nestedJsx as $nested) {
                    self::collectEventVars($nested, $candidates, $used);
                }
            }
        }
        foreach ($node->children as $child) {
            if ($child instanceof JsxElementNode) {
                self::collectEventVars($child, $candidates, $used);
            } elseif ($child instanceof JsxExprNode) {
                foreach ($child->nestedJsx as $nested) {
                    self::collectEventVars($nested, $candidates, $used);
                }
            }
        }
    }

    /**
     * @param array<string, JsxExprNode> $replacements
     * @param array<string, array{stmtStart: int, stmtEnd: int, rhsStart: int, expr: string, isJsArrow: bool, isNamedFn: bool}> $toInline
     * @param array<string, array<string, true>> $depsOf
     */
    private static function rewriteNode(JsxElementNode $node, array $replacements, array $toInline, array $depsOf): JsxElementNode
    {
        $newAttrs = [];
        foreach ($node->attributes as $attr) {
            if ($attr->isEventHandler() && $attr->expr !== null) {
                $trimmed = trim($attr->expr->templateExpr);
                if (preg_match('/^(\$?[A-Za-z_][A-Za-z0-9_]*)$/', $trimmed, $m) === 1 && isset($replacements[$m[1]])) {
                    $newAttrs[] = new JsxAttributeNode(
                        name: $attr->name,
                        kind: $attr->kind,
                        value: $attr->value,
                        expr: $replacements[$m[1]],
                        offset: $attr->offset,
                    );
                    continue;
                }
                $injected = self::injectInlineDeps($trimmed, $toInline, $depsOf);
                if ($injected !== null) {
                    $newAttrs[] = new JsxAttributeNode(
                        name: $attr->name,
                        kind: $attr->kind,
                        value: $attr->value,
                        expr: new JsxExprNode(
                            templateExpr: $injected,
                            rawExpr: $injected,
                            nestedJsx: $attr->expr->nestedJsx,
                            offset: $attr->expr->offset,
                            placeholders: [],
                        ),
                        offset: $attr->offset,
                    );
                    continue;
                }
            }
            if ($attr->expr !== null && $attr->expr->nestedJsx !== []) {
                $newNested = [];
                foreach ($attr->expr->nestedJsx as $k => $nested) {
                    $newNested[$k] = self::rewriteNode($nested, $replacements, $toInline, $depsOf);
                }
                $newAttrs[] = new JsxAttributeNode(
                    name: $attr->name,
                    kind: $attr->kind,
                    value: $attr->value,
                    expr: new JsxExprNode(
                        $attr->expr->templateExpr,
                        $attr->expr->rawExpr,
                        $newNested,
                        $attr->expr->offset,
                        $attr->expr->placeholders,
                    ),
                    offset: $attr->offset,
                );
                continue;
            }
            $newAttrs[] = $attr;
        }

        $newChildren = [];
        foreach ($node->children as $child) {
            if ($child instanceof JsxElementNode) {
                $newChildren[] = self::rewriteNode($child, $replacements, $toInline, $depsOf);
            } elseif ($child instanceof JsxExprNode && $child->nestedJsx !== []) {
                $newNested = [];
                foreach ($child->nestedJsx as $k => $nested) {
                    $newNested[$k] = self::rewriteNode($nested, $replacements, $toInline, $depsOf);
                }
                $newChildren[] = new JsxExprNode(
                    $child->templateExpr,
                    $child->rawExpr,
                    $newNested,
                    $child->offset,
                    $child->placeholders,
                );
            } else {
                $newChildren[] = $child;
            }
        }

        return new JsxElementNode(
            tag: $node->tag,
            isFragment: $node->isFragment,
            isComponent: $node->isComponent,
            attributes: $newAttrs,
            children: $newChildren,
            offset: $node->offset,
        );
    }
}
