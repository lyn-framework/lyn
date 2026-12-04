<?php

declare(strict_types=1);

namespace Lyn\Compiler\Client;

use Closure;
use Lyn\Compiler\Ast\JsxElementNode;
use Lyn\Compiler\CompileError;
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

        $home = $fn->path === $this->unit->path ? $this->unit : $session->unit($fn->path);
        $decl = $home->functionDeclaration($fn->shortName());
        if ($decl === null) {
            throw new CompileError("{$fn->fqn}() could not be found in " . $session->display($fn->path), $callOffset);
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
