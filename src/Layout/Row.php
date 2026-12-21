<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Css\PageBreak;

final class Row
{
    public int $minimumBottom = 0;
    public bool $canBreakBefore = true;

    public function __construct(
        public int $top,
        public int $bottom,
        public PageBreak $breakBefore,
        public readonly array $boxes,
        public readonly ?TextLine $line = null,
    ) {}

    public function requiredBottom(): int
    {
        return max($this->bottom, $this->minimumBottom);
    }
}
