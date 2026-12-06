<?php

declare(strict_types=1);

namespace Lyn\Runtime;

use RuntimeException;

/**
 * An event handler passed to a component as a prop:
 *
 *     function Button(string $label, ?Handler $onClick = null): mixed
 *     {
 *         return <button class="btn" onClick={$onClick}>{$label}</button>;
 *     }
 *
 *     <Button label="Save" onClick={() => $saved = true} />
 *
 * The handler belongs to the component that wrote it (it changes that component's state); the receiving
 * component only says which element and event it is attached to.
 */
final readonly class Handler
{
    public function __construct(
        public string $instanceId,
        public int $id,
    ) {
    }

    /**
     * The data-pe-h attribute for an element: "pe-3:0:click pe-3:1:mouseenter".
     *
     * @param list<array{0: mixed, 1: string, 2: string}> $bindings [handler or null, DOM event, prop name]
     */
    public static function attribute(array $bindings): ?string
    {
        $parts = [];
        foreach ($bindings as [$handler, $event, $name]) {
            if ($handler === null) {
                continue;
            }
            if (!$handler instanceof self) {
                throw new RuntimeException("{$name} must be an event handler, such as {$name}={() => ...}, but it is " . get_debug_type($handler));
            }
            if ($handler->instanceId === '') {
                continue; // in markup the browser renders, which attaches the handler itself
            }
            $parts[] = "{$handler->instanceId}:{$handler->id}:{$event}";
        }
        return $parts === [] ? null : implode(' ', $parts);
    }
}
