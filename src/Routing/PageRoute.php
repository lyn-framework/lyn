<?php

declare(strict_types=1);

namespace Lyn\Routing;

/**
 * One page: a URL pattern and the component that renders it, inside its layouts.
 */
final readonly class PageRoute
{
    /** @var list<string|null> literal segments, or null where a {param} goes */
    public array $literals;

    /** @var list<string> the {param} names, in order */
    public array $placeholders;

    /**
     * @param string $path the pattern: /blog/{slug}
     * @param string $component the page component's fully qualified name
     * @param list<array{name: string, type: string, optional: bool, nullable: bool, variadic: bool, byRef: bool}> $params
     * @param list<string> $layouts layout components, outermost first
     * @param bool $explicit whether #[Route] gave the path (otherwise the file's place in the pages folder)
     */
    public function __construct(
        public string $path,
        public string $component,
        public array $params,
        public array $layouts,
        public string $file,
        public int $offset,
        public bool $explicit,
    ) {
        $literals = [];
        $placeholders = [];
        foreach (self::segments($path) as $segment) {
            if (preg_match('/^\{([A-Za-z_][A-Za-z0-9_]*)\}$/', $segment, $m)) {
                $literals[] = null;
                $placeholders[] = $m[1];
            } else {
                $literals[] = $segment;
            }
        }
        $this->literals = $literals;
        $this->placeholders = $placeholders;
    }

    /** @return list<string> */
    public static function segments(string $path): array
    {
        $trimmed = trim($path, '/');
        return $trimmed === '' ? [] : explode('/', $trimmed);
    }

    /** The pattern with parameter names removed, for spotting two routes that match the same URLs. */
    public function shape(): string
    {
        return '/' . implode('/', array_map(static fn (?string $l): string => $l ?? '{}', $this->literals));
    }

    /**
     * Matches decoded path segments and the query string against this route.
     *
     * @param list<string> $segments
     * @param array<string, mixed> $query
     * @return array<string, mixed>|null the page component's props, or null if the URL isn't this page's
     */
    public function match(array $segments, array $query): ?array
    {
        if (count($segments) !== count($this->literals)) {
            return null;
        }
        $params = array_column($this->params, null, 'name');
        $props = [];
        $p = 0;
        foreach ($this->literals as $i => $literal) {
            if ($literal !== null) {
                if ($segments[$i] !== $literal) {
                    return null;
                }
                continue;
            }
            $name = $this->placeholders[$p++];
            $value = self::cast($segments[$i], $params[$name]['type'] ?? '');
            if ($value === null) {
                return null; // /users/abc for int $id: not this page
            }
            $props[$name] = $value;
        }
        foreach ($this->params as $param) {
            $name = $param['name'];
            if (isset($props[$name]) || !$param['optional'] || !array_key_exists($name, $query)) {
                continue;
            }
            $value = self::cast($query[$name], $param['type']);
            if ($value !== null) {
                $props[$name] = $value; // a malformed query value falls back to the parameter's default
            }
        }
        return $props;
    }

    /**
     * The URL of this page with the given props: path parameters in the path, the others in the query.
     *
     * @param array<string, mixed> $props
     */
    public function url(array $props = [], ?\Closure $load = null): string
    {
        $known = array_column($this->params, 'name');
        foreach (array_keys($props) as $name) {
            if (!in_array($name, $known, true)) {
                throw new \InvalidArgumentException("<{$this->component}> has no parameter \${$name}");
            }
        }
        $parts = [];
        $p = 0;
        foreach ($this->literals as $literal) {
            if ($literal !== null) {
                $parts[] = $literal;
                continue;
            }
            $name = $this->placeholders[$p++];
            if (!array_key_exists($name, $props) || $props[$name] === null || $props[$name] === '') {
                throw new \InvalidArgumentException("The URL of <{$this->component}> needs \${$name}");
            }
            $parts[] = rawurlencode(self::stringify($props[$name]));
            unset($props[$name]);
        }
        $url = '/' . implode('/', $parts);
        // A value equal to the parameter's default stays out of the URL: /products, not /products?q=
        $defaults = $props === [] ? [] : $this->defaults($load);
        $props = array_filter(
            $props,
            static fn (mixed $v, string $k): bool => $v !== null && !(array_key_exists($k, $defaults) && $defaults[$k] === $v),
            ARRAY_FILTER_USE_BOTH,
        );
        $query = array_map(static fn (mixed $v): mixed => is_bool($v) ? (int) $v : $v, $props);
        return $query === [] ? $url : $url . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array<string, mixed> the page component's parameters that have default values */
    private function defaults(?\Closure $load): array
    {
        if (!function_exists($this->component)) {
            try {
                $load !== null ? $load($this->component) : \Lyn\Runtime\Loader::loadComponent($this->component);
            } catch (\Throwable) {
                // not loadable (a compile error elsewhere shows up when the page renders): keep values in the URL
            }
        }
        $defaults = [];
        if (function_exists($this->component)) {
            foreach ((new \ReflectionFunction($this->component))->getParameters() as $param) {
                if ($param->isDefaultValueAvailable()) {
                    try {
                        $defaults[$param->getName()] = $param->getDefaultValue();
                    } catch (\Throwable) {
                        // a default that needs a missing constant: keep the value in the URL
                    }
                }
            }
        }
        return $defaults;
    }

    /** Converts a URL value to a parameter's type; null when it can't be. */
    public static function cast(mixed $value, string $type): mixed
    {
        $types = array_map(static fn (string $t): string => strtolower(ltrim(trim($t), '?\\')), explode('|', $type === '' ? 'mixed' : $type));
        if (is_array($value)) {
            return in_array('array', $types, true) || in_array('mixed', $types, true) || in_array('iterable', $types, true) ? $value : null;
        }
        if (!is_string($value)) {
            return null;
        }
        if (in_array('string', $types, true) || in_array('mixed', $types, true)) {
            return $value;
        }
        if (in_array('int', $types, true) && preg_match('/^-?(0|[1-9][0-9]{0,18})$/', $value) && filter_var($value, FILTER_VALIDATE_INT) !== false) {
            return (int) $value;
        }
        if (in_array('float', $types, true) && is_numeric($value) && is_finite((float) $value)) {
            return (float) $value;
        }
        if (in_array('bool', $types, true)) {
            return match (strtolower($value)) {
                '1', 'true', 'on', 'yes' => true,
                '0', 'false', 'off', 'no' => false,
                default => null,
            };
        }
        return null;
    }

    private static function stringify(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? '1' : '0',
            is_scalar($value), $value instanceof \Stringable => (string) $value,
            default => throw new \InvalidArgumentException('A path parameter must be a string or a number'),
        };
    }
}
