<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;
use InvalidArgumentException;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Html\Block;
use PocketArc\Galley\Paper;

final class BlockBox
{
    public ?int $bottom = null;
    public private(set) int $contentLeft;
    public private(set) int $contentWidth;
    private int $left;
    private int $width;
    private ?Paper $paper = null;
    private ?string $error = null;

    public function __construct(
        private readonly Block $block,
        private readonly ?self $parent,
        private readonly int $top,
    ) {}

    public function measure(Paper $paper, LineBreaker $breaker): ?string
    {
        if ($this->paper === $paper) {
            return $this->error;
        }
        $this->error = $this->parent?->measure($paper, $breaker);
        $width = $this->parent->contentWidth ?? $paper->printableWidthPx;
        $block = $this->block;
        $edges = $block->paddingLeft + $block->paddingRight + 2 * $block->borderWidth;
        $available = $width - $block->marginLeft - $block->marginRight - $edges;
        try {
            $content = $block->width instanceof Length ? $block->width->resolve(percentOf: $width) : $block->width ?? $available;
        } catch (InvalidArgumentException $error) {
            $this->error ??= $error->getMessage();
            $content = 0;
        }
        if ($content > $available || !$breaker->fitsCharacter($content)) {
            $this->error ??= 'The block must fit within the available width and be wide enough for at least one character.';
        }

        $this->left = ($this->parent->contentLeft ?? $paper->marginLeftPx) + $block->marginLeft;
        $this->width = $content + $edges;
        $this->contentLeft = $this->left + $block->borderWidth + $block->paddingLeft;
        $this->contentWidth = $content;
        $this->paper = $paper;

        return $this->error;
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
