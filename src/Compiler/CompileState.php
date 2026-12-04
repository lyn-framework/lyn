<?php

declare(strict_types=1);

namespace Lyn\Compiler;

use Lyn\Compiler\Ast\ComponentDefinition;
use Lyn\Compiler\Ast\JsxElementNode;
use Lyn\Compiler\Ast\JsxExprNode;
use Lyn\Compiler\Client\ClientEnv;
use Lyn\Compiler\Client\Emitter;

/**
 * Per-component compile state: the browser bindings collected while emitting the component's PHP.
 */
final class CompileState
{
    public int $nextElementId = 0;
    public int $nextTextBindingId = 0;
    public int $nextBlockBindingId = 0;

    /** @var array<int, array{el: int, event: string, js: string}> */
    public array $events = [];

    /** @var array<int, string> */
    public array $texts = [];

    /** @var array<int, array{el: int, attr: string, js: string}> */
    public array $attrs = [];

    /** @var array<int, string> */
    public array $blocks = [];

    public int $nextHandlerId = 0;

    /** @var array<int, string> handlers passed to child components as props, by id */
    public array $handlers = [];

    public readonly ?Emitter $client;

    /**
     * @param ClientEnv|null $env the file's names and session; null only for markup compiled without a file
     */
    public function __construct(
        public readonly ?ComponentDefinition $component = null,
        public readonly ?ClientEnv $env = null,
    ) {
        $this->client = $component !== null && $env !== null ? new Emitter($env, $component) : null;
    }

    /** The component's fully qualified name, as registered and as used in the browser. */
    public function componentFqn(): string
    {
        if ($this->component === null) {
            return '';
        }
        return $this->env !== null ? $this->env->unit->qualify($this->component->name) : $this->component->name;
    }

    /** Whether the expression reads state, or values computed from state, and so must update in the browser. */
    public function isReactiveExpression(JsxExprNode|string $expr): bool
    {
        if ($this->component === null) {
            return false;
        }
        $reactive = array_flip($this->component->reactiveNames());
        if ($reactive === []) {
            return false;
        }
        $code = $expr instanceof JsxExprNode ? $expr->rawExpr : $expr;
        foreach (@token_get_all('<?php ' . $code) as $tok) {
            if (is_array($tok) && $tok[0] === T_VARIABLE && isset($reactive[substr($tok[1], 1)])) {
                return true;
            }
        }
        return false;
    }

    /** Whether JSX inside the expression has event handlers, which only the browser can attach. */
    public static function containsEventHandlers(JsxExprNode $expr): bool
    {
        foreach ($expr->nestedJsx as $node) {
            if (self::elementHasEvents($node)) {
                return true;
            }
        }
        return false;
    }

    private static function elementHasEvents(JsxElementNode $node): bool
    {
        foreach ($node->attributes as $attr) {
            if ($attr->isEventHandler()) {
                return true;
            }
            if ($attr->expr !== null && self::containsEventHandlers($attr->expr)) {
                return true;
            }
        }
        foreach ($node->children as $child) {
            if ($child instanceof JsxElementNode && self::elementHasEvents($child)) {
                return true;
            }
            if ($child instanceof JsxExprNode && self::containsEventHandlers($child)) {
                return true;
            }
        }
        return false;
    }

    public function hasAnyInteractiveBindings(): bool
    {
        if ($this->component !== null && $this->component->states !== []) {
            return true;
        }

        return $this->events !== []
            || $this->texts !== []
            || $this->attrs !== []
            || $this->blocks !== []
            || $this->handlers !== [];
    }
}
