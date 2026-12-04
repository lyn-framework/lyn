<?php

declare(strict_types=1);

namespace Lyn\Compiler\Ast;

final readonly class JsxAttributeNode
{
    public const KIND_STRING = 'string';
    public const KIND_BOOL = 'bool';
    public const KIND_EXPR = 'expr';

    /** React-style event prop names whose DOM event name is not simply the lowercased suffix. */
    private const EVENT_ALIASES = [
        'doubleclick' => 'dblclick',
    ];

    public function __construct(
        public string $name,
        public string $kind,
        public string $value = '',
        public ?JsxExprNode $expr = null,
        public int $offset = 0,
    ) {
    }

    public function isEventHandler(): bool
    {
        return strlen($this->name) > 2
            && str_starts_with($this->name, 'on')
            && ctype_upper($this->name[2]);
    }

    public function eventName(): string
    {
        $name = strtolower(substr($this->name, 2));
        return self::EVENT_ALIASES[$name] ?? $name;
    }
}
