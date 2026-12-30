<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;
use Dom\Element;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Css\TextAlignment;
use PocketArc\Galley\Html\Block;
use PocketArc\Galley\Html\Bookmark;
use PocketArc\Galley\Html\Language;
use PocketArc\Galley\Html\TextRole;
use PocketArc\Galley\Paper;

final class BlockBox
{
    public ?int $bottom = null;
    public readonly BlockWidth $constraint;
    public readonly ?Language $language;
    public ?StructureGroup $group { get => $this->block->group; }
    public string $color { get => $this->block->color; }
    public TextAlignment $alignment { get => $this->block->alignment; }
    public TextRole $role { get => $this->block->role; }
    public ?Bookmark $bookmark { get => $this->block->bookmark; }
    public ?Element $stringSource { get => $this->block->stringSource; }
    public private(set) int|float $contentLeft;
    public private(set) int $contentWidth;
    private int|float $left;
    private int $width;

    public function __construct(
        private readonly Block $block,
        ?self $parent,
        private readonly int $top,
        public readonly LineBreaker $breaker,
    ) {
        $this->constraint = new BlockWidth($block, $parent?->constraint, $breaker->minimumWidthPx);
        $this->language = $block->language ?? $parent?->language;
    }

    public function measure(Paper $paper): ?string
    {
        $error = $this->constraint->measure($paper->printableWidthPx);
        $this->contentLeft = $paper->printableLeftPx + $this->constraint->contentOffset;
        $this->contentWidth = $this->constraint->content;
        $this->left = $paper->printableLeftPx + $this->constraint->borderOffset;
        $this->width = $this->constraint->outerWidth;

        return $error;
    }

    public function items(int $pageTop, int $pageBottom, int $printableTop): Generator
    {
        $shapes = $this->shapes($pageTop, $pageBottom, $printableTop);
        if (!$this->block->isRule) {
            yield from $shapes;
            return;
        }

        $parts = iterator_to_array($shapes);
        if ($parts === []) {
            $parts[] = new Rectangle(Color::TRANSPARENT, $this->left, $this->top + $printableTop - $pageTop,
                $this->width, ($this->bottom ?? $pageBottom) - $this->top);
        }
        yield new HorizontalRule($this->group, $parts);
    }

    private function shapes(int $pageTop, int $pageBottom, int $printableTop): Generator
    {
        $block = $this->block;
        $offset = $printableTop - $pageTop;
        $top = max($this->top + $block->borderTop, $pageTop);
        $bottom = $this->bottom === null ? $pageBottom : min($this->bottom - $block->borderBottom, $pageBottom);
        $height = $bottom - $top;

        if ($block->borderColors !== []) {
            $first = $this->top >= $pageTop ? $block->borderTop : 0;
            $last = $this->bottom !== null && $this->bottom <= $pageBottom ? $block->borderBottom : 0;
            $outerTop = $top + $offset - $first;
            $outerHeight = $height + $first + $last;
            $fillBorderBox = $block->background !== null && $block->backgroundClip === 'border-box'
                && (in_array(Color::TRANSPARENT, $block->borderColors, true)
                    || in_array('double', $block->borderStyles, true));
            if ($fillBorderBox && $outerHeight > 0) {
                yield new Rectangle($block->background, $this->left, $outerTop, $this->width, $outerHeight);
            }
            foreach (BorderSide::shapes($block->borderColors, [$first, $block->borderRight, $last, $block->borderLeft],
                $this->left, $outerTop, $this->width, $outerHeight, $block->borderStyles) as $shape) {
                yield $shape;
            }
            if ($fillBorderBox) {
                return;
            }
        }
        if ($block->background === null || $height <= 0) {
            return;
        }
        if ($block->backgroundClip !== 'content-box') {
            yield new Rectangle($block->background, $this->left + $block->borderLeft, $top + $offset,
                $this->width - $block->borderLeft - $block->borderRight, $height);
            return;
        }

        $top = max($this->top + $block->topInset, $pageTop);
        $bottom = $this->bottom === null ? $pageBottom : min($this->bottom - $block->bottomInset, $pageBottom);
        if ($bottom > $top) {
            yield new Rectangle($block->background, $this->contentLeft, $top + $offset,
                $this->contentWidth, $bottom - $top);
        }
    }
}
