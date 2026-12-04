<?php

declare(strict_types=1);

namespace Lyn\Compiler\Ast;

final readonly class JsxExprNode implements JsxChildNode
{
    /**
     * @param string $templateExpr PHP expression where nested JSX nodes are replaced with /*__PE_JSX_i__* / placeholders
     * @param array<int, JsxElementNode> $nestedJsx
     * @param int $offset byte offset in the .lyn source where $templateExpr starts
     * @param array<int, array{0: int, 1: int, 2: int, 3: int}> $placeholders [templateStart, sourceStart, templateEnd, sourceEnd] per nested JSX
     */
    public function __construct(
        public string $templateExpr,
        public string $rawExpr,
        public array $nestedJsx = [],
        public int $offset = 0,
        public array $placeholders = [],
    ) {
    }

    /** Maps a byte position inside $templateExpr back to an offset in the .lyn source. */
    public function sourceOffset(int $templatePos): int
    {
        return self::mapOffset($this->offset, $this->placeholders, $templatePos);
    }

    /**
     * @param array<int, array{0: int, 1: int, 2: int, 3: int}> $placeholders
     */
    public static function mapOffset(int $base, array $placeholders, int $pos): int
    {
        $result = $base + $pos;
        foreach ($placeholders as [$tStart, $sStart, $tEnd, $sEnd]) {
            if ($pos < $tStart) {
                break;
            }
            if ($pos < $tEnd) {
                return $sStart;
            }
            $result = $sEnd + ($pos - $tEnd);
        }
        return $result;
    }
}
