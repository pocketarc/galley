<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;
use InvalidArgumentException;
use PocketArc\Galley\Css\PageBreak;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Block;
use PocketArc\Galley\Html\BreakType;
use PocketArc\Galley\Html\Flow;

final class TextLayout
{
    private readonly LineBreaker $breaker;
    private readonly int $lineHeight;
    private readonly int $baseline;

    private int $cursor = 0;
    private int $paragraph = 0;
    private PageBreak $pendingBefore = PageBreak::Auto;
    private PageBreak $pendingAfter = PageBreak::Auto;
    private array $boxes = [];

    private function __construct(Font $font, private readonly int $fontSizePx)
    {
        $this->breaker = new LineBreaker($font, $fontSizePx);
        $this->lineHeight = intdiv(5 * $fontSizePx + 3, 4);
        $this->baseline = intdiv(7 * $fontSizePx + 4, 8);
    }

    public static function pages(Flow $flow, Font $font = Font::Courier): Generator
    {
        $paper = $flow->paper;
        $layout = new self($font, $flow->fontSizePx);
        if (!$layout->breaker->fitsCharacter($paper->printableWidthPx) || $paper->printableHeightPx < $layout->lineHeight) {
            throw new InvalidArgumentException('The page must be at least one character wide and one line high.');
        }

        $rows = $layout->contents($flow, $paper->marginLeftPx, $paper->printableWidthPx);
        yield from Paginator::pages($rows, $paper->printableHeightPx, $paper->marginTopPx);
    }

    private function takeBreak(): PageBreak
    {
        $break = $this->pendingBefore->combine($this->pendingAfter);
        $this->pendingBefore = $this->pendingAfter = PageBreak::Auto;

        return $break;
    }

    private function contents(iterable $flow, int $left, int $width): Generator
    {
        $text = '';
        foreach ($flow as $part) {
            if (is_string($part)) {
                $text .= $part;
                continue;
            }

            yield from $this->lines($text, $left, $width, $part === BreakType::Line);
            $text = '';

            if ($part instanceof Block) {
                ++$this->paragraph;
                yield from $this->block($part, $left, $width);
                ++$this->paragraph;
            }
        }

        yield from $this->lines($text, $left, $width, false);
    }

    private function block(Block $block, int $left, int $width): Generator
    {
        $border = $block->borderWidth;
        $padding = $block->paddingLeft + $block->paddingRight;
        $available = $width - $block->marginLeft - $block->marginRight - $padding - 2 * $border;
        $contentWidth = $block->width ?? $available;
        if ($contentWidth > $available || !$this->breaker->fitsCharacter($contentWidth)) {
            throw new InvalidArgumentException('The block must fit within the available width and be wide enough for at least one character.');
        }

        $incoming = $block->minimumHeight > 0 || $border > 0 ? $this->takeBreak() : $this->pendingBefore;
        $this->pendingBefore = $incoming->combine($block->breakBefore);
        $left += $block->marginLeft;
        $children = $this->contents($block->children, $left + $border + $block->paddingLeft, $contentWidth);
        if ($border === 0 && $block->background === null && $block->height === null
            && $block->minimumHeight === 0 && $block->breakInside === PageBreak::Auto) {
            yield from $children;
        } else {
            yield from $this->blockRows($block, $children, $left, $contentWidth + $padding + 2 * $border);
        }
        $this->pendingAfter = $this->pendingAfter->combine($block->breakAfter);
    }

    private function blockRows(Block $block, iterable $children, int $left, int $width): Generator
    {
        $start = $this->cursor;
        $this->cursor += $block->borderWidth;
        $minimumBottom = $this->cursor + $block->minimumHeight;
        if ($block->background !== null || $block->borderWidth > 0) {
            $box = new BlockBox($block, $left, $start, $width);
            $this->boxes[] = $box;
        }

        $last = null;
        foreach ($children as $row) {
            if ($block->height !== null && ($row->bottom > $minimumBottom
                || ($last !== null && $row->breakBefore === PageBreak::Forced))) {
                throw new InvalidArgumentException("The content exceeds the block's fixed height.");
            }
            if ($last === null) {
                $row->top = $start;
                if ($block->minimumHeight > 0) {
                    $row->minimumBottom = max($row->minimumBottom, $minimumBottom + $block->borderWidth);
                }
            } else {
                if ($block->height !== null) {
                    $row->canBreakBefore = false;
                }
                if ($block->breakInside === PageBreak::Avoid) {
                    ++$row->avoidInsideDepth;
                }
                yield $last;
            }
            $last = $row;
        }

        $this->cursor = max($this->cursor, $minimumBottom) + $block->borderWidth;
        if ($last === null && $this->cursor > $start) {
            $last = new Row($start, $this->cursor, $this->pendingBefore, $this->boxes);
            $this->pendingBefore = PageBreak::Auto;
        }
        if (isset($box)) {
            $box->bottom = $this->cursor;
            array_pop($this->boxes);
        }
        if ($last !== null) {
            $last->bottom = $this->cursor;
            yield $last;
        }
    }

    private function lines(string $text, int $left, int $width, bool $keepEmpty): Generator
    {
        foreach ($this->breaker->wrap($text, $width, $keepEmpty) as [$line, $spaceAfter]) {
            $top = $this->cursor;
            $this->cursor += $this->lineHeight;
            $textLine = new TextLine($line, $left, $top + $this->baseline, $this->fontSizePx, $this->paragraph, $spaceAfter);
            yield new Row($top, $this->cursor, $this->takeBreak(), $this->boxes, $textLine);
        }
    }
}
