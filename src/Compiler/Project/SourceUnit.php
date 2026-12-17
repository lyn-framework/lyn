<?php

declare(strict_types=1);

namespace Lyn\Compiler\Project;

use Lyn\Compiler\Ast\JsxElementNode;
use Lyn\Compiler\Ast\JsxExprNode;
use Lyn\Compiler\ComponentAnalyzer;
use Lyn\Compiler\JsxParser;
use Lyn\Compiler\LocalHandlers;

/**
 * A .lyn file after JSX extraction and declaration discovery: what other files need to see of it.
 */
final class SourceUnit
{
    /**
     * @param array<int, JsxElementNode> $nodes
     * @param list<array{0: int, 1: int, 2: int, 3: int}> $placeholders
     * @param array<string, string> $functionImports lowercase alias => fully qualified function name
     * @param array<string, string> $namespaceImports lowercase alias => fully qualified class or namespace
     * @param list<array<string, mixed>> $declarations from ComponentAnalyzer::discover()
     */
    private function __construct(
        public readonly string $path,
        public readonly string $source,
        public readonly string $template,
        public readonly array $nodes,
        public readonly array $placeholders,
        public readonly string $namespace,
        public readonly array $functionImports,
        public readonly array $namespaceImports,
        public readonly array $declarations,
    ) {
    }

    /**
     * @throws \Lyn\Compiler\CompileError without line/column (use withLocation($source, $path))
     */
    public static function parse(string $source, string $path): self
    {
        $extracted = (new JsxParser())->extractJsxFromPhp($source);
        $placeholders = $extracted['placeholders'];
        $toSource = static fn (int $pos): int => JsxExprNode::mapOffset(0, $placeholders, $pos);
        $found = (new ComponentAnalyzer())->discover($extracted['template'], $toSource);
        [$template, $nodes, $declarations] = LocalHandlers::inline($extracted['template'], $extracted['nodes'], $found['declarations'], $toSource);

        return new self(
            path: $path,
            source: $source,
            template: $template,
            nodes: $nodes,
            placeholders: $placeholders,
            namespace: $found['namespace'],
            functionImports: $found['functionImports'],
            namespaceImports: $found['namespaceImports'],
            declarations: $declarations,
        );
    }

    public function toSource(int $templateOffset): int
    {
        return JsxExprNode::mapOffset(0, $this->placeholders, $templateOffset);
    }

    public function qualify(string $shortName): string
    {
        return $this->namespace === '' ? $shortName : $this->namespace . '\\' . $shortName;
    }

    /** Resolves a class name as written in this file (handling leading \, use imports, and current namespace). */
    public function resolveClass(string $written): string
    {
        if (str_starts_with($written, '\\')) {
            return ltrim($written, '\\');
        }
        $parts = explode('\\', $written, 2);
        $head = strtolower($parts[0]);
        if (isset($this->namespaceImports[$head])) {
            return count($parts) === 2
                ? $this->namespaceImports[$head] . '\\' . $parts[1]
                : $this->namespaceImports[$head];
        }
        return $this->namespace === '' ? $written : $this->namespace . '\\' . $written;
    }

    /** @return list<Symbol> */
    public function symbols(): array
    {
        $out = [];
        foreach ($this->declarations as $decl) {
            $out[] = Symbol::make(
                $this->qualify($decl['name']),
                $decl['isComponent'] ? Symbol::COMPONENT : Symbol::FUNCTION,
                $this->path,
                $this->toSource($decl['nameOffset']),
                $decl['params'],
                $decl['body'] . self::guardMark($decl['guards']),
                $decl['route']['path'] ?? null,
                $decl['route']['method'] ?? null,
            );
        }
        return $out;
    }

    /**
     * What a declaration's guards add to its fingerprint: they decide whether its code may go to the browser,
     * so files that use it are compiled again when they change.
     *
     * @param list<array{name: string, args: string, offset: int}> $guards
     */
    private static function guardMark(array $guards): string
    {
        return implode('', array_map(static fn (array $g): string => "\n#[{$g['name']}({$g['args']})]", $guards));
    }

    /**
     * The guards (#[Auth], #[Permission], ...) on a function or component declared in this file.
     *
     * @return list<array{name: string, args: string, offset: int}>
     */
    public function guardsOf(string $shortName): array
    {
        foreach ($this->declarations as $decl) {
            if (strcasecmp($decl['name'], $shortName) === 0) {
                return $decl['guards'];
            }
        }
        return [];
    }

    /**
     * A plain function declared in this file, in the shape the browser compiler uses.
     *
     * @return array{name: string, params: string, paramsOffset: int, body: string, bodyOffset: int, offset: int}|null
     */
    public function functionDeclaration(string $shortName): ?array
    {
        foreach ($this->declarations as $decl) {
            if (!$decl['isComponent'] && strcasecmp($decl['name'], $shortName) === 0) {
                return [
                    'name' => $decl['name'],
                    'params' => $decl['signatureParams'],
                    'paramsOffset' => $decl['paramsOffset'],
                    'body' => $decl['body'],
                    'bodyOffset' => $decl['bodyStartOffset'],
                    'offset' => $decl['startOffset'],
                ];
            }
        }
        return null;
    }
}
