<?php

declare(strict_types=1);

namespace Lyn\Compiler;

use Lyn\Compiler\Ast\JsxAttributeNode;
use Lyn\Compiler\Ast\JsxElementNode;
use Lyn\Compiler\Ast\JsxExprNode;
use Lyn\Compiler\Ast\JsxTextNode;
use Lyn\Compiler\Client\ClientEnv;
use Lyn\Compiler\Client\Scope;
use Lyn\Compiler\Project\Symbol;

/**
 * Emits the PHP that renders JSX on the server, and registers the browser bindings (events, reactive text,
 * attributes and blocks) of interactive components in the CompileState.
 */
final class PhpEmitter
{
    public function emitJsxNode(JsxElementNode $node, CompileState $state, bool $insideReactiveBlock = false): string
    {
        if ($node->isFragment) {
            $childrenPhp = $this->emitChildren($node->children, $state, $insideReactiveBlock);
            return '\\Lyn\\Runtime\\Html::fragment(' . implode(', ', $childrenPhp) . ')';
        }

        if ($node->isComponent) {
            return $this->emitComponentCall($node, $state, $insideReactiveBlock);
        }

        return $this->emitHtmlElement($node, $state, $insideReactiveBlock);
    }

    private function emitComponentCall(JsxElementNode $node, CompileState $state, bool $insideReactiveBlock): string
    {
        $name = $node->tag;
        if ($state->env !== null) {
            $name = $this->resolveComponent($node, $state->env)->fqn;
        }

        $propsPairs = [];
        foreach ($node->attributes as $attr) {
            $key = var_export($attr->name, true);
            if ($attr->isEventHandler() && $attr->expr !== null && !self::isBareVariable($attr->expr)) {
                $propsPairs[] = "{$key} => " . $this->handlerProp($node, $attr, $state, $insideReactiveBlock);
                continue;
            }
            if ($attr->kind === JsxAttributeNode::KIND_BOOL) {
                $propsPairs[] = "{$key} => true";
            } elseif ($attr->kind === JsxAttributeNode::KIND_STRING) {
                $propsPairs[] = "{$key} => " . var_export($attr->value, true);
            } elseif ($attr->expr !== null) {
                $valPhp = $this->emitExprNodePhp($attr->expr, $state, $insideReactiveBlock);
                $propsPairs[] = "{$key} => ({$valPhp})";
            }
        }

        $propsPhp = '[' . implode(', ', $propsPairs) . ']';
        $childrenPhp = $this->emitChildren($node->children, $state, $insideReactiveBlock);
        $childrenArg = 'null';
        if (count($childrenPhp) === 1) {
            $childrenArg = $childrenPhp[0];
        } elseif (count($childrenPhp) > 1) {
            $childrenArg = '\\Lyn\\Runtime\\Html::fragment(' . implode(', ', $childrenPhp) . ')';
        }

        $namePhp = var_export($name, true);
        return "\\Lyn\\Runtime\\ComponentRegistry::render({$namePhp}, {$propsPhp}, {$childrenArg})";
    }

    /**
     * An event handler given to a component: compiled into this component's script, and passed down as a
     * Handler that the child attaches to one of its elements with onClick={$onClick}.
     */
    private function handlerProp(JsxElementNode $node, JsxAttributeNode $attr, CompileState $state, bool $insideReactiveBlock): string
    {
        $client = $state->client;
        if ($client === null) {
            throw new CompileError(
                "Event handlers only work inside components (functions whose name starts with a capital letter); {$attr->name} on <{$node->tag}> is outside one",
                $attr->offset,
            );
        }
        if ($insideReactiveBlock) {
            throw new CompileError("<{$node->tag}> is inside markup that re-renders in the browser, where it can't receive event handlers", $attr->offset);
        }
        $client->beginCapture();
        $js = $client->handler($attr->expr, new Scope(), $attr->name);
        $captures = $client->endCapture();
        $id = $state->nextHandlerId++;
        $state->handlers[$id] = $js;
        return "\$__pe->handler({$id}" . $this->capturesArg($captures) . ')';
    }

    private static function isBareVariable(JsxExprNode $expr): bool
    {
        return (bool) preg_match('/^\s*\$[A-Za-z_][A-Za-z0-9_]*\s*$/', $expr->rawExpr);
    }

    /** Finds the component a tag refers to and checks the props given to it against its parameters. */
    private function resolveComponent(JsxElementNode $node, ClientEnv $env): Symbol
    {
        $tag = $node->tag;
        $symbol = $env->resolve($tag);
        if ($symbol === null) {
            $hint = $env->unknownHint($tag, Symbol::COMPONENT);
            throw new CompileError("Unknown component <{$tag}>." . ($hint !== '' ? $hint : ' Declare it with `function ' . $tag . '(...)` in a .lyn file of the project.'), $node->offset);
        }
        if (!$symbol->isComponent()) {
            throw new CompileError("<{$tag}> refers to the function {$symbol->fqn}(), which is not a component: component names start with a capital letter", $node->offset);
        }

        $params = $symbol->params;
        if (count($params) === 1 && $params[0]['name'] === 'props') {
            return $symbol; // receives every prop as one array
        }
        $byName = [];
        $variadic = false;
        foreach ($params as $param) {
            $byName[$param['name']] = $param;
            $variadic = $variadic || $param['variadic'];
        }

        $given = [];
        foreach ($node->attributes as $attr) {
            $given[$attr->name] = true;
            if (isset($byName[$attr->name]) || $variadic) {
                continue;
            }
            $props = array_values(array_filter(array_keys($byName), static fn (string $n): bool => $n !== 'children'));
            $message = "<{$tag}> has no prop '{$attr->name}'.";
            $close = array_values(array_filter($props, static fn (string $p): bool => levenshtein(strtolower($p), strtolower($attr->name)) <= 2));
            if ($close !== []) {
                $message .= " Did you mean '{$close[0]}'?";
            }
            $message .= $props === [] ? " {$symbol->fqn}() takes no props." : ' Its props are: ' . implode(', ', $props) . '.';
            throw new CompileError($message, $attr->offset);
        }

        $hasChildren = $node->children !== [];
        if ($hasChildren && !isset($byName['children']) && !$variadic) {
            throw new CompileError(
                "<{$tag}> doesn't take children. Add a `mixed \$children = null` parameter to {$symbol->fqn}() to render them, or remove the content between <{$tag}> and </{$tag}>",
                $node->offset,
            );
        }

        foreach ($params as $param) {
            if ($param['optional'] || isset($given[$param['name']])) {
                continue;
            }
            if ($param['name'] === 'children') {
                if (!$hasChildren) {
                    throw new CompileError("<{$tag}> needs children: put content between <{$tag}> and </{$tag}>", $node->offset);
                }
                continue;
            }
            throw new CompileError("<{$tag}> is missing the required prop '{$param['name']}'", $node->offset);
        }

        return $symbol;
    }

    private function emitHtmlElement(JsxElementNode $node, CompileState $state, bool $insideReactiveBlock): string
    {
        $elementId = null;
        $captures = [];
        $attrPairs = [];
        $client = $state->client;

        $ensureElementId = static function () use (&$elementId, $state): int {
            if ($elementId === null) {
                $elementId = $state->nextElementId++;
            }
            return $elementId;
        };

        $forwarded = [];
        foreach ($node->attributes as $attr) {
            if ($attr->isEventHandler() && $attr->expr !== null && self::isBareVariable($attr->expr)) {
                // A handler received as a prop: the component that wrote it attaches it in the browser
                if ($insideReactiveBlock) {
                    throw new CompileError(
                        "{$attr->name}={" . trim($attr->expr->rawExpr) . "} passes on a handler received as a prop, which can't be done inside markup that re-renders in the browser",
                        $attr->offset,
                    );
                }
                $forwarded[] = '[' . trim($attr->expr->templateExpr) . ', ' . var_export($attr->eventName(), true) . ', ' . var_export($attr->name, true) . ']';
                continue;
            }
            if ($attr->isEventHandler()) {
                if ($insideReactiveBlock) {
                    continue; // the browser renders this element and attaches the handler itself
                }
                if ($client === null) {
                    throw new CompileError(
                        "Event handlers only work inside components (functions whose name starts with a capital letter); {$attr->name} is outside one",
                        $attr->offset,
                    );
                }
                if ($attr->expr === null) {
                    throw new CompileError("{$attr->name} needs a function, for example {$attr->name}={() => ...}", $attr->offset);
                }
                $client->beginCapture();
                $js = $client->handler($attr->expr, new Scope(), $attr->name);
                $captures = array_merge($captures, $client->endCapture());
                $state->events[] = ['el' => $ensureElementId(), 'event' => $attr->eventName(), 'js' => $js];
                continue; // never rendered as an HTML attribute
            }

            $key = var_export($attr->name, true);
            if ($attr->kind === JsxAttributeNode::KIND_BOOL) {
                $attrPairs[] = "{$key} => true";
            } elseif ($attr->kind === JsxAttributeNode::KIND_STRING) {
                $attrPairs[] = "{$key} => " . var_export($attr->value, true);
            } elseif ($attr->expr !== null) {
                $valPhp = $this->emitExprNodePhp($attr->expr, $state, $insideReactiveBlock);
                $attrPairs[] = "{$key} => ({$valPhp})";

                if (!$insideReactiveBlock && $client !== null && $state->isReactiveExpression($attr->expr)) {
                    $client->beginCapture();
                    $js = $client->renderExpr($attr->expr, new Scope());
                    $captures = array_merge($captures, $client->endCapture());
                    $state->attrs[] = ['el' => $ensureElementId(), 'attr' => $attr->name, 'js' => $js];
                }
            }
        }

        if ($elementId !== null) {
            $attrPairs[] = "'data-pe-e' => \$__pe->element({$elementId}" . $this->capturesArg($captures) . ')';
        }
        if ($forwarded !== []) {
            $attrPairs[] = "'data-pe-h' => \\Lyn\\Runtime\\Handler::attribute([" . implode(', ', $forwarded) . '])';
        }

        $attrsPhp = '[' . implode(', ', $attrPairs) . ']';
        $childrenPhp = $this->emitChildren($node->children, $state, $insideReactiveBlock);
        $tagPhp = var_export($node->tag, true);
        $args = array_merge([$tagPhp, $attrsPhp], $childrenPhp);

        return '\\Lyn\\Runtime\\Html::element(' . implode(', ', $args) . ')';
    }

    /**
     * @param array $children
     * @return string[]
     */
    private function emitChildren(array $children, CompileState $state, bool $insideReactiveBlock): array
    {
        $out = [];
        foreach ($children as $child) {
            if ($child instanceof JsxTextNode) {
                $out[] = var_export($child->text, true);
            } elseif ($child instanceof JsxElementNode) {
                $out[] = $this->emitJsxNode($child, $state, $insideReactiveBlock);
            } elseif ($child instanceof JsxExprNode) {
                $out[] = $this->emitChildExpr($child, $state, $insideReactiveBlock);
            }
        }

        return $out;
    }

    private function emitChildExpr(JsxExprNode $child, CompileState $state, bool $insideReactiveBlock): string
    {
        $client = $state->client;
        $hasEvents = CompileState::containsEventHandlers($child);

        if ($insideReactiveBlock || $client === null || (!$hasEvents && !$state->isReactiveExpression($child))) {
            if ($hasEvents && $client === null && !$insideReactiveBlock) {
                foreach ($child->nestedJsx as $node) {
                    $this->emitJsxNode($node, $state); // reports the handler outside a component
                }
            }
            return '(' . $this->emitExprNodePhp($child, $state, $insideReactiveBlock) . ')';
        }

        $client->beginCapture();
        $js = $client->renderExpr($child, new Scope());
        $captures = $this->capturesArg($client->endCapture());

        // Expressions with markup (lists, conditionals) re-render as a block; plain values as text
        if ($child->nestedJsx !== []) {
            $bindingId = $state->nextBlockBindingId++;
            $state->blocks[$bindingId] = $js;
            $phpExpr = $this->emitExprNodePhp($child, $state, true);
            return "\$__pe->reactiveBlock({$bindingId}, ({$phpExpr}){$captures})";
        }

        $bindingId = $state->nextTextBindingId++;
        $state->texts[$bindingId] = $js;
        $phpExpr = $this->emitExprNodePhp($child, $state, false);
        return "\$__pe->reactiveText({$bindingId}, ({$phpExpr}){$captures})";
    }

    /** @param list<string> $names */
    private function capturesArg(array $names): string
    {
        $names = array_values(array_unique($names));
        if ($names === []) {
            return '';
        }
        sort($names);
        $pairs = array_map(static fn (string $n): string => var_export($n, true) . " => \${$n}", $names);
        return ', [' . implode(', ', $pairs) . ']';
    }

    public function emitExprNodePhp(JsxExprNode $expr, CompileState $state, bool $insideReactiveBlock = false): string
    {
        $php = $expr->templateExpr;
        foreach ($expr->nestedJsx as $id => $jsxNode) {
            $placeholder = "/*__PE_JSX_{$id}__*/";
            $emitted = $this->emitJsxNode($jsxNode, $state, $insideReactiveBlock);
            $php = str_replace($placeholder, $emitted, $php);
        }

        return $php;
    }
}
