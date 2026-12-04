<?php

declare(strict_types=1);

namespace Lyn\Compiler;

final readonly class CompiledFile
{
    /**
     * @param list<string> $componentNames fully qualified names of the components the file declares
     * @param list<string> $serverFunctions fully qualified names of the functions this file's event handlers
     *        call (declared here or in other files); only functions some handler calls are reachable over RPC
     * @param array<string, array{fqn: string, path: string, callers: list<array{path: string, offset: int}>}> $serverCalls
     *        the same, with where each function is declared and where it is called
     * @param array<string, string|null> $lookups names the compilation resolved => fingerprint (null: undefined);
     *        the output stays valid while they resolve the same way
     * @param list<string> $dependencies functions declared in other files that this file's PHP calls
     */
    public function __construct(
        public string $phpCode,
        public string $jsCode,
        public array $componentNames,
        public array $serverFunctions = [],
        public string $namespace = '',
        public array $serverCalls = [],
        public array $lookups = [],
        public array $dependencies = [],
    ) {
    }
}
