<?php

declare(strict_types=1);

namespace Lyn\Compiler;

use Lyn\Compiler\Ast\ComponentDefinition;
use Lyn\Compiler\Ast\JsxElementNode;
use Lyn\Compiler\Client\ClientEnv;
use Lyn\Compiler\Project\CompileSession;
use Lyn\Compiler\Project\SourceUnit;
use Lyn\Compiler\Project\Symbol;

/**
 * Compiles a .lyn file into PHP (server rendering) and JavaScript (browser updates).
 *
 * A file is compiled against the symbols of its project (CompileSession): component tags and function
 * calls resolve to declarations in any file, following PHP's namespace rules. compile() treats a single
 * source as a project of one file.
 */
final class FileCompiler
{
    public function __construct(
        private readonly ComponentAnalyzer $analyzer = new ComponentAnalyzer(),
        private readonly PhpEmitter $phpEmitter = new PhpEmitter(),
        private readonly JsEmitter $jsEmitter = new JsEmitter(),
    ) {
    }

    /**
     * Compiles a file on its own: it can use only what it declares.
     *
     * @throws CompileError with line and column filled in
     */
    public function compile(string $source, ?string $path = null): CompiledFile
    {
        try {
            $unit = SourceUnit::parse($source, $path ?? '<source>');
            return $this->compileUnit($unit, CompileSession::standalone($unit));
        } catch (CompileError $e) {
            throw $e->withLocation($source, $path);
        }
    }

    /**
     * Compiles one file of a project.
     *
     * @throws CompileError with a source offset in $unit (call withLocation() to add line and column)
     */
    public function compileUnit(SourceUnit $unit, CompileSession $session): CompiledFile
    {
        $analysis = $this->analyzer->analyzeFile($unit->template, $unit->toSource(...));
        $env = $session->envFor($unit);
        $nodes = $unit->nodes;
        $template = $unit->template;

        $components = $analysis['components'];
        $componentNames = array_map(static fn (ComponentDefinition $c): string => $unit->qualify($c->name), $components);

        $allJsChunks = [];
        $out = '';
        $cursor = 0;

        foreach ($components as $comp) {
            if ($comp->startOffset > $cursor) {
                $out .= $this->replaceStaticJsx(substr($template, $cursor, $comp->startOffset - $cursor), $nodes, $env);
            }

            [$compPhp, $compJs] = $this->compileComponent($comp, $nodes, $env);
            $out .= $compPhp;
            if ($compJs !== '') {
                $allJsChunks[] = $compJs;
            }

            $cursor = $comp->endOffset;
        }

        if ($cursor < strlen($template)) {
            $out .= $this->replaceStaticJsx(substr($template, $cursor), $nodes, $env);
        }

        $out = rtrim($out) . "\n";

        // Functions of other files this file's PHP calls: PHP can't autoload functions, so load their files
        $dependencies = $this->phpDependencies($out, $unit, $session);
        if ($dependencies !== []) {
            $list = implode(', ', array_map(static fn (string $f): string => var_export($f, true), $dependencies));
            $out .= "\n// Functions declared in other .lyn files that this file calls\n"
                . "\\Lyn\\Runtime\\Loader::requireSymbols([{$list}]);\n";
        }

        $serverCalls = $session->serverCalls();
        $ownServerFunctions = [];
        foreach ($serverCalls as $call) {
            if ($call['path'] === $unit->path) {
                $ownServerFunctions[] = $call['fqn'];
            }
        }
        if ($ownServerFunctions !== []) {
            $out .= "\n// Functions called from event handlers: reachable from the browser through the RPC endpoint\n";
            foreach ($ownServerFunctions as $fqn) {
                $out .= '\\Lyn\\Runtime\\ServerRegistry::register(' . var_export($fqn, true) . ', \\' . $fqn . "(...));\n";
            }
        }

        return new CompiledFile(
            phpCode: $out,
            jsCode: implode("\n\n", $allJsChunks),
            componentNames: $componentNames,
            serverFunctions: array_values(array_map(static fn (array $c): string => $c['fqn'], $serverCalls)),
            namespace: $unit->namespace,
            serverCalls: $serverCalls,
            lookups: $session->log->entries(),
            dependencies: $dependencies,
        );
    }

    /**
     * @param array<int, JsxElementNode> $nodes
     * @return array{0: string, 1: string}
     */
    private function compileComponent(ComponentDefinition $comp, array $nodes, ClientEnv $env): array
    {
        $state = new CompileState($comp, $env);
        $body = $comp->body;

        // $var = state(...)  →  $var = $__pe->state('var', ...)
        // $var = context('name', ...)  →  $var = $__pe->context('var', 'name', ...)
        foreach ($comp->states as $varName => $initExpr) {
            $isContext = isset($comp->contexts[$varName]);
            $pattern = '/(\$' . preg_quote($varName, '/') . '\s*=\s*)' . ($isContext ? 'context' : '(?:state|useState)') . '\s*\(/i';
            $replacement = '$1$__pe->' . ($isContext ? 'context' : 'state') . '(' . var_export($varName, true) . ', ';
            $body = preg_replace($pattern, $replacement, $body, 1) ?? $body;
        }

        $body = preg_replace_callback('/\/\*__PE_JSX_(\d+)__\*\//', function (array $m) use ($nodes, $state): string {
            $id = (int) $m[1];
            return isset($nodes[$id]) ? $this->phpEmitter->emitJsxNode($nodes[$id], $state) : 'null';
        }, $body) ?? $body;

        $helpers = $env->helperClosure($state->client?->usedHelpers() ?? []);
        $jsCode = $this->jsEmitter->emitComponentScript($state, $helpers);
        $interactiveLine = $state->hasAnyInteractiveBindings() ? "\n    \$__pe->markInteractive();" : '';

        $nameExport = var_export($state->componentFqn(), true);
        $prologue = "\n    if (!\\Lyn\\Runtime\\ComponentRegistry::consumeRenderEntry()) { return \\Lyn\\Runtime\\ComponentRegistry::render({$nameExport}, get_defined_vars()); }\n    \$__pe = \\Lyn\\Runtime\\ComponentRegistry::currentContext();{$interactiveLine}";

        $returnTypePart = $comp->returnType !== '' ? ' ' . $comp->returnType : '';
        $fnPhp = "function {$comp->name}({$comp->signatureParams}){$returnTypePart} {{$prologue}{$body}}";

        // What the browser gets: minified once here, stored with the compiled PHP
        $browserJs = JsMinifier::minify($jsCode);
        $jsLiteral = $browserJs === ''
            ? 'null'
            : (!str_contains($browserJs, '__LYN_JS__') ? "<<<'__LYN_JS__'\n{$browserJs}\n__LYN_JS__" : var_export($browserJs, true));

        $registerPhp = "\n\\Lyn\\Runtime\\ComponentRegistry::register({$nameExport}, {$comp->name}(...), {$jsLiteral});";

        return [$fnPhp . $registerPhp, $jsCode];
    }

    /**
     * @param array<int, JsxElementNode> $nodes
     */
    private function replaceStaticJsx(string $code, array $nodes, ClientEnv $env): string
    {
        $staticState = new CompileState(null, $env);
        return preg_replace_callback('/\/\*__PE_JSX_(\d+)__\*\//', function (array $m) use ($nodes, $staticState): string {
            $id = (int) $m[1];
            return isset($nodes[$id]) ? $this->phpEmitter->emitJsxNode($nodes[$id], $staticState) : 'null';
        }, $code) ?? $code;
    }

    /**
     * Finds the calls in compiled PHP to functions (and components called as functions) declared in other files.
     *
     * @return list<string> fully qualified names, sorted
     */
    private function phpDependencies(string $php, SourceUnit $unit, CompileSession $session): array
    {
        $tokens = token_get_all($php);
        $significant = [];
        foreach ($tokens as $tok) {
            if (is_array($tok) && in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML, T_OPEN_TAG], true)) {
                continue;
            }
            $significant[] = $tok;
        }

        $resolver = $session->resolverFor($unit);
        $skipAfter = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST, T_USE, T_NAMESPACE, T_ATTRIBUTE];
        $deps = [];
        $count = count($significant);
        for ($i = 0; $i < $count; $i++) {
            $tok = $significant[$i];
            if (!is_array($tok) || !in_array($tok[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                continue;
            }
            if (($significant[$i + 1] ?? null) !== '(') {
                continue;
            }
            $prev = $significant[$i - 1] ?? null;
            if (is_array($prev) && in_array($prev[0], $skipAfter, true)) {
                continue;
            }
            $symbol = $resolver->resolve($tok[1]);
            if ($symbol !== null && $symbol->isComponent() && $tok[0] === T_STRING && $tok[1] !== $symbol->shortName()
                && function_exists($tok[1]) && (new \ReflectionFunction($tok[1]))->isInternal()) {
                throw new CompileError(
                    "{$tok[1]}() here calls the component {$symbol->shortName()}, not PHP's {$tok[1]}(): PHP function names ignore case, "
                    . "and {$symbol->shortName()} is declared in this namespace. Write \\{$tok[1]}(), or rename the component",
                    self::callOffset($unit->source, $tok[1]),
                );
            }
            if ($symbol !== null && $symbol->path !== $unit->path) {
                $deps[$symbol->fqn] = true;
            }
        }
        $deps = array_keys($deps);
        sort($deps);
        return $deps;
    }

    /** Offset of the first plain call $name(...) in $source (0 if there is none). */
    private static function callOffset(string $source, string $name): int
    {
        $re = '/(?<![\\w\\\\>:$])(?<!function )' . preg_quote($name, '/') . '\\s*\\(/';
        return preg_match($re, $source, $m, PREG_OFFSET_CAPTURE) === 1 ? $m[0][1] : 0;
    }
}
