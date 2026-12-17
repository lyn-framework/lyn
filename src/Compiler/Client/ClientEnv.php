<?php

declare(strict_types=1);

namespace Lyn\Compiler\Client;

use Closure;
use Lyn\Compiler\Ast\JsxElementNode;
use Lyn\Compiler\CompileError;
use Lyn\Compiler\ComponentAnalyzer;
use Lyn\Compiler\Project\CompileSession;
use Lyn\Compiler\Project\Resolver;
use Lyn\Compiler\Project\SourceUnit;
use Lyn\Compiler\Project\Symbol;

/**
 * What browser code in one file is compiled against: the names it can see (its namespace, its imports and
 * the project's declarations), and the session that collects server calls and functions compiled to JS.
 */
final class ClientEnv
{
    /** @var array<int, JsxElementNode> JSX nodes of the whole-file template */
    public readonly array $topNodes;

    /** @var Closure(int): int maps whole-file template offsets to source offsets */
    public readonly Closure $templateToSource;

    public readonly Resolver $resolver;

    public function __construct(
        public readonly SourceUnit $unit,
        public readonly CompileSession $session,
    ) {
        $this->topNodes = $unit->nodes;
        $this->templateToSource = $unit->toSource(...);
        $this->resolver = $session->resolverFor($unit);
    }

    /** Resolves a function name or component tag as written in this file. */
    public function resolve(string $written): ?Symbol
    {
        return $this->resolver->resolve($written);
    }

    public function unknownHint(string $written, string $kind): string
    {
        return $this->resolver->unknownHint($written, $kind);
    }

    public function markServerCall(Symbol $fn, int $callOffset): void
    {
        $this->session->markServerCall($fn, $this->unit->path, $callOffset);
    }

    /**
     * Whether $fn can run in the browser: compiles it to JavaScript if it can. One that can't (it uses PHP the
     * browser doesn't have, has a guard such as #[Auth], or calls such a function) runs on the server when
     * markup calls it. A mistake in it
     * (an undefined variable or function) is reported.
     */
    public function compilesToJs(Symbol $fn, int $callOffset): bool
    {
        $key = $fn->key();
        if (isset($this->session->serverOnly[$key])) {
            return false;
        }
        $this->declaration($fn, $callOffset); // a function missing from its file is an error either way
        try {
            $this->requireHelper($fn, $callOffset);
            return true;
        } catch (CompileError $e) {
            // A mistake in the function stays an error; only what the browser lacks sends it to the server
            if (preg_match('/Undefined variable \$|Function \S+\(\) is not defined/', $e->getMessage())) {
                throw $e;
            }
            // What the browser lacks, for `lyn list`: "PHP's serialize() is not available in the browser", without
            // the advice for code that calls it from markup
            $why = preg_replace('/^.*?, but: /s', '', $e->getMessage()) ?? $e->getMessage();
            $this->session->serverOnly[$key] = preg_replace('/(?<=\.) [A-Z].*$/s', '', $why) ?? $why;
            return false;
        }
    }

    /**
     * Makes sure $fn is compiled to JavaScript, compiling it (in its own file's context) on first use.
     *
     * @param int $callOffset source offset (in this file) of the call that needs it, for error messages
     */
    public function requireHelper(Symbol $fn, int $callOffset): void
    {
        $key = $fn->key();
        $session = $this->session;
        if (isset($session->helperJs[$key]) || isset($session->compiling[$key])) {
            return;
        }

        [$home, $decl] = $this->declaration($fn, $callOffset);
        foreach ($home->guardsOf($decl['name']) as $guard) {
            if ($guard['name'] !== 'Admin') {
                // In the browser nothing would check the guard, and everyone could read the function
                throw new CompileError("{$decl['name']}() has #[{$guard['name']}], so it runs on the server only", $callOffset);
            }
        }

        $session->compiling[$key] = true;
        try {
            $emitter = new Emitter($session->envFor($home), null);
            [$js, $deps] = $emitter->compileHelper($decl);
            $session->helperJs[$key] = $js;
            $session->helperDeps[$key] = $deps;
        } catch (CompileError $e) {
            $lead = "{$decl['name']}() is called from markup that updates in the browser, so it is compiled to JavaScript, but";
            if ($home === $this->unit) {
                throw new CompileError("{$lead}: {$e->reason}", $e->offset ?? $callOffset);
            }
            $located = $e->withLocation($home->source, $session->display($home->path));
            throw new CompileError("{$lead} at {$located->getMessage()}", $callOffset);
        } finally {
            unset($session->compiling[$key]);
        }
    }

    /**
     * Makes sure the browser can render component $c, which markup that re-renders in the browser shows: compiles
     * it (in its own file's context) into what __pe.c() renders, on first use. See Emitter::compileComponent().
     *
     * @param int $tagOffset source offset (in this file) of the tag, for error messages
     */
    public function requireComponent(Symbol $c, int $tagOffset): void
    {
        $key = $c->key();
        $session = $this->session;
        $session->log->recordJs($c); // this file's JavaScript holds the component's: it changes with its body
        if (isset($session->helperJs[$key]) || isset($session->compiling[$key])) {
            return;
        }
        $home = $c->path === $this->unit->path ? $this->unit : $session->unit($c->path);
        $decl = null;
        foreach ($home->declarations as $d) {
            if ($d['isComponent'] && strcasecmp($d['name'], $c->shortName()) === 0) {
                $decl = $d;
            }
        }
        if ($decl === null) {
            throw new CompileError("<{$c->shortName()}> could not be found in " . $session->display($c->path), $tagOffset);
        }

        $session->compiling[$key] = true;
        try {
            $definition = (new ComponentAnalyzer())->browserDefinition($decl, $home->toSource(...));
            $emitter = new Emitter($session->envFor($home), $definition);
            $session->helperJs[$key] = $emitter->compileComponent();
            $session->helperDeps[$key] = $emitter->usedHelpers();
        } catch (CompileError $e) {
            $lead = "<{$decl['name']}> is inside markup that re-renders in the browser, so the browser renders it, but";
            if ($home === $this->unit) {
                throw new CompileError("{$lead}: {$e->reason}", $e->offset ?? $tagOffset);
            }
            $located = $e->withLocation($home->source, $session->display($home->path));
            throw new CompileError("{$lead} at {$located->getMessage()}", $tagOffset);
        } finally {
            unset($session->compiling[$key]);
        }
    }

    /**
     * The permissions (JavaScript expressions) a component the browser renders asks for with #[Permission]. The
     * browser can't check the other guards a component may have.
     *
     * @return list<string>
     */
    public function componentPermissions(Symbol $c, int $tagOffset): array
    {
        $home = $c->path === $this->unit->path ? $this->unit : $this->session->unit($c->path);
        $keys = [];
        foreach ($home->guardsOf($c->shortName()) as $guard) {
            if ($guard['name'] === 'Auth') {
                throw new CompileError("<{$c->shortName()}> has #[Auth], which the browser can't check, but it is inside markup that re-renders in the browser. Show it outside that markup, or use #[Permission('...')]", $tagOffset);
            }
            if ($guard['name'] !== 'Permission' || preg_match('/\benforce\s*:\s*false\b/i', $guard['args']) === 1) {
                continue;
            }
            if (preg_match('/^(?:key\s*:\s*)?(?:\'([^\'\\\\]+)\'|"([^"\\\\$]+)")\s*(?:,|$)/', $guard['args'], $m) !== 1) {
                throw new CompileError("<{$c->shortName()}> is inside markup that re-renders in the browser, so write the key of its #[Permission] first, as a plain string: #[Permission('tasks.delete')]", $tagOffset);
            }
            $keys[] = (string) json_encode(($m[2] ?? '') !== '' ? $m[2] : $m[1], JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        return $keys;
    }

    /**
     * The file that declares $fn, and its declaration.
     *
     * @return array{0: SourceUnit, 1: array{name: string, params: string, paramsOffset: int, body: string, bodyOffset: int, offset: int}}
     */
    private function declaration(Symbol $fn, int $callOffset): array
    {
        $session = $this->session;
        $home = $fn->path === $this->unit->path ? $this->unit : $session->unit($fn->path);
        $decl = $home->functionDeclaration($fn->shortName());
        if ($decl === null) {
            throw new CompileError("{$fn->fqn}() could not be found in " . $session->display($fn->path), $callOffset);
        }
        return [$home, $decl];
    }

    /**
     * @param list<string> $keys lowercase FQNs
     * @return array<string, string> FQN => JS, including the functions those functions call
     */
    public function helperClosure(array $keys): array
    {
        $session = $this->session;
        $out = [];
        $seen = [];
        $queue = $keys;
        while ($queue !== []) {
            $key = array_shift($queue);
            if (isset($seen[$key]) || !isset($session->helperJs[$key])) {
                continue;
            }
            $seen[$key] = true;
            $fqn = $session->table->get($key)?->fqn ?? $key;
            $out[$fqn] = $session->helperJs[$key];
            foreach ($session->helperDeps[$key] ?? [] as $dep) {
                $queue[] = $dep;
            }
        }
        ksort($out);
        return $out;
    }

    /** JavaScript that refers to a compiled function: __pe.fn.name, or __pe.fn["Name\\Space\\name"]. */
    public static function fnRef(string $fqn): string
    {
        return preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*$/', $fqn)
            ? '__pe.fn.' . $fqn
            : '__pe.fn[' . json_encode($fqn, JSON_UNESCAPED_SLASHES) . ']';
    }
}
