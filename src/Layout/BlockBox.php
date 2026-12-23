<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;
use PocketArc\Galley\Css\TextAlign;
use PocketArc\Galley\Html\Block;
use PocketArc\Galley\Paper;

final class BlockBox
{
    public ?int $bottom = null;
    public readonly BlockWidth $constraint;
    public string $color { get => $this->block->color; }
    public TextAlign $textAlign { get => $this->block->textAlign; }
    public private(set) int $contentLeft;
    public private(set) int $contentWidth;
    private readonly int $offset;
    private int $left;
    private int $width;

    public function __construct(
        private readonly Block $block,
        ?self $parent,
        private readonly int $top,
    ) {
        $this->constraint = new BlockWidth($block, $parent?->constraint);
        $this->offset = ($parent->offset ?? 0) + $block->marginLeft + $block->borderWidth + $block->paddingLeft;
    }

    public function measure(Paper $paper, LineBreaker $breaker): ?string
    {
        $error = $this->constraint->measure($paper->printableWidthPx, $breaker);
        $block = $this->block;
        $this->contentLeft = $paper->marginLeftPx + $this->offset;
        $this->contentWidth = $this->constraint->content;
        $this->left = $this->contentLeft - $block->borderWidth - $block->paddingLeft;
        $this->width = $this->contentWidth + $block->paddingLeft + $block->paddingRight + 2 * $block->borderWidth;

        return $error;
    }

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
