<?php

declare(strict_types=1);

namespace Lyn\Compiler\Ast;

final readonly class JsxTextNode implements JsxChildNode
{
    public function __construct(
        public string $text,
    ) {
    }
}
