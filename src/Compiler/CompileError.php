<?php

declare(strict_types=1);

namespace Lyn\Compiler;

use RuntimeException;

/**
 * A problem in a .lyn source file, with the byte offset where it was found.
 *
 * FileCompiler fills in line/column (and Lyn::compileFile the file name) before the error reaches the user.
 */
final class CompileError extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly ?int $offset = null,
        public readonly ?int $sourceLine = null,
        public readonly ?int $sourceColumn = null,
        public readonly ?string $sourcePath = null,
    ) {
        parent::__construct(self::format($reason, $sourceLine, $sourceColumn, $sourcePath));
    }

    public function withLocation(string $source, ?string $sourcePath = null): self
    {
        if ($this->offset === null) {
            return new self($this->reason, null, $this->sourceLine, $this->sourceColumn, $sourcePath ?? $this->sourcePath);
        }
        [$line, $column] = self::lineColumn($source, $this->offset);
        return new self($this->reason, $this->offset, $line, $column, $sourcePath ?? $this->sourcePath);
    }

    public function withPath(string $sourcePath): self
    {
        return new self($this->reason, $this->offset, $this->sourceLine, $this->sourceColumn, $sourcePath);
    }

    /** @return array{0: int, 1: int} 1-based line and column */
    public static function lineColumn(string $source, int $offset): array
    {
        $offset = max(0, min($offset, strlen($source)));
        $before = substr($source, 0, $offset);
        $line = substr_count($before, "\n") + 1;
        $lastNl = strrpos($before, "\n");
        $column = $lastNl === false ? $offset + 1 : $offset - $lastNl;
        return [$line, $column];
    }

    private static function format(string $reason, ?int $line, ?int $column, ?string $path): string
    {
        $where = '';
        if ($path !== null) {
            $where = $path . ($line !== null ? ":{$line}:{$column}" : '') . ': ';
        } elseif ($line !== null) {
            $where = "Line {$line}, column {$column}: ";
        }
        return $where . $reason;
    }
}
