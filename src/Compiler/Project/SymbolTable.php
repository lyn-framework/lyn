<?php

declare(strict_types=1);

namespace Lyn\Compiler\Project;

/**
 * Every component and plain function of a project, by fully qualified name (case-insensitive, like PHP).
 */
final class SymbolTable
{
    /** @var array<string, Symbol> lowercase FQN => symbol */
    private array $symbols = [];

    /** @var array<string, string> path => why its symbols are missing */
    private array $brokenFiles = [];

    /** @param iterable<Symbol> $symbols */
    public static function of(iterable $symbols): self
    {
        $table = new self();
        foreach ($symbols as $symbol) {
            $table->add($symbol);
        }
        return $table;
    }

    /** Adds a symbol; returns the already registered symbol with the same name instead, if there is one. */
    public function add(Symbol $symbol): ?Symbol
    {
        $key = $symbol->key();
        if (isset($this->symbols[$key])) {
            return $this->symbols[$key];
        }
        $this->symbols[$key] = $symbol;
        return null;
    }

    public function get(string $fqn): ?Symbol
    {
        return $this->symbols[strtolower(ltrim($fqn, '\\'))] ?? null;
    }

    /** @return array<string, Symbol> */
    public function all(): array
    {
        return $this->symbols;
    }

    /** @return list<Symbol> symbols whose short name matches, case-insensitively */
    public function withShortName(string $short): array
    {
        $out = [];
        foreach ($this->symbols as $symbol) {
            if (strcasecmp($symbol->shortName(), $short) === 0) {
                $out[] = $symbol;
            }
        }
        return $out;
    }

    /** @return list<Symbol> symbols of the given kind whose short name is close to $short */
    public function similar(string $short, string $kind): array
    {
        $lower = strtolower($short);
        // Swapped letters (Crad for Card) count as two edits, so short names allow two.
        $limit = strlen($lower) <= 3 ? 1 : (strlen($lower) <= 10 ? 2 : 3);
        $found = [];
        foreach ($this->symbols as $symbol) {
            if ($symbol->kind !== $kind) {
                continue;
            }
            $candidate = strtolower($symbol->shortName());
            $distance = levenshtein($candidate, $lower);
            if ($candidate !== $lower && $distance <= $limit) {
                $found[] = [$distance, $symbol];
            }
        }
        usort($found, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        return array_column($found, 1);
    }

    /** @var array<string, array{0: int, 1: int}> */
    private array $brokenAt = [];

    public function markBroken(string $path, string $reason, ?int $line = null, ?int $column = null): void
    {
        $this->brokenFiles[$path] = $reason;
        if ($line !== null) {
            $this->brokenAt[$path] = [$line, $column ?? 1];
        }
    }

    /** @return array{0: int, 1: int}|null where the problem in a broken file is */
    public function brokenAt(string $path): ?array
    {
        return $this->brokenAt[$path] ?? null;
    }

    /** @return array<string, string> */
    public function brokenFiles(): array
    {
        return $this->brokenFiles;
    }
}
