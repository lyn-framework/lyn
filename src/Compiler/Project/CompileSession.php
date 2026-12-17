<?php

declare(strict_types=1);

namespace Lyn\Compiler\Project;

use Closure;
use Lyn\Compiler\Client\ClientEnv;

/**
 * State shared while compiling one file: the project's symbols, the other files it reaches into
 * (for functions compiled to JavaScript), what its handlers call on the server, and every name it looked up.
 */
final class CompileSession
{
    public readonly LookupLog $log;

    /** @var array<string, array{fqn: string, path: string, callers: list<array{path: string, offset: int}>}> lowercase FQN => call info */
    private array $serverCalls = [];

    /** @var array<string, string> lowercase FQN => compiled JS function, or a component's browser form (see ClientEnv::requireComponent()) */
    public array $helperJs = [];

    /** @var array<string, list<string>> lowercase FQN => lowercase FQNs of the helpers it calls */
    public array $helperDeps = [];

    /** @var array<string, true> */
    public array $compiling = [];

    /** @var array<string, string> lowercase FQNs of functions that can't be compiled to JS (markup calls them on the server) => why */
    public array $serverOnly = [];

    /** @var array<string, ClientEnv> */
    private array $envs = [];

    /** @var array<string, SourceUnit> */
    private array $units = [];

    /**
     * @param Closure(string): SourceUnit $loadUnit parses another file of the project on demand
     * @param Closure(string): string|null $displayPath how to show a path in messages
     */
    public function __construct(
        public readonly SymbolTable $table,
        private readonly Closure $loadUnit,
        private readonly ?Closure $displayPath = null,
    ) {
        $this->log = new LookupLog();
    }

    /** A one-file session: the file sees only its own declarations. */
    public static function standalone(SourceUnit $unit): self
    {
        $session = new self(SymbolTable::of($unit->symbols()), static fn (string $path): SourceUnit => $unit, basename(...));
        $session->units[$unit->path] = $unit;
        return $session;
    }

    public function unit(string $path): SourceUnit
    {
        return $this->units[$path] ??= ($this->loadUnit)($path);
    }

    public function envFor(SourceUnit $unit): ClientEnv
    {
        $this->units[$unit->path] ??= $unit;
        return $this->envs[$unit->path] ??= new ClientEnv($unit, $this);
    }

    public function resolverFor(SourceUnit $unit): Resolver
    {
        return new Resolver($unit, $this->table, $this->log, $this->displayPathFn());
    }

    public function display(string $path): string
    {
        return ($this->displayPathFn())($path);
    }

    public function markServerCall(Symbol $fn, string $callerPath, int $callerOffset): void
    {
        $key = $fn->key();
        $this->serverCalls[$key] ??= ['fqn' => $fn->fqn, 'path' => $fn->path, 'callers' => []];
        $this->serverCalls[$key]['callers'][] = ['path' => $callerPath, 'offset' => $callerOffset];
        // Markup calls it there because the browser can't run it: lyn list says why
        if (isset($this->serverOnly[$key])) {
            $this->serverCalls[$key]['why'] = $this->serverOnly[$key];
        }
    }

    /** @return array<string, array{fqn: string, path: string, callers: list<array{path: string, offset: int}>, why?: string}> */
    public function serverCalls(): array
    {
        return $this->serverCalls;
    }

    /** @return Closure(string): string */
    private function displayPathFn(): Closure
    {
        return $this->displayPath ?? static fn (string $p): string => $p;
    }
}
