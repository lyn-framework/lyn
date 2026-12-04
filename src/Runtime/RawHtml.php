<?php

declare(strict_types=1);

namespace Lyn\Runtime;

use Stringable;

/**
 * Marks an already-rendered HTML fragment so nested JSX children are not double-escaped.
 */
final readonly class RawHtml implements Stringable
{
    public function __construct(
        public string $html
    ) {
    }

    public function __toString(): string
    {
        return $this->html;
    }
}
