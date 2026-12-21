<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;
use PocketArc\Galley\Html\Block;

final class BlockBox
{
    public ?int $bottom = null;

    public function __construct(
        private readonly Block $block,
        private readonly int $left,
        private readonly int $top,
        private readonly int $width,
    ) {}

    public function rectangles(int $pageTop, int $pageBottom, int $margin): Generator
    {
        $border = $this->block->borderWidth;
        $color = $this->block->borderColor;
        $offset = $margin - $pageTop;
        $top = max($this->top + $border, $pageTop);
        $bottom = $this->bottom === null ? $pageBottom : min($this->bottom - $border, $pageBottom);
        $height = $bottom - $top;

        if ($border > 0 && $color !== null) {
            if ($this->top >= $pageTop) {
                yield new Rectangle($color, $this->left, $this->top + $offset, $this->width, $border);
            }
            if ($this->bottom !== null && $this->bottom <= $pageBottom) {
                yield new Rectangle($color, $this->left, $bottom + $offset, $this->width, $border);
            }
            if ($height > 0) {
                yield new Rectangle($color, $this->left, $top + $offset, $border, $height);
                yield new Rectangle($color, $this->left + $this->width - $border, $top + $offset, $border, $height);
            }
        }
        if ($height > 0 && $this->block->background !== null) {
            yield new Rectangle($this->block->background, $this->left + $border, $top + $offset,
                $this->width - 2 * $border, $height);
        }
    }
}
