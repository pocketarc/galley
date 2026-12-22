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
use PocketArc\Galley\Paper;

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
    private Paper $paper;
    private int $rowCount = 0;
    private array $pendingEmpty = [];

    private function __construct(
        Font $font,
        private readonly Flow $flow,
        private readonly int $resumeAfter = 0,
    ) {
        $this->paper = $flow->paper;
        $fontSizePx = $flow->fontSizePx;
        $this->breaker = new LineBreaker($font, $fontSizePx);
        $this->lineHeight = intdiv(5 * $fontSizePx + 3, 4);
        $this->baseline = intdiv(7 * $fontSizePx + 4, 8);
    }

    public static function pages(Flow $flow, Font $font = Font::Courier): Generator
    {
        $layout = new self($font, $flow);
        $layout->validatePaper($flow->paper);
        $resume = null;
        if ($flow->hasFirstPageRules) {
            $resume = static function (int $count) use ($flow, $font): Generator {
                $following = $flow->paperFor(1);
                $layout = new self($font, $flow, $count);
                $layout->validatePaper($following);

                return Paginator::groups($layout->rows(), $following->printableHeightPx);
            };
        }
        $index = 0;
        foreach (Paginator::groups($layout->rows(), $flow->paper->printableHeightPx, $resume) as $rows) {
            yield Paginator::place($rows, $flow->paperFor($index++)->marginTopPx);
        }
    }

    private function validatePaper(Paper $paper): void
    {
        if (!$this->breaker->fitsCharacter($paper->printableWidthPx) || $paper->printableHeightPx < $this->lineHeight) {
            throw new InvalidArgumentException('The page must be at least one character wide and one line high.');
        }
    }

    private function rows(): Generator
    {
        $skip = $this->resumeAfter;
        foreach ($this->contents($this->flow, null) as $row) {
            if ($skip > 0) {
                --$skip;
            } else {
                yield $row;
            }
        }
        foreach ($this->pendingEmpty as $box) {
            $box->fit($this->paper, $this->breaker);
        }
    }

    private function advance(): void
    {
        $this->pendingEmpty = [];
        if (++$this->rowCount === $this->resumeAfter) {
            $this->paper = $this->flow->paperFor(1);
        }
    }

    private function takeBreak(): PageBreak
    {
        $break = $this->pendingBefore->combine($this->pendingAfter);
        $this->pendingBefore = $this->pendingAfter = PageBreak::Auto;

        return $break;
    }

    private function contents(iterable $flow, ?BlockBox $parent): Generator
    {
        $text = '';
        foreach ($flow as $part) {
            if (is_string($part)) {
                $text .= $part;
                continue;
            }

            yield from $this->lines($text, $parent, $part === BreakType::Line);
            $text = '';

            if ($part instanceof Block) {
                ++$this->paragraph;
                yield from $this->block($part, $parent);
                ++$this->paragraph;
            }
        }

        yield from $this->lines($text, $parent, false);
    }

    private function block(Block $block, ?BlockBox $parent): Generator
    {
        $border = $block->borderWidth;
        $incoming = $block->minimumHeight > 0 || $border > 0 ? $this->takeBreak() : $this->pendingBefore;
        $this->pendingBefore = $incoming->combine($block->breakBefore);
        $afterBreak = $this->pendingBefore === PageBreak::Forced || $this->pendingAfter === PageBreak::Forced;
        $start = $this->cursor;
        $box = new BlockBox($block, $parent, $start);
        $children = $this->contents($block->children, $box);
        if ($border === 0 && $block->background === null && $block->height === null
            && $block->minimumHeight === 0 && $block->breakInside === PageBreak::Auto) {
            yield from $children;
        } else {
            yield from $this->blockRows($block, $children, $box);
        }
        if ($start === $this->cursor) {
            if ($afterBreak && $this->flow->hasFirstPageRules && $this->resumeAfter === 0 && $this->rowCount > 0) {
                $this->pendingEmpty[] = $box;
            } else {
                // An empty block between the last row and the break belongs on the first page.
                $paper = !$afterBreak && $this->rowCount === $this->resumeAfter ? $this->flow->paper : $this->paper;
                $box->fit($paper, $this->breaker);
            }
        }
        $this->pendingAfter = $this->pendingAfter->combine($block->breakAfter);
    }

    private function blockRows(Block $block, iterable $children, BlockBox $box): Generator
    {
        $start = $this->cursor;
        $this->cursor += $block->borderWidth;
        $minimumBottom = $this->cursor + $block->minimumHeight;
        $paint = $block->background !== null || $block->borderWidth > 0;
        if ($paint) {
            $this->boxes[] = $box;
        }

        $last = null;
        foreach ($children as $row) {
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
            if ($block->height !== null && ($row->bottom > $minimumBottom
                || ($last !== null && $row->breakBefore === PageBreak::Forced))) {
                $row->error ??= new InvalidArgumentException("The content exceeds the block's fixed height.");
            }
            if ($row->error !== null) {
                yield $row;
                return;
            }
            $last = $row;
        }

        $this->cursor = max($this->cursor, $minimumBottom) + $block->borderWidth;
        if ($last === null && $this->cursor > $start) {
            $last = new Row($start, $this->cursor, $this->pendingBefore, $this->boxes);
            try {
                $box->fit($this->paper, $this->breaker);
            } catch (InvalidArgumentException $error) {
                $last->error = $error;
            }
            $this->pendingBefore = PageBreak::Auto;
            $this->advance();
        }
        if ($paint) {
            $box->bottom = $this->cursor;
            array_pop($this->boxes);
        }
        if ($last !== null) {
            $last->bottom = $this->cursor;
            yield $last;
        }
    }

    private function lines(string $text, ?BlockBox $parent, bool $keepEmpty): Generator
    {
        $text = trim(preg_replace('/\s+/', ' ', $text));
        if ($text === '' && !$keepEmpty) {
            return;
        }
        $paper = $this->paper;
        try {
            $parent?->fit($paper, $this->breaker);
            $left = $parent->contentLeft ?? $paper->marginLeftPx;
            $width = $parent->contentWidth ?? $paper->printableWidthPx;
            // A byte offset into the collapsed text stays valid when the page width changes mid-paragraph.
            $offset = 0;
            foreach ($this->breaker->wrap($text, $width, $keepEmpty) as [$line, $spaceAfter]) {
                $top = $this->cursor;
                $this->cursor += $this->lineHeight;
                $textLine = new TextLine($line, $left, $top + $this->baseline, $this->flow->fontSizePx, $this->paragraph, $spaceAfter);
                $this->advance();
                yield new Row($top, $this->cursor, $this->takeBreak(), $this->boxes, $textLine);
                $offset += strlen($line) + ($spaceAfter ? 1 : 0);
                if ($this->paper !== $paper && $offset < strlen($text)) {
                    yield from $this->lines(substr($text, $offset), $parent, $keepEmpty);
                    return;
                }
            }
        } catch (InvalidArgumentException $error) {
            yield new Row($this->cursor, $this->cursor + $this->lineHeight, $this->takeBreak(), $this->boxes, error: $error);
        }
    }
}
