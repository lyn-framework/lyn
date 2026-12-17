<?php

declare(strict_types=1);

namespace Lyn\Compiler\Project;

/**
 * A component or plain function declared at the top level of a .lyn file.
 */
final readonly class Symbol
{
    public const COMPONENT = 'component';
    public const FUNCTION = 'function';

    /**
     * @param string $fqn fully qualified name without a leading backslash, in its declared case
     * @param string $path the file that declares it
     * @param int $offset source offset of the declaration
     * @param list<array{name: string, type: string, optional: bool, nullable: bool, variadic: bool, byRef: bool}> $params
     * @param string $fingerprint changes whenever something other files compile against changes
     * @param string|null $route the path a #[Route] attribute gives this component or function
     * @param string|null $method the HTTP method of a function's #[Route] (a JSON endpoint): GET unless it says
     * @param string $jsFingerprint changes whenever the browser code compiled from it changes: a component's body
     *        matters only to files that compile it into their JavaScript (see LookupLog::recordJs())
     * @param list<string> $guards the guards (#[Auth], #[Middleware], ...) on it, as 'Name(arguments)': other files
     *        are compiled again when they change, since they decide where it may run
     */
    public function __construct(
        public string $fqn,
        public string $kind,
        public string $path,
        public int $offset,
        public array $params,
        public string $fingerprint,
        public ?string $route = null,
        public ?string $method = null,
        public string $jsFingerprint = '',
        public array $guards = [],
    ) {
    }

    public static function make(string $fqn, string $kind, string $path, int $offset, array $params, string $body, ?string $route = null, ?string $method = null, array $guards = []): self
    {
        // Components are rendered through the registry, so only their props matter to other files;
        // functions may be compiled into other files' JavaScript, so their bodies matter too.
        $fingerprint = sha1(json_encode([$fqn, $kind, $params, $kind === self::FUNCTION ? $body : '', $guards], JSON_THROW_ON_ERROR));
        $jsFingerprint = $kind === self::FUNCTION ? $fingerprint : sha1(json_encode([$fqn, $kind, $params, $body, $guards], JSON_THROW_ON_ERROR));
        return new self($fqn, $kind, $path, $offset, $params, $fingerprint, $route, $route !== null && $kind === self::FUNCTION ? ($method ?? 'GET') : null, $jsFingerprint, $guards);
    }

    /**
     * The guard on this component that runs only for a whole request (a page or layout), so not where the component
     * is used as a tag, or null.
     */
    public function requestGuard(): ?string
    {
        foreach ($this->guards as $guard) {
            $name = strtok($guard, '(');
            if (in_array($name, ['RateLimit', 'Middleware', 'Service'], true)) {
                return $name;
            }
        }
        return null;
    }

    public function isComponent(): bool
    {
        return $this->kind === self::COMPONENT;
    }

    public function shortName(): string
    {
        $pos = strrpos($this->fqn, '\\');
        return $pos === false ? $this->fqn : substr($this->fqn, $pos + 1);
    }

    public function key(): string
    {
        return strtolower($this->fqn);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'fqn' => $this->fqn,
            'kind' => $this->kind,
            'path' => $this->path,
            'offset' => $this->offset,
            'params' => $this->params,
            'fingerprint' => $this->fingerprint,
            'route' => $this->route,
            'method' => $this->method,
            'jsFingerprint' => $this->jsFingerprint,
            'guards' => $this->guards,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self($data['fqn'], $data['kind'], $data['path'], $data['offset'], $data['params'], $data['fingerprint'], $data['route'] ?? null, $data['method'] ?? null, $data['jsFingerprint'] ?? '', $data['guards'] ?? []);
    }
}
