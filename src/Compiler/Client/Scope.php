<?php

declare(strict_types=1);

namespace Lyn\Compiler\Client;

/**
 * Lexical scope of browser code: lambda parameters, handler locals, foreach variables.
 *
 * Kinds: 'php' (a PHP $variable), 'js' (a JS value such as the event, which allows .member and method calls),
 * 'error' (a caught exception).
 */
final class Scope
{
    /** @var array<string, array{js: string, kind: string}> */
    private array $vars = [];

    /** @var array<string, true> local variables holding compiled async closures (call server functions) */
    private array $asyncVars = [];

    public function __construct(
        public readonly ?Scope $parent = null,
    ) {
    }

    public function child(): self
    {
        return new self($this);
    }

    /** Declares a PHP $variable (name without $) or, with $kind 'js', a bare JS identifier. */
    public function declare(string $name, string $kind, string $js): void
    {
        $this->vars[$name] = ['js' => $js, 'kind' => $kind];
        unset($this->asyncVars[$name]);
    }

    public function markAsync(string $name): void
    {
        $this->asyncVars[$name] = true;
    }

    public function isAsync(string $name): bool
    {
        for ($s = $this; $s !== null; $s = $s->parent) {
            if (isset($s->vars[$name])) {
                return isset($s->asyncVars[$name]);
            }
        }
        return false;
    }

    /** @return array{js: string, kind: string}|null */
    public function lookup(string $name): ?array
    {
        for ($s = $this; $s !== null; $s = $s->parent) {
            if (isset($s->vars[$name])) {
                return $s->vars[$name];
            }
        }
        return null;
    }

    /** The scope $name resolves to from here, or null. */
    public function owner(string $name): ?self
    {
        $s = $this;
        while ($s !== null && !isset($s->vars[$name])) {
            $s = $s->parent;
        }
        return $s;
    }

    /** Whether $name is declared in a scope above this one (not in this one or a child of it). */
    public function declaredAbove(string $name): bool
    {
        if (isset($this->vars[$name])) {
            return false;
        }
        for ($s = $this->parent; $s !== null; $s = $s->parent) {
            if (isset($s->vars[$name])) {
                return true;
            }
        }
        return false;
    }

    /** JS identifier for a PHP $variable: keeping the $ avoids clashes with JS reserved words and globals. */
    public static function phpVar(string $name): string
    {
        return '$' . $name;
    }
}
