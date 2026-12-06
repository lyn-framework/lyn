<?php

declare(strict_types=1);

namespace Lyn\Compiler\Project;

/**
 * The names a compilation looked up and what they resolved to (a fingerprint, or null when undefined).
 * A compiled file stays valid while every recorded lookup still gives the same answer.
 */
final class LookupLog
{
    /** Marks an entry made by recordJs() */
    private const JS = '#js';

    /** @var array<string, string|null> */
    private array $entries = [];

    public function record(string $fqn, ?Symbol $found): void
    {
        $this->entries[strtolower(ltrim($fqn, '\\'))] = $found?->fingerprint;
    }

    /**
     * Records that the compilation put $symbol's browser code into its own (a component markup the browser
     * re-renders shows): it stays valid while that code would come out the same.
     */
    public function recordJs(Symbol $symbol): void
    {
        $this->entries[$symbol->key() . self::JS] = $symbol->jsFingerprint;
    }

    /** @return array<string, string|null> */
    public function entries(): array
    {
        ksort($this->entries);
        return $this->entries;
    }

    /** @param array<string, string|null> $entries */
    public static function stillValid(array $entries, SymbolTable $table): bool
    {
        foreach ($entries as $fqn => $fingerprint) {
            $js = str_ends_with((string) $fqn, self::JS);
            $symbol = $table->get($js ? substr((string) $fqn, 0, -strlen(self::JS)) : (string) $fqn);
            if (($js ? $symbol?->jsFingerprint : $symbol?->fingerprint) !== $fingerprint) {
                return false;
            }
        }
        return true;
    }
}
