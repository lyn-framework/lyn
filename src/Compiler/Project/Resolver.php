<?php

declare(strict_types=1);

namespace Lyn\Compiler\Project;

use Closure;

/**
 * Resolves function names and component tags written in one file, with PHP's rules:
 *  - `\A\b` is fully qualified;
 *  - `A\b` is relative to an imported namespace `A`, or else to the current namespace;
 *  - `b` is a `use function` alias, or else `Current\Namespace\b`, or else the global `b`.
 * Component tags resolve like unqualified function names.
 *
 * Every name looked up is recorded with what it resolved to, so a compiled file can be reused only
 * while those lookups give the same answers.
 */
final class Resolver
{
    /**
     * @param Closure(string): string $displayPath how to show a file path in messages
     */
    public function __construct(
        private readonly SourceUnit $unit,
        private readonly SymbolTable $table,
        private readonly LookupLog $log,
        private readonly Closure $displayPath,
    ) {
    }

    public function resolve(string $written): ?Symbol
    {
        if (str_starts_with($written, '\\')) {
            return $this->lookup(substr($written, 1));
        }
        if (str_contains($written, '\\')) {
            $first = strstr($written, '\\', true);
            $rest = substr($written, strlen($first));
            $prefix = $this->unit->namespaceImports[strtolower($first)] ?? $this->unit->qualify($first);
            return $this->lookup($prefix . $rest);
        }
        $alias = $this->unit->functionImports[strtolower($written)] ?? null;
        if ($alias !== null) {
            return $this->lookup($alias);
        }
        if ($this->unit->namespace !== '') {
            $found = $this->lookup($this->unit->qualify($written));
            if ($found !== null) {
                return $found;
            }
        }
        return $this->lookup($written);
    }

    /** The name a `use function` import gives, if any (to explain why an imported name is missing). */
    public function importedAs(string $written): ?string
    {
        return $this->unit->functionImports[strtolower($written)] ?? null;
    }

    /** A sentence that helps fix a name that didn't resolve, or '' if there is nothing useful to say. */
    public function unknownHint(string $written, string $kind): string
    {
        $short = ltrim(str_contains($written, '\\') ? substr($written, strrpos($written, '\\') + 1) : $written, '\\');
        $elsewhere = array_values(array_filter(
            $this->table->withShortName($short),
            static fn (Symbol $s): bool => $s->kind === $kind,
        ));
        $imported = $this->importedAs($written);
        if ($imported !== null) {
            $hint = " It is imported with `use function {$imported};`, but no .lyn file in the project declares {$imported}.";
            if ($elsewhere !== []) {
                $s = $elsewhere[0];
                $hint .= " {$s->fqn} is declared in " . ($this->displayPath)($s->path) . "; import that instead: `use function {$s->fqn};`";
            }
            return $hint;
        }

        if ($elsewhere !== []) {
            $s = $elsewhere[0];
            $where = ($this->displayPath)($s->path);
            return " {$s->fqn} is declared in {$where}; import it with `use function {$s->fqn};`";
        }

        $similar = $this->table->similar($short, $kind);
        if ($similar !== []) {
            $names = array_map(
                fn (Symbol $s): string => $kind === Symbol::COMPONENT ? "<{$s->shortName()}> ({$s->fqn})" : "{$s->fqn}()",
                array_slice($similar, 0, 3),
            );
            return ' Did you mean ' . implode(' or ', $names) . '?';
        }

        $broken = $this->table->brokenFiles();
        if ($broken !== []) {
            $paths = array_map($this->displayPath, array_slice(array_keys($broken), 0, 3));
            return ' (These files have errors and were skipped, which may be why: ' . implode(', ', $paths) . '.)';
        }
        return '';
    }

    private function lookup(string $fqn): ?Symbol
    {
        $symbol = $this->table->get($fqn);
        $this->log->record($fqn, $symbol);
        return $symbol;
    }
}
