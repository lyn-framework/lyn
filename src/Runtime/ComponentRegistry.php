<?php

declare(strict_types=1);

namespace Lyn\Runtime;

use ReflectionFunction;
use RuntimeException;

final class ComponentRegistry
{
    /** @var array<string, array{name: string, fn: callable}> lowercase name => declared name and function */
    private static array $components = [];

    /** @var array<string, string> */
    private static array $compiledScripts = [];

    /** @var array<string, bool> */
    private static array $usedComponents = [];

    /** @var ComponentContext[] */
    private static array $contextStack = [];

    private static int $instanceCounter = 0;

    /** Island ids are this prefix and a counter. Pages use a random one, so ids stay unique across navigations. */
    private static string $idPrefix = 'pe-';

    private static bool $expectingRenderEntry = false;

    public static function reset(): void
    {
        self::$components = [];
        self::$compiledScripts = [];
        self::$usedComponents = [];
        self::$contextStack = [];
        self::$instanceCounter = 0;
        self::$idPrefix = 'pe-';
        self::$expectingRenderEntry = false;
    }

    public static function resetRenderSession(string $idPrefix = 'pe-'): void
    {
        self::$usedComponents = [];
        self::$contextStack = [];
        self::$instanceCounter = 0;
        self::$idPrefix = $idPrefix;
        self::$expectingRenderEntry = false;
    }

    public static function consumeRenderEntry(): bool
    {
        if (!self::$expectingRenderEntry) {
            return false;
        }
        self::$expectingRenderEntry = false;
        return true;
    }

    public static function register(string $name, ?callable $callable = null, ?string $compiledJs = null): void
    {
        if ($callable !== null) {
            self::$components[strtolower($name)] = ['name' => $name, 'fn' => $callable];
        }
        if ($compiledJs !== null && $compiledJs !== '') {
            self::$compiledScripts[$name] = $compiledJs;
        }
    }

    public static function isCapitalizedComponentName(string $name): bool
    {
        $short = str_contains($name, '\\')
            ? substr($name, strrpos($name, '\\') + 1)
            : $name;

        return $short !== '' && ctype_upper($short[0]);
    }

    public static function currentContext(): ?ComponentContext
    {
        if (self::$contextStack === []) {
            return null;
        }

        return self::$contextStack[array_key_last(self::$contextStack)];
    }

    /**
     * Calls a server function for markup that updates in the browser, and records the result in the component
     * being rendered so the browser starts with it (compiled code calls this; see ComponentContext::recordCall).
     */
    public static function remember(string $fqn, callable $fn, mixed ...$args): mixed
    {
        $result = $fn(...$args);
        self::currentContext()?->recordCall($fqn, $args, $result);
        return $result;
    }

    public static function render(string $name, array $props = [], mixed $children = null): RawHtml
    {
        if (!self::isCapitalizedComponentName($name)) {
            throw new RuntimeException("Component '{$name}' must start with an uppercase letter.");
        }

        $name = ltrim($name, '\\');
        $entry = self::$components[strtolower($name)] ?? null;
        if ($entry === null && Loader::loadComponent($name)) {
            $entry = self::$components[strtolower($name)] ?? null;
        }
        if ($entry !== null) {
            $name = $entry['name'];
            $fn = $entry['fn'];
        } elseif (function_exists($name)) {
            $fn = $name;
        } else {
            throw new RuntimeException("Component '{$name}' is not defined.");
        }

        $instanceId = self::$idPrefix . self::$instanceCounter++;
        $context = new ComponentContext($name, $instanceId);

        self::$contextStack[] = $context;
        try {
            $args = self::bindArguments($fn, $props, $children, $context);
            self::$expectingRenderEntry = true;
            $result = $fn(...$args);
        } finally {
            self::$expectingRenderEntry = false;
            array_pop(self::$contextStack);
        }

        if ($result instanceof RawHtml) {
            $raw = $result;
        } elseif (is_array($result)) {
            $raw = new RawHtml(Html::renderChildren($result));
        } else {
            $raw = new RawHtml(Html::text($result));
        }

        if ($context->isInteractive()) {
            self::$usedComponents[$name] = true;
        }

        return $context->wrapOutput($raw);
    }

    /**
     * Collects compiled JS for all interactive components rendered during the current session
     * (or all registered scripts if $all is true).
     */
    public static function collectScripts(bool $all = false): string
    {
        $chunks = [];
        $names = $all ? array_keys(self::$compiledScripts) : array_keys(self::$usedComponents);
        foreach ($names as $name) {
            if (isset(self::$compiledScripts[$name])) {
                $chunks[] = self::$compiledScripts[$name];
            }
        }

        // What this code uses from the runtime comes first (modules, PHP functions): lyn.js doesn't carry it
        return BrowserRuntime::withComponents(implode("\n\n", $chunks));
    }

    private static function bindArguments(callable $fn, array $props, mixed $children, ComponentContext $context): array
    {
        $ref = new ReflectionFunction(\Closure::fromCallable($fn));
        $params = $ref->getParameters();

        $args = [];
        $remainingProps = $props;

        foreach ($params as $param) {
            $paramName = $param->getName();

            if ($paramName === 'children') {
                $val = $children ?? ($remainingProps['children'] ?? ($param->isDefaultValueAvailable() ? $param->getDefaultValue() : null));
                unset($remainingProps['children']);
                $args[] = $val;
                continue;
            }

            if ($paramName === 'props' && count($params) === 1) {
                $args[] = $props;
                return $args;
            }

            if (array_key_exists($paramName, $remainingProps)) {
                $val = $remainingProps[$paramName];
                unset($remainingProps[$paramName]);
                $args[] = $val;
            } elseif ($param->isDefaultValueAvailable()) {
                $args[] = $param->getDefaultValue();
            } elseif ($param->allowsNull()) {
                $args[] = null;
            } else {
                throw new RuntimeException("Missing required prop '{$paramName}' for <{$context->componentName}>.");
            }
        }

        return $args;
    }
}
