<?php

declare(strict_types=1);

namespace Lyn\Routing;

/**
 * One JSON endpoint: a method, a URL pattern and the function that answers it (#[Route] on a lowercase function).
 */
final readonly class EndpointRoute
{
    /** @var list<string|null> literal segments, or null where a {param} goes */
    public array $literals;

    /** @var list<string> the {param} names, in order */
    public array $placeholders;

    /**
     * @param string $method GET, POST, PUT, PATCH or DELETE
     * @param string $path the pattern: /api/loans/{id}
     * @param string $function the function's fully qualified name
     * @param list<array{name: string, type: string, optional: bool, nullable: bool, variadic: bool, byRef: bool}> $params
     */
    public function __construct(
        public string $method,
        public string $path,
        public string $function,
        public array $params,
        public string $file,
        public int $offset,
    ) {
        $page = new PageRoute($path, $function, [], [], $file, $offset, true);
        $this->literals = $page->literals;
        $this->placeholders = $page->placeholders;
    }

    /** The pattern with parameter names removed, for spotting two routes that match the same URLs. */
    public function shape(): string
    {
        return '/' . implode('/', array_map(static fn (?string $l): string => $l ?? '{}', $this->literals));
    }

    /** Where the parameters that are not in the path come from. */
    public function takesBody(): bool
    {
        return in_array($this->method, ['POST', 'PUT', 'PATCH'], true);
    }

    /**
     * Matches decoded path segments against the pattern, converting {param}s to their parameters' types.
     *
     * @param list<string> $segments
     * @return array<string, mixed>|null the path's arguments, or null if the URL isn't this endpoint's
     */
    public function match(array $segments): ?array
    {
        if (count($segments) !== count($this->literals)) {
            return null;
        }
        $types = array_column($this->params, 'type', 'name');
        $args = [];
        $p = 0;
        foreach ($this->literals as $i => $literal) {
            if ($literal !== null) {
                if ($segments[$i] !== $literal) {
                    return null;
                }
                continue;
            }
            $name = $this->placeholders[$p++];
            $value = PageRoute::cast($segments[$i], $types[$name] ?? '');
            if ($value === null) {
                return null; // /api/loans/abc for int $id: not this endpoint
            }
            $args[$name] = $value;
        }
        return $args;
    }
}
