<?php

declare(strict_types=1);

namespace Lyn\Compiler\Project;

/**
 * The names a compilation looked up and what they resolved to (a fingerprint, or null when undefined).
 * A compiled file stays valid while every recorded lookup still gives the same answer.
 */
final class LookupLog
{
    /** @var array<string, string|null> */
    private array $entries = [];

    public function record(string $fqn, ?Symbol $found): void
    {
        $this->entries[strtolower(ltrim($fqn, '\\'))] = $found?->fingerprint;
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
            if ($table->get($fqn)?->fingerprint !== $fingerprint) {
                return false;
            }
        }
        return true;
    }
}
