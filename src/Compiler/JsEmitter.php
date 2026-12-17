<?php

declare(strict_types=1);

namespace Lyn\Compiler;

/**
 * Assembles the browser script of an interactive component from the bindings in its CompileState.
 */
final class JsEmitter
{
    /**
     * @param array<string, string> $helpers FQN => JS of the functions compiled to JS that the component's markup calls
     */
    public function emitComponentScript(CompileState $state, array $helpers = []): string
    {
        if ($state->component === null || !$state->hasAnyInteractiveBindings()) {
            return '';
        }

        $compName = json_encode($state->componentFqn(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $eventLines = [];
        foreach ($state->events as $ev) {
            $eventJson = json_encode($ev['event'], JSON_UNESCAPED_UNICODE);
            $eventLines[] = "    { el: {$ev['el']}, event: {$eventJson}, fn: " . self::indent($ev['js']) . ' }';
        }

        $textLines = [];
        foreach ($state->texts as $id => $jsExpr) {
            $textLines[] = "    {$id}: (s, p) => ({$jsExpr})";
        }

        $attrLines = [];
        foreach ($state->attrs as $attr) {
            $attrName = json_encode($attr['attr'], JSON_UNESCAPED_UNICODE);
            $attrLines[] = "    { el: {$attr['el']}, attr: {$attrName}, fn: (s, p) => ({$attr['js']}) }";
        }

        $blockLines = [];
        foreach ($state->blocks as $id => $jsExpr) {
            $blockLines[] = "    {$id}: (s, p) => ({$jsExpr})";
        }

        $eventsStr = $eventLines === [] ? '[]' : "[\n" . implode(",\n", $eventLines) . "\n  ]";
        $textsStr = $textLines === [] ? '{}' : "{\n" . implode(",\n", $textLines) . "\n  }";
        $attrsStr = $attrLines === [] ? '[]' : "[\n" . implode(",\n", $attrLines) . "\n  ]";
        $blocksStr = $blockLines === [] ? '{}' : "{\n" . implode(",\n", $blockLines) . "\n  }";

        $handlersPart = '';
        if ($state->handlers !== []) {
            $handlerLines = [];
            foreach ($state->handlers as $id => $js) {
                $handlerLines[] = "    {$id}: " . self::indent($js);
            }
            $handlersPart = ",\n  handlers: {\n" . implode(",\n", $handlerLines) . "\n  }";
        }

        // Shared state: variable => context name
        if ($state->component->contexts !== []) {
            $handlersPart .= ",\n  context: " . json_encode($state->component->contexts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        // Live subscriptions: triggers bundling of the `live` runtime module only on pages that use live()
        if ($state->component->lives !== []) {
            $handlersPart .= ",\n  live: true";
        }

        // Reactive Page::title(), Page::head(), Page::redirect() effects
        if ($state->page !== []) {
            $pageLines = [];
            foreach ($state->page as $p) {
                $kindJson = json_encode($p['kind'], JSON_UNESCAPED_UNICODE);
                $pageLines[] = "    { kind: {$kindJson}, fn: (s, p) => ({$p['js']}) }";
            }
            $handlersPart .= ",\n  page: [\n" . implode(",\n", $pageLines) . "\n  ]";
        }

        // Reactive call() external/async client wrappers
        if ($state->calls !== []) {
            $callLines = [];
            foreach ($state->calls as $c) {
                $props = ['vars: ' . json_encode($c['vars'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
                $props[] = 'lazy: ' . $c['lazy'];
                if (isset($c['fn'])) {
                    $props[] = 'fn: ' . self::indent($c['fn']);
                } else {
                    $props[] = 'url: (s, p) => (' . $c['url'] . ')';
                    foreach (['method', 'headers', 'body', 'credentials'] as $opt) {
                        if (isset($c[$opt])) {
                            $props[] = "{$opt}: (s, p) => (" . $c[$opt] . ')';
                        }
                    }
                }
                $callLines[] = '    { ' . implode(', ', $props) . ' }';
            }
            $handlersPart .= ",\n  calls: [\n" . implode(",\n", $callLines) . "\n  ]";
        }

        // Subscribes island to lyn:navigated when browser code reads Page::path()
        if ($state->usesPagePath) {
            $handlersPart .= ",\n  nav: true";
        }

        $prelude = '';
        foreach ($helpers as $fqn => $js) {
            $prelude .= \Lyn\Compiler\Client\ClientEnv::fnRef($fqn) . " = {$js};\n";
        }

        // Only what the component has: the runtime reads a missing entry as empty
        $parts = [];
        foreach (['events' => $eventsStr, 'texts' => $textsStr, 'attrs' => $attrsStr, 'blocks' => $blocksStr] as $key => $str) {
            if ($str !== '[]' && $str !== '{}') {
                $parts[] = "  {$key}: {$str}";
            }
        }
        $entries = implode(",\n", $parts) . ($parts === [] ? ltrim($handlersPart, ",\n") : $handlersPart);

        // In lyn.guard(): an exception in this component's code (its helpers, its registration) is reported with its
        // name, and the components after it on the page still register and hydrate
        return <<<JS
window.__lyn && window.__lyn.guard({$compName}, () => {
{$prelude}window.__lyn.register({$compName}, {
{$entries}
});
});
JS;
    }

    private static function indent(string $js): string
    {
        return str_replace("\n", "\n    ", $js);
    }
}
