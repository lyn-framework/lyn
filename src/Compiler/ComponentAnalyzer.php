<?php

declare(strict_types=1);

namespace Lyn\Compiler;

use Closure;
use Lyn\Compiler\Ast\ComponentDefinition;

/**
 * Finds the top-level functions of a JSX-extracted .lyn template:
 *  - capitalized functions are components, analyzed for state and values derived from it;
 *  - lowercase functions are plain PHP functions. Event handlers that call one make it a server function;
 *    markup that updates in the browser and calls one gets it compiled to JavaScript.
 */
final class ComponentAnalyzer
{
    private const ASSIGN_OPS = [
        '=' => true, T_PLUS_EQUAL => true, T_MINUS_EQUAL => true, T_MUL_EQUAL => true, T_DIV_EQUAL => true,
        T_CONCAT_EQUAL => true, T_MOD_EQUAL => true, T_POW_EQUAL => true, T_COALESCE_EQUAL => true,
        T_AND_EQUAL => true, T_OR_EQUAL => true, T_XOR_EQUAL => true, T_SL_EQUAL => true, T_SR_EQUAL => true,
    ];

    /** @var Closure(int): int */
    private Closure $toSource;

    /**
     * @param Closure(int): int|null $templateToSource maps template offsets to .lyn source offsets for errors
     * @return array{
     *     components: ComponentDefinition[],
     *     functions: array<string, array{name: string, params: string, paramsOffset: int, body: string, bodyOffset: int, offset: int}>,
     *     namespace: string,
     *     functionImports: array<string, string>,
     *     namespaceImports: array<string, string>,
     *     declarations: list<array<string, mixed>>,
     * }
     */
    public function analyzeFile(string $phpTemplate, ?Closure $templateToSource = null): array
    {
        $found = $this->discover($phpTemplate, $templateToSource);

        $components = [];
        $functions = [];
        foreach ($found['declarations'] as $decl) {
            if ($decl['isComponent']) {
                $analysis = $this->analyzeComponentBody($decl['name'], $decl['body'], $decl['bodyStartOffset'], $decl['paramNames']);
                $components[] = new ComponentDefinition(
                    name: $decl['name'],
                    signatureParams: $decl['signatureParams'],
                    returnType: $decl['returnType'],
                    paramNames: $decl['paramNames'],
                    body: $decl['body'],
                    startOffset: $decl['startOffset'],
                    endOffset: $decl['endOffset'],
                    bodyStartOffset: $decl['bodyStartOffset'],
                    bodyEndOffset: $decl['bodyEndOffset'],
                    states: $analysis['states'],
                    contexts: $analysis['contexts'],
                    derived: $analysis['derived'],
                    dependents: $analysis['dependents'],
                    locals: $analysis['locals'],
                );
            } else {
                $functions[strtolower($decl['name'])] = [
                    'name' => $decl['name'],
                    'params' => $decl['signatureParams'],
                    'paramsOffset' => $decl['paramsOffset'],
                    'body' => $decl['body'],
                    'bodyOffset' => $decl['bodyStartOffset'],
                    'offset' => $decl['startOffset'],
                ];
            }
        }

        return $found + ['components' => $components, 'functions' => $functions];
    }

    /**
     * Finds the namespace, imports and top-level function declarations of a template, without analyzing
     * component bodies. Template offsets throughout; errors carry source offsets.
     *
     * @param Closure(int): int|null $templateToSource
     * @return array{
     *     namespace: string,
     *     functionImports: array<string, string>,
     *     namespaceImports: array<string, string>,
     *     declarations: list<array{
     *         name: string, isComponent: bool, signatureParams: string, returnType: string,
     *         params: list<array{name: string, type: string, optional: bool, nullable: bool, variadic: bool, byRef: bool}>,
     *         paramNames: list<string>, body: string, startOffset: int, endOffset: int, nameOffset: int,
     *         bodyStartOffset: int, bodyEndOffset: int, paramsOffset: int,
     *     }>,
     * }
     */
    public function discover(string $phpTemplate, ?Closure $templateToSource = null): array
    {
        $this->toSource = $templateToSource ?? static fn (int $o): int => $o;

        $tokens = token_get_all($phpTemplate);
        $count = count($tokens);
        $offsets = [];
        $pos = 0;
        foreach ($tokens as $idx => $tok) {
            $offsets[$idx] = $pos;
            $pos += strlen(is_array($tok) ? $tok[1] : $tok);
        }

        $namespace = '';
        $namespaceSeen = false;
        $functionImports = [];
        $namespaceImports = [];
        $declarations = [];
        $braceDepth = 0;
        $inClassScopeDepth = null;
        $pendingRoute = null;

        for ($i = 0; $i < $count; $i++) {
            $tok = $tokens[$i];

            if (!is_array($tok)) {
                if ($tok === '{') {
                    $braceDepth++;
                } elseif ($tok === '}') {
                    $braceDepth--;
                    if ($inClassScopeDepth !== null && $braceDepth < $inClassScopeDepth) {
                        $inClassScopeDepth = null;
                    }
                }
                continue;
            }

            [$id, $text] = $tok;
            if ($id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $braceDepth++;
                continue;
            }

            if ($id === T_CLASS || $id === T_INTERFACE || $id === T_TRAIT || $id === T_ENUM) {
                $prev = $this->prevSignificant($tokens, $i);
                if ($prev !== T_DOUBLE_COLON && $prev !== T_NEW) {
                    $inClassScopeDepth = $braceDepth + 1;
                    $pendingRoute = null;
                }
                continue;
            }

            if ($braceDepth !== 0) {
                continue;
            }

            // #[Route('/path/{param}')] on a component makes it a page at that URL
            if ($id === T_ATTRIBUTE) {
                $end = $this->findAttributeEnd($tokens, $i);
                $text = substr($phpTemplate, $offsets[$i], ($end === null ? strlen($phpTemplate) : $offsets[$end] + 1) - $offsets[$i]);
                $route = $this->parseRouteAttribute($text, ($this->toSource)($offsets[$i]));
                if ($route !== null) {
                    $pendingRoute = $route;
                }
                $i = $end ?? $count;
                continue;
            }

            if ($id === T_NAMESPACE) {
                $where = ($this->toSource)($offsets[$i]);
                $nameIdx = $this->nextSignificantIndex($tokens, $i + 1);
                $name = $nameIdx !== null && is_array($tokens[$nameIdx]) && in_array($tokens[$nameIdx][0], [T_STRING, T_NAME_QUALIFIED], true)
                    ? $tokens[$nameIdx][1]
                    : null;
                $after = $name === null ? $nameIdx : $this->nextSignificantIndex($tokens, $nameIdx + 1);
                if ($after !== null && $tokens[$after] === '{') {
                    throw new CompileError('Use one `namespace Name;` statement per file; the braced form `namespace Name { ... }` is not supported', $where);
                }
                if ($name === null) {
                    throw new CompileError('Expected a namespace name after `namespace`', $where);
                }
                if ($namespaceSeen) {
                    throw new CompileError('A .lyn file can declare only one namespace', $where);
                }
                if ($declarations !== []) {
                    throw new CompileError('The namespace must be declared before any function', $where);
                }
                $namespaceSeen = true;
                $namespace = $name;
                $i = $after ?? $i;
                continue;
            }

            if ($id === T_USE) {
                $next = $this->nextSignificantIndex($tokens, $i + 1);
                if ($next === null || $tokens[$next] === '(') {
                    continue; // closure use (...)
                }
                $end = $i;
                $this->parseUse($tokens, $i, $offsets, $functionImports, $namespaceImports, $end);
                $i = $end;
                continue;
            }

            // `server function name()` was the old way to mark server functions
            if ($id === T_STRING && strtolower($text) === 'server') {
                $next = $this->nextSignificantIndex($tokens, $i + 1);
                if ($next !== null && is_array($tokens[$next]) && $tokens[$next][0] === T_FUNCTION) {
                    throw new CompileError(
                        "The 'server' keyword is no longer needed: a function becomes a server function automatically when an event handler calls it. Remove 'server'",
                        ($this->toSource)($offsets[$i]),
                    );
                }
            }

            if ($id !== T_FUNCTION || $inClassScopeDepth !== null) {
                continue;
            }

            $nameIdx = $this->nextSignificantIndex($tokens, $i + 1);
            if ($nameIdx !== null && $tokens[$nameIdx] === '&') {
                $nameIdx = $this->nextSignificantIndex($tokens, $nameIdx + 1);
            }
            if ($nameIdx !== null && is_array($tokens[$nameIdx]) && $tokens[$nameIdx][0] !== T_STRING
                && preg_match('/^[A-Za-z_]\w*$/', $tokens[$nameIdx][1]) === 1) {
                $word = $tokens[$nameIdx][1];
                $hint = ctype_upper($word[0])
                    ? "; name the component something like {$word}Page and give it the URL with #[Route('/" . strtolower($word) . "')]"
                    : '; choose another name';
                throw new CompileError("'{$word}' is a reserved word in PHP, so it can't name a function{$hint}", ($this->toSource)($offsets[$nameIdx]));
            }
            if ($nameIdx === null || !is_array($tokens[$nameIdx]) || $tokens[$nameIdx][0] !== T_STRING) {
                continue; // closure
            }
            $fnName = $tokens[$nameIdx][1];
            $imported = $functionImports[strtolower($fnName)] ?? null;
            if ($imported !== null) {
                $short = substr($imported, (int) strrpos('\\' . $imported, '\\'));
                throw new CompileError(
                    "{$fnName}() can't be declared in this file: it imports {$imported}() with `use function`, and PHP function names ignore case. "
                    . "Import it under another name (`use function {$imported} as {$short}Data;`) or rename one of them",
                    ($this->toSource)($offsets[$nameIdx]),
                );
            }
            $route = $pendingRoute;
            $pendingRoute = null;
            if ($route !== null && ctype_upper($fnName[0]) && $route['method'] !== null && $route['method'] !== 'GET') {
                throw new CompileError("<{$fnName}> is a page, and pages answer GET. A function (lowercase name) with #[Route('{$route['path']}', method: '{$route['method']}')] answers {$route['method']} with JSON", $route['offset']);
            }

            $parenStartIdx = $this->nextSignificantIndex($tokens, $nameIdx + 1);
            if ($parenStartIdx === null || $tokens[$parenStartIdx] !== '(') {
                continue;
            }
            $parenEndIdx = $this->findMatching($tokens, $parenStartIdx, '(', ')');
            if ($parenEndIdx === null) {
                continue;
            }

            $paramsStartOffset = $offsets[$parenStartIdx] + 1;
            $paramsEndOffset = $offsets[$parenEndIdx];
            $signatureParams = substr($phpTemplate, $paramsStartOffset, $paramsEndOffset - $paramsStartOffset);

            $cursor = $this->nextSignificantIndex($tokens, $parenEndIdx + 1);
            $returnType = '';
            $bodyOpenIdx = null;
            while ($cursor !== null) {
                if ($tokens[$cursor] === '{') {
                    $bodyOpenIdx = $cursor;
                    $returnType = trim(substr($phpTemplate, $paramsEndOffset + 1, $offsets[$cursor] - ($paramsEndOffset + 1)));
                    break;
                }
                if ($tokens[$cursor] === ';') {
                    break;
                }
                $cursor = $this->nextSignificantIndex($tokens, $cursor + 1);
            }
            if ($bodyOpenIdx === null) {
                continue;
            }
            $bodyCloseIdx = $this->findMatching($tokens, $bodyOpenIdx, '{', '}');
            if ($bodyCloseIdx === null) {
                continue;
            }

            $bodyStartOffset = $offsets[$bodyOpenIdx] + 1;
            $bodyEndOffset = $offsets[$bodyCloseIdx];
            $params = $this->parseParams($tokens, $parenStartIdx + 1, $parenEndIdx);
            $declarations[] = [
                'name' => $fnName,
                'isComponent' => ctype_upper($fnName[0]),
                'signatureParams' => $signatureParams,
                'returnType' => $returnType,
                'params' => $params,
                'paramNames' => array_column($params, 'name'),
                'body' => substr($phpTemplate, $bodyStartOffset, $bodyEndOffset - $bodyStartOffset),
                'startOffset' => $offsets[$i],
                'endOffset' => $offsets[$bodyCloseIdx] + 1,
                'nameOffset' => $offsets[$nameIdx],
                'bodyStartOffset' => $bodyStartOffset,
                'bodyEndOffset' => $bodyEndOffset,
                'paramsOffset' => $paramsStartOffset,
                'route' => $route,
            ];
            if ($route !== null) {
                $this->checkRouteParams($route, $fnName, $params);
            }

            $i = $bodyCloseIdx;
        }

        return [
            'namespace' => $namespace,
            'functionImports' => $functionImports,
            'namespaceImports' => $namespaceImports,
            'declarations' => $declarations,
        ];
    }

    /** Index of the `]` closing the attribute group that starts at $start (a T_ATTRIBUTE `#[` token). */
    private function findAttributeEnd(array $tokens, int $start): ?int
    {
        $depth = 0;
        for ($i = $start, $n = count($tokens); $i < $n; $i++) {
            $t = $tokens[$i];
            if (is_array($t) ? $t[0] === T_ATTRIBUTE : $t === '[') {
                $depth++;
            } elseif ($t === ']') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }
        return null;
    }

    /**
     * The path of a Route attribute in an attribute group, if the group has one.
     *
     * @return array{path: string, offset: int, method: string|null}|null
     */
    private function parseRouteAttribute(string $group, int $offset): ?array
    {
        if (!preg_match('/(?<![\w\\\\])\\\\?(?:\w+\\\\)*Route\s*\(/', $group, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $args = substr($group, $m[0][1] + strlen($m[0][0]));
        $string = '(?:\'([^\'\\\\]*)\'|"([^"\\\\$]*)")';
        if (!preg_match('/^\s*(?:path\s*:\s*)?' . $string . '\s*(?:,\s*(?:method\s*:\s*)?' . $string . '\s*)?,?\s*\)/', $args, $a)) {
            throw new CompileError("Write the route as plain strings: #[Route('/blog/{slug}')] or #[Route('/api/posts', method: 'POST')]", $offset);
        }
        $path = ($a[2] ?? '') !== '' ? $a[2] : $a[1];
        $method = null;
        if (($a[3] ?? '') !== '' || ($a[4] ?? '') !== '') {
            $method = strtoupper(($a[4] ?? '') !== '' ? $a[4] : $a[3]);
            if (!in_array($method, \Lyn\Route::METHODS, true)) {
                throw new CompileError("A route's method is one of " . implode(', ', \Lyn\Route::METHODS) . ", not '{$method}'", $offset);
            }
        }
        if ($path === '' || $path[0] !== '/') {
            throw new CompileError("A route path starts with '/': #[Route('/{$path}')]", $offset);
        }
        foreach (explode('/', substr($path, 1)) as $segment) {
            if ($segment === '' && $path !== '/') {
                throw new CompileError("Route {$path} has an empty segment (//) or a trailing slash", $offset);
            }
            if ($segment !== '' && !preg_match('/^(?:[A-Za-z0-9._~-]+|\{[A-Za-z_][A-Za-z0-9_]*\})$/', $segment)) {
                throw new CompileError("Route segment '{$segment}' in {$path}: use letters, digits, - _ . ~, or a whole-segment parameter like {slug}", $offset);
            }
        }
        return ['path' => $path, 'offset' => $offset, 'method' => $method];
    }

    /**
     * Every {param} in a route is a parameter of the page component, and every required parameter is in
     * the route (the URL is the only place a page's props come from; optional ones come from the query).
     * A function's route (a JSON endpoint) only needs its {param}s to be parameters: the others come from the
     * query string or the request body.
     *
     * @param array{path: string, offset: int, method: string|null} $route
     * @param list<array{name: string, type: string, optional: bool, variadic: bool}> $params
     */
    private function checkRouteParams(array $route, string $fnName, array $params): void
    {
        preg_match_all('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', $route['path'], $m);
        $byName = array_column($params, null, 'name');
        $isPage = ctype_upper($fnName[0]);
        $label = $isPage ? "<{$fnName}>" : "{$fnName}()";
        $seen = [];
        foreach ($m[1] as $name) {
            if (isset($seen[$name])) {
                throw new CompileError("Route {$route['path']} uses {{$name}} twice", $route['offset']);
            }
            $seen[$name] = true;
            if (!isset($byName[$name])) {
                throw new CompileError("Route {$route['path']} has {{$name}}, but {$label} has no parameter \${$name}", $route['offset']);
            }
        }
        if (!$isPage) {
            return;
        }
        foreach ($params as $param) {
            if (!$param['optional'] && !$param['variadic'] && !isset($seen[$param['name']])) {
                throw new CompileError("<{$fnName}> needs \${$param['name']}, so route {$route['path']} must contain {{$param['name']}} (optional parameters come from the query string)", $route['offset']);
            }
        }
    }

    /**
     * Parses a top-level `use` statement starting at token $start, recording imports. $end receives the index of ';'.
     *
     * @param array<string, string> $functionImports lowercase alias => fully qualified name
     * @param array<string, string> $namespaceImports lowercase alias => fully qualified name (classes and namespaces)
     */
    private function parseUse(array $tokens, int $start, array $offsets, array &$functionImports, array &$namespaceImports, int &$end): void
    {
        $sig = [];
        $count = count($tokens);
        for ($j = $start + 1; $j < $count; $j++) {
            $t = $tokens[$j];
            if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            if ($t === ';') {
                break;
            }
            $sig[] = $t;
        }
        $end = $j;

        $kindOf = static fn (mixed $t): ?string => is_array($t)
            ? ($t[0] === T_FUNCTION ? 'function' : ($t[0] === T_CONST ? 'const' : null))
            : null;
        $nameOf = static fn (mixed $t): ?string => is_array($t) && in_array($t[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
            ? ltrim($t[1], '\\')
            : null;

        $defaultKind = 'class';
        $k = 0;
        if (isset($sig[0]) && $kindOf($sig[0]) !== null) {
            $defaultKind = $kindOf($sig[0]);
            $k = 1;
        }

        $add = static function (string $kind, string $fqn, ?string $alias) use (&$functionImports, &$namespaceImports): void {
            $alias ??= str_contains($fqn, '\\') ? substr($fqn, strrpos($fqn, '\\') + 1) : $fqn;
            if ($kind === 'function') {
                $functionImports[strtolower($alias)] = $fqn;
            } elseif ($kind === 'class') {
                $namespaceImports[strtolower($alias)] = $fqn;
            }
        };

        // Clauses separated by commas; a clause is `Name [as Alias]` or `Prefix\{ ... }`
        $n = count($sig);
        while ($k < $n) {
            $name = $nameOf($sig[$k] ?? null);
            if ($name === null) {
                return; // unusual syntax: PHP will report it
            }
            $k++;
            if (($sig[$k] ?? null) !== null && is_array($sig[$k]) && $sig[$k][0] === T_NS_SEPARATOR && ($sig[$k + 1] ?? null) === '{') {
                $k += 2;
                while ($k < $n && $sig[$k] !== '}') {
                    $kind = $defaultKind;
                    if ($kindOf($sig[$k]) !== null) {
                        $kind = $kindOf($sig[$k]);
                        $k++;
                    }
                    $inner = $nameOf($sig[$k] ?? null);
                    if ($inner === null) {
                        return;
                    }
                    $k++;
                    $alias = null;
                    if (is_array($sig[$k] ?? null) && $sig[$k][0] === T_AS) {
                        $alias = $nameOf($sig[$k + 1] ?? null);
                        $k += 2;
                    }
                    $add($kind, $name . '\\' . $inner, $alias);
                    if (($sig[$k] ?? null) === ',') {
                        $k++;
                    }
                }
                $k++; // '}'
            } else {
                $alias = null;
                if (is_array($sig[$k] ?? null) && $sig[$k][0] === T_AS) {
                    $alias = $nameOf($sig[$k + 1] ?? null);
                    $k += 2;
                }
                $add($defaultKind, $name, $alias);
            }
            if (($sig[$k] ?? null) === ',') {
                $k++;
            }
        }
    }

    /**
     * @return list<array{name: string, type: string, optional: bool, nullable: bool, variadic: bool, byRef: bool}>
     */
    private function parseParams(array $tokens, int $startIdx, int $endIdx): array
    {
        $params = [];
        $current = ['type' => '', 'name' => null, 'optional' => false, 'variadic' => false, 'byRef' => false];
        $depth = 0;
        $inDefault = false;
        $flush = static function () use (&$params, &$current): void {
            if ($current['name'] !== null) {
                $type = trim($current['type']);
                $lowerType = strtolower($type);
                $nullable = $type === '' || $lowerType === 'mixed' || str_starts_with($type, '?')
                    || in_array('null', array_map('trim', explode('|', $lowerType)), true);
                $params[] = [
                    'name' => $current['name'],
                    'type' => $type,
                    'optional' => $current['optional'] || $current['variadic'],
                    'nullable' => $nullable,
                    'variadic' => $current['variadic'],
                    'byRef' => $current['byRef'],
                ];
            }
            $current = ['type' => '', 'name' => null, 'optional' => false, 'variadic' => false, 'byRef' => false];
        };

        for ($i = $startIdx; $i < $endIdx; $i++) {
            $t = $tokens[$i];
            $id = is_array($t) ? $t[0] : $t;
            $text = is_array($t) ? $t[1] : $t;

            if ($id === T_ATTRIBUTE) {
                $depth++;
                continue;
            }
            if ($id === '(' || $id === '[' || $id === '{') {
                $depth++;
                continue;
            }
            if ($id === ')' || $id === ']' || $id === '}') {
                $depth--;
                continue;
            }
            if ($depth > 0) {
                continue;
            }
            if ($id === ',') {
                $flush();
                $inDefault = false;
                continue;
            }
            if ($inDefault) {
                continue;
            }
            if ($id === '=') {
                $current['optional'] = true;
                $inDefault = true;
            } elseif ($id === T_ELLIPSIS) {
                $current['variadic'] = true;
            } elseif ($id === '&' || $id === T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG || $id === T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG) {
                $current['byRef'] = true;
            } elseif ($id === T_VARIABLE) {
                $current['name'] = substr($text, 1);
            } elseif (in_array($id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_PUBLIC, T_PROTECTED, T_PRIVATE, T_READONLY], true)) {
                if ($id === T_WHITESPACE && $current['type'] !== '') {
                    $current['type'] .= '';
                }
            } elseif ($current['name'] === null) {
                $current['type'] .= $text;
            }
        }
        $flush();
        return $params;
    }

    /**
     * Backwards-compatible entry point: components only.
     *
     * @return ComponentDefinition[]
     */
    public function analyze(string $phpTemplate): array
    {
        return $this->analyzeFile($phpTemplate)['components'];
    }

    /**
     * Classifies the variables of a component body.
     *
     * @param string[] $paramNames
     * @return array{states: array<string, string>, derived: array<string, array{expr: string, offset: int}>, dependents: array<string, true>, locals: array<string, true>}
     */
    private function analyzeComponentBody(string $component, string $body, int $bodyOffset, array $paramNames): array
    {
        // Significant tokens with byte positions relative to $body
        $raw = token_get_all('<?php ' . $body);
        $toks = [];
        $pos = -6;
        foreach ($raw as $idx => $tok) {
            $text = is_array($tok) ? $tok[1] : $tok;
            $start = $pos;
            $pos += strlen($text);
            if ($idx === 0 || (is_array($tok) && in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true))) {
                continue;
            }
            $toks[] = ['t' => is_array($tok) ? $tok[0] : $tok, 'v' => $text, 'p' => $start];
        }
        $n = count($toks);
        $err = fn (string $msg, int $relPos): CompileError => new CompileError($msg, ($this->toSource)($bodyOffset + $relPos));

        $states = [];
        /** @var array<string, string> $contexts variable => context name, for $x = context('name', ...) */
        $contexts = [];

        $mentioned = [];
        /** @var list<array{var: string, op: string, from: int, to: int, blocks: list<int>, depth: int, p: int}> $assignments */
        $assignments = [];
        /** @var list<array{from: int, to: int, prev: int|null}> $blocks */
        $blocks = [];
        $blockStack = [];
        $stmtStart = 0;
        $lastClosedIfBlock = [];
        $foreachSubject = null;
        /**
         * Variables local to an arrow function or closure in the body: its parameters, and for a closure
         * everything not brought in with use (...). They are not the component's variables.
         * @var list<array{end: int, names: array<string, true>, except: array<string, true>|null}> $scopes
         */
        $scopes = [];

        for ($i = 0; $i < $n; $i++) {
            $t = $toks[$i]['t'];

            while ($scopes !== [] && $scopes[count($scopes) - 1]['end'] < $i) {
                array_pop($scopes);
            }
            if ($t === T_FN || ($t === T_FUNCTION && in_array($toks[$i + 1]['t'] ?? null, ['(', '&'], true))) {
                $open = $i + 1;
                while ($open < $n && $toks[$open]['t'] !== '(') {
                    $open++;
                }
                $close = $this->matchIn($toks, $open, '(', ')');
                $names = [];
                for ($k = $open + 1; $k < $close; $k++) {
                    if ($toks[$k]['t'] === T_VARIABLE) {
                        $names[substr($toks[$k]['v'], 1)] = true;
                    }
                }
                if ($t === T_FN) {
                    $arrow = $close + 1;
                    while ($arrow < $n && $toks[$arrow]['t'] !== T_DOUBLE_ARROW) {
                        $arrow++;
                    }
                    $scopes[] = ['end' => $this->statementEnd($toks, $arrow + 1), 'names' => $names, 'except' => null];
                } else {
                    $use = [];
                    $k = $close + 1;
                    if (($toks[$k]['t'] ?? null) === T_USE) {
                        $useClose = $this->matchIn($toks, $k + 1, '(', ')');
                        for ($u = $k + 2; $u < $useClose; $u++) {
                            if ($toks[$u]['t'] === T_VARIABLE) {
                                $use[substr($toks[$u]['v'], 1)] = true;
                            }
                        }
                        $k = $useClose + 1;
                    }
                    while ($k < $n && $toks[$k]['t'] !== '{') {
                        $k++;
                    }
                    $scopes[] = ['end' => $this->matchIn($toks, $k, '{', '}'), 'names' => $names, 'except' => $use];
                }
                $i = $close;
                continue;
            }
            if ($t === T_VARIABLE && $scopes !== []) {
                $name = substr($toks[$i]['v'], 1);
                $own = false;
                foreach ($scopes as $sc) {
                    if (isset($sc['names'][$name]) || ($sc['except'] !== null && !isset($sc['except'][$name]))) {
                        $own = true;
                        break;
                    }
                }
                if ($own) {
                    continue;
                }
            }

            if ($t === '{' || $t === T_CURLY_OPEN || $t === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth = count($blockStack);
                $headFirst = $toks[$stmtStart]['t'] ?? null;
                $prev = null;
                if (($headFirst === T_ELSE || $headFirst === T_ELSEIF) && isset($lastClosedIfBlock[$depth])) {
                    $prev = $lastClosedIfBlock[$depth];
                }
                $blocks[] = ['from' => $stmtStart, 'to' => $i, 'prev' => $prev, 'if' => in_array($headFirst, [T_IF, T_ELSE, T_ELSEIF], true)];
                $blockStack[] = count($blocks) - 1;
                $stmtStart = $i + 1;
                continue;
            }
            if ($t === '}') {
                $closed = array_pop($blockStack);
                $depth = count($blockStack);
                if ($closed !== null && $blocks[$closed]['if']) {
                    $lastClosedIfBlock[$depth] = $closed;
                } else {
                    unset($lastClosedIfBlock[$depth]);
                }
                $stmtStart = $i + 1;
                continue;
            }
            if ($t === ';') {
                $stmtStart = $i + 1;
                unset($lastClosedIfBlock[count($blockStack)]);
                continue;
            }

            // Declarations ($x = state(...)) are consumed below when their variable is reached, so a state()
            // call seen here is used some other way.
            if ($t === T_STRING && in_array(strtolower($toks[$i]['v']), ['state', 'usestate', 'context'], true) && ($toks[$i + 1]['t'] ?? null) === '(') {
                $before = $toks[$i - 1]['t'] ?? null;
                if (!in_array($before, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_NS_SEPARATOR], true)) {
                    $fn = strtolower($toks[$i]['v']) === 'context' ? 'context' : 'state';
                    throw $err("{$fn}() can only be used as \$name = {$fn}(...) at the top level of a component, not inside expressions, conditions or loops", $toks[$i]['p']);
                }
            }

            if ($t === T_FOREACH) {
                // foreach (<subject> as [$k =>] $v)
                $open = $i + 1;
                $close = $this->matchIn($toks, $open, '(', ')');
                $asIdx = null;
                for ($k = $open + 1; $k < $close; $k++) {
                    if ($toks[$k]['t'] === T_AS) {
                        $asIdx = $k;
                        break;
                    }
                }
                if ($asIdx !== null) {
                    for ($k = $asIdx + 1; $k < $close; $k++) {
                        if ($toks[$k]['t'] === T_VARIABLE) {
                            $var = substr($toks[$k]['v'], 1);
                            $mentioned[$var] = true;
                            $assignments[] = ['var' => $var, 'op' => 'foreach', 'from' => $open + 1, 'to' => $asIdx, 'blocks' => array_merge($blockStack, [count($blocks)]), 'depth' => 1, 'p' => $toks[$k]['p']];
                        }
                    }
                }
                continue;
            }

            if ($t !== T_VARIABLE) {
                continue;
            }
            $var = substr($toks[$i]['v'], 1);
            if ($var === 'this' || ($toks[$i - 1]['t'] ?? null) === T_OBJECT_OPERATOR) {
                continue;
            }
            $mentioned[$var] = true;

            // Pre-increment ++$x
            $before = $toks[$i - 1]['t'] ?? null;
            if ($before === T_INC || $before === T_DEC) {
                $assignments[] = ['var' => $var, 'op' => '++', 'from' => $i, 'to' => $i, 'blocks' => $blockStack, 'depth' => count($blockStack), 'p' => $toks[$i]['p']];
                continue;
            }

            // Walk $x[...]->y... to the assignment operator, if any
            $j = $i + 1;
            $mutation = false;
            while ($j < $n) {
                if ($toks[$j]['t'] === '[') {
                    $j = $this->matchIn($toks, $j, '[', ']') + 1;
                    $mutation = true;
                    continue;
                }
                if (in_array($toks[$j]['t'], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true) && ($toks[$j + 1]['t'] ?? null) === T_STRING) {
                    $j += 2;
                    $mutation = true;
                    continue;
                }
                break;
            }
            $opTok = $toks[$j]['t'] ?? null;
            if ($opTok === T_INC || $opTok === T_DEC) {
                $assignments[] = ['var' => $var, 'op' => '++', 'from' => $i, 'to' => $i, 'blocks' => $blockStack, 'depth' => count($blockStack), 'p' => $toks[$i]['p']];
                continue;
            }
            if ($opTok === null || !isset(self::ASSIGN_OPS[$opTok])) {
                continue;
            }
            if ($opTok === '=' && ($toks[$j + 1]['t'] ?? null) === '&') {
                $j++;
            }
            $rhsFrom = $j + 1;
            $rhsTo = $this->statementEnd($toks, $rhsFrom);
            $op = $mutation ? 'mut' : (is_string($opTok) ? $opTok : 'op=');

            // $x = state(...)
            $first = $toks[$rhsFrom] ?? null;
            if (!$mutation && $opTok === '=' && $first !== null && $first['t'] === T_STRING
                && in_array(strtolower($first['v']), ['state', 'usestate', 'context'], true) && ($toks[$rhsFrom + 1]['t'] ?? null) === '(') {
                $isContext = strtolower($first['v']) === 'context';
                $fn = $isContext ? 'context' : 'state';
                if ($blockStack !== []) {
                    throw $err("{$fn}() can only be used at the top level of a component, not inside if/loops/closures", $first['p']);
                }
                if (isset($states[$var])) {
                    throw $err("State \${$var} is declared twice in {$component}", $toks[$i]['p']);
                }
                if (in_array($var, $paramNames, true)) {
                    throw $err("State \${$var} has the same name as a parameter of {$component}; rename one of them", $toks[$i]['p']);
                }
                $callClose = $this->matchIn($toks, $rhsFrom + 1, '(', ')');
                $initFrom = $toks[$rhsFrom + 2]['p'] ?? $toks[$callClose]['p'];
                if ($isContext) {
                    // context('key', default): the key is a string literal, so every component naming it shares it
                    $keyTok = $toks[$rhsFrom + 2] ?? null;
                    $afterKey = $toks[$rhsFrom + 3]['t'] ?? null;
                    if ($keyTok === null || $keyTok['t'] !== T_CONSTANT_ENCAPSED_STRING || !in_array($afterKey, [',', ')'], true)) {
                        throw $err("context() takes the context's name as a plain string first: \${$var} = context('cart', [])", $first['p']);
                    }
                    $key = stripcslashes(substr($keyTok['v'], 1, -1));
                    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*$/', $key)) {
                        throw $err("Context name '{$key}' should be a simple name like 'cart' or 'user.theme'", $keyTok['p']);
                    }
                    $contexts[$var] = $key;
                    $initFrom = $afterKey === ',' ? ($toks[$rhsFrom + 4]['p'] ?? $toks[$callClose]['p']) : $toks[$callClose]['p'];
                }
                $init = trim(substr($body, $initFrom, $toks[$callClose]['p'] - $initFrom));
                $states[$var] = $init === '' ? 'null' : $init;
                $i = $callClose;
                continue;
            }

            $assignments[] = ['var' => $var, 'op' => $op, 'from' => $rhsFrom, 'to' => $rhsTo, 'blocks' => $blockStack, 'depth' => count($blockStack), 'p' => $toks[$i]['p']];
        }

        // State only changes in event handlers
        foreach ($assignments as $a) {
            if (isset($states[$a['var']])) {
                throw $err(
                    "State \${$a['var']} can only be changed in event handlers (onClick={() => ...}); the component body runs once, on the server",
                    $a['p'],
                );
            }
        }

        // Fixpoint: which variables depend on state, directly or through if/loop conditions
        $reactive = $states;
        $refs = function (int $from, int $to) use ($toks, &$reactive): bool {
            for ($k = $from; $k < $to; $k++) {
                if ($toks[$k]['t'] === T_VARIABLE && isset($reactive[substr($toks[$k]['v'], 1)])) {
                    return true;
                }
            }
            return false;
        };
        $dependent = [];
        do {
            $changed = false;
            $tainted = [];
            foreach ($blocks as $b => $block) {
                $tainted[$b] = $refs($block['from'], $block['to']) || ($block['prev'] !== null && ($tainted[$block['prev']] ?? false));
            }
            foreach ($assignments as $a) {
                if (isset($dependent[$a['var']])) {
                    continue;
                }
                $dep = $refs($a['from'], $a['to']);
                foreach ($a['blocks'] as $b) {
                    if ($tainted[$b] ?? false) {
                        $dep = true;
                    }
                }
                if ($dep) {
                    $dependent[$a['var']] = true;
                    $reactive[$a['var']] = true;
                    $changed = true;
                }
            }
        } while ($changed);

        $byVar = [];
        foreach ($assignments as $a) {
            $byVar[$a['var']][] = $a;
        }

        $derived = [];
        $dependents = [];
        foreach (array_keys($dependent) as $var) {
            $list = $byVar[$var];
            $a = $list[0];
            $isParam = in_array($var, $paramNames, true);
            if (count($list) === 1 && $a['op'] === '=' && $a['depth'] === 0 && !$isParam) {
                $from = $toks[$a['from']]['p'];
                $to = $a['to'] < $n ? $toks[$a['to']]['p'] : strlen($body);
                $derived[$var] = ['expr' => trim(substr($body, $from, $to - $from)), 'offset' => $bodyOffset + $from];
            } else {
                $dependents[$var] = true;
            }
        }

        $locals = [];
        foreach (array_merge(array_keys($mentioned), $paramNames) as $var) {
            if (!isset($states[$var]) && !isset($derived[$var]) && !isset($dependents[$var])) {
                $locals[$var] = true;
            }
        }

        return ['states' => $states, 'contexts' => $contexts, 'derived' => $derived, 'dependents' => $dependents, 'locals' => $locals];
    }

    /** Index of the token that ends the statement starting at $from (';' or a closing bracket of an enclosing group). */
    private function statementEnd(array $toks, int $from): int
    {
        $depth = 0;
        $n = count($toks);
        for ($k = $from; $k < $n; $k++) {
            $t = $toks[$k]['t'];
            if ($t === '(' || $t === '[' || $t === '{' || $t === T_CURLY_OPEN || $t === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;
            } elseif ($t === ')' || $t === ']' || $t === '}') {
                if ($depth === 0) {
                    return $k;
                }
                $depth--;
            } elseif (($t === ';' || $t === ',') && $depth === 0) {
                return $k;
            }
        }
        return $n;
    }

    private function matchIn(array $toks, int $open, string $openChar, string $closeChar): int
    {
        $depth = 0;
        $n = count($toks);
        for ($k = $open; $k < $n; $k++) {
            $t = $toks[$k]['t'];
            if ($t === $openChar || ($openChar === '{' && ($t === T_CURLY_OPEN || $t === T_DOLLAR_OPEN_CURLY_BRACES))) {
                $depth++;
            } elseif ($t === $closeChar) {
                $depth--;
                if ($depth === 0) {
                    return $k;
                }
            }
        }
        return $n - 1;
    }

    /** @return string[] */
    private function extractParamNames(array $tokens, int $startIdx, int $endIdx): array
    {
        $names = [];
        $depth = 0;
        for ($i = $startIdx; $i < $endIdx; $i++) {
            $t = $tokens[$i];
            if ($t === '(' || $t === '[') {
                $depth++;
            } elseif ($t === ')' || $t === ']') {
                $depth--;
            } elseif ($depth === 0 && is_array($t) && $t[0] === T_VARIABLE) {
                $names[] = substr($t[1], 1);
            }
        }
        return $names;
    }

    private function prevSignificant(array $tokens, int $idx): mixed
    {
        for ($i = $idx - 1; $i >= 0; $i--) {
            $t = $tokens[$i];
            if (is_array($t) && ($t[0] === T_WHITESPACE || $t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT)) {
                continue;
            }
            return is_array($t) ? $t[0] : $t;
        }
        return null;
    }

    private function nextSignificantIndex(array $tokens, int $start): ?int
    {
        $count = count($tokens);
        for ($i = $start; $i < $count; $i++) {
            $t = $tokens[$i];
            if (is_array($t) && ($t[0] === T_WHITESPACE || $t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT)) {
                continue;
            }
            return $i;
        }
        return null;
    }

    private function findMatching(array $tokens, int $openIdx, string $openChar, string $closeChar): ?int
    {
        $depth = 0;
        $count = count($tokens);
        for ($i = $openIdx; $i < $count; $i++) {
            $t = $tokens[$i];
            if (!is_array($t)) {
                if ($t === $openChar) {
                    $depth++;
                } elseif ($t === $closeChar) {
                    $depth--;
                    if ($depth === 0) {
                        return $i;
                    }
                }
            } elseif ($openChar === '{' && ($t[0] === T_CURLY_OPEN || $t[0] === T_DOLLAR_OPEN_CURLY_BRACES)) {
                $depth++;
            }
        }
        return null;
    }
}
