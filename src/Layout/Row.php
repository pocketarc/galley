<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use InvalidArgumentException;
use PocketArc\Galley\Css\PageBreak;

final class Row
{
    public int $minimumBottom = 0;
    public bool $canBreakBefore = true;
    public int $avoidInsideDepth = 0;

    public function __construct(
        public int $top,
        public int $bottom,
        public readonly PageBreak $breakBefore,
        public readonly array $boxes,
        public readonly ?TextLine $line = null,
        public ?InvalidArgumentException $error = null,
    ) {}

    public function requiredBottom(): int
    {
        return max($this->bottom, $this->minimumBottom);
    }

    public function breakPenalty(): int
    {
        return match ($this->breakBefore) {
            PageBreak::Forced => 0,
            PageBreak::Auto => $this->avoidInsideDepth,
            PageBreak::Avoid => $this->avoidInsideDepth + 1,
        };
    }
}
