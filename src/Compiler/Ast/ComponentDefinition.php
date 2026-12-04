<?php

declare(strict_types=1);

namespace Lyn\Compiler\Ast;

final readonly class ComponentDefinition
{
    /**
     * @param string[] $paramNames
     * @param array<string, string> $states varName => initial PHP expression
     * @param array<string, array{expr: string, offset: int}> $derived variables computed from state in a single
     *        top-level assignment: the browser recomputes them from the expression (offset is a template offset)
     * @param array<string, true> $dependents variables that depend on state but can't be recomputed in the browser
     *        (assigned more than once, or inside an if/loop that depends on state)
     * @param array<string, true> $locals every other variable used in the body; the browser receives their
     *        server-side values when markup that updates in the browser reads them
     * @param array<string, string> $contexts state variables declared with context('name', ...): varName => name.
     *        They are also in $states; in the browser their value is shared by every island using the name
     */
    public function __construct(
        public string $name,
        public string $signatureParams,
        public string $returnType,
        public array $paramNames,
        public string $body,
        public int $startOffset,
        public int $endOffset,
        public int $bodyStartOffset,
        public int $bodyEndOffset,
        public array $states = [],
        public array $derived = [],
        public array $dependents = [],
        public array $locals = [],
        public array $contexts = [],
    ) {
    }

    /** @return list<string> state, derived and dependent variable names: markup that reads them updates in the browser */
    public function reactiveNames(): array
    {
        return array_merge(array_keys($this->states), array_keys($this->derived), array_keys($this->dependents));
    }
}
