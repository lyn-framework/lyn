<?php

declare(strict_types=1);

namespace Lyn\Compiler\Ast;

final readonly class JsxElementNode implements JsxChildNode
{
    /**
     * @param JsxAttributeNode[] $attributes
     * @param JsxChildNode[] $children
     * @param int $offset byte offset of the opening '<' in the .lyn source
     */
    public function __construct(
        public string $tag,
        public bool $isFragment,
        public bool $isComponent,
        public array $attributes,
        public array $children,
        public int $offset = 0,
    ) {
    }
}
