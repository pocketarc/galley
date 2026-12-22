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
    private string $pageName;
    private int $rowCount = 0;
    private ?Row $previousRow = null;
    private array $empty = [];
    private array $afterBreak = [];

    private function __construct(
        Font $font,
        private readonly Flow $flow,
        private readonly int $resumeAfter = 0,
    ) {
        $this->paper = $flow->paper;
        $this->pageName = $flow->firstPageName;
        $fontSizePx = $flow->fontSizePx;
        $this->breaker = new LineBreaker($font, $fontSizePx);
        $this->lineHeight = intdiv(5 * $fontSizePx + 3, 4);
        $this->baseline = intdiv(7 * $fontSizePx + 4, 8);
    }

    public static function pages(Flow $flow, Font $font = Font::Courier): Generator
    {
        foreach (self::sheets($flow, $font) as [, $page]) {
            yield $page;
        }
    }

    public static function sheets(Flow $flow, Font $font = Font::Courier): Generator
    {
        $layout = new self($font, $flow);
        $layout->validatePaper($flow->paper);
        $resume = null;
        if ($flow->hasFirstPageRules) {
            $resume = static function (int $count, Row $next) use ($flow, $font): ?Generator {
                if ($next->pageName !== $flow->firstPageName) {
                    // The first row's layout already accounts for the next sheet's dimensions.
                    return null;
                }
                if ($flow->paper == $flow->followingPaper($flow->firstPageName)) {
                    return null;
                }
                $layout = new self($font, $flow, $count);

                return Paginator::groups($layout->rows());
            };
        }
        foreach (Paginator::groups($layout->rows(), $resume) as $rows) {
            $paper = $rows[0]->paper ?? $flow->paper;
            yield [$paper, Paginator::place($rows, $paper, $layout->breaker)];
        }
    }

    private function selectPage(string $name): void
    {
        if ($name !== $this->pageName) {
            $this->pendingBefore = PageBreak::Forced;
            $this->pageName = $name;
        } elseif ($this->resumeAfter === 0 || $this->rowCount !== $this->resumeAfter) {
            return;
        }
        $this->paper = $this->flow->followingPaper($name);
        $this->validatePaper($this->paper);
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
        foreach ($this->contents($this->flow, null, $this->pageName) as $row) {
            if ($skip > 0) {
                --$skip;
            } else {
                yield $row;
            }
        }
        $error = $this->measureEmpty($this->empty, $this->paper) ?? $this->measureEmpty($this->afterBreak, $this->paper);
        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }
    }

    private function measureEmpty(array $constraints, Paper $paper): ?string
    {
        foreach ($constraints as $group) {
            foreach ($group as $constraint) {
                $error = $constraint->measure($paper->printableWidthPx, $this->breaker);
                if ($error !== null) {
                    return $error;
                }
            }
        }

        return null;
    }

    private function advance(Row $row): Row
    {
        $row->error ??= $this->measureEmpty($this->empty, $row->paper) ?? $this->measureEmpty($this->afterBreak, $row->paper);
        $this->empty = $this->afterBreak = [];
        $this->previousRow = $row;
        ++$this->rowCount;

        return $row;
    }

    private function takeBreak(): PageBreak
    {
        $break = $this->pendingBefore->combine($this->pendingAfter);
        $this->pendingBefore = $this->pendingAfter = PageBreak::Auto;

        return $break;
    }

    private function contents(iterable $flow, ?BlockBox $parent, string $name): Generator
    {
        $start = $this->rowCount;
        $text = '';
        foreach ($flow as $part) {
            if (is_string($part)) {
                $text .= $part;
                continue;
            }

            yield from $this->lines($text, $parent, $part === BreakType::Line, $name);
            $text = '';

            if ($part instanceof Block) {
                ++$this->paragraph;
                yield from $this->block($part, $parent);
                // An empty child has no row of its own, so its width depends on the sheet its parent places it on.
                if ($this->rowCount > $start && $this->empty !== []) {
                    $this->previousRow->error ??= $this->measureEmpty($this->empty, $this->previousRow->paper);
                    $this->empty = [];
                }
                ++$this->paragraph;
            }
        }

        yield from $this->lines($text, $parent, false, $name);
        if ($this->rowCount > $start && $this->afterBreak !== []) {
            $this->previousRow->error ??= $this->measureEmpty($this->afterBreak, $this->previousRow->paper);
            $this->afterBreak = [];
        }
    }

    private function block(Block $block, ?BlockBox $parent): Generator
    {
        $border = $block->borderWidth;
        $incoming = $block->minimumHeight > 0 || $border > 0 ? $this->takeBreak() : $this->pendingBefore;
        $this->pendingBefore = $incoming->combine($block->breakBefore);
        $afterBreak = $this->pendingBefore === PageBreak::Forced || $this->pendingAfter === PageBreak::Forced;
        $start = $this->cursor;
        $box = new BlockBox($block, $parent, $start);
        $children = $this->contents($block->children, $box, $block->pageName);
        if ($border === 0 && $block->background === null && $block->height === null
            && $block->minimumHeight === 0 && $block->breakInside === PageBreak::Auto) {
            yield from $children;
        } else {
            yield from $this->blockRows($block, $children, $box);
        }
        if ($start === $this->cursor && ($block->width !== null || $block->marginLeft || $block->marginRight
            || $block->paddingLeft || $block->paddingRight)) {
            if ($this->rowCount === 0) {
                $error = $box->measure($this->paper, $this->breaker);
                if ($error !== null) {
                    throw new InvalidArgumentException($error);
                }
            } elseif ($afterBreak) {
                $box->constraint->defer($this->afterBreak);
            } else {
                $box->constraint->defer($this->empty);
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
                $row->error ??= "The content exceeds the block's fixed height.";
            }
            $last = $row;
        }

        $this->cursor = max($this->cursor, $minimumBottom) + $block->borderWidth;
        if ($last === null && $this->cursor > $start) {
            $this->selectPage($block->pageName);
            $error = $box->measure($this->paper, $this->breaker);
            $last = new Row($start, $this->cursor, $this->paper, $this->pageName, $this->pendingBefore,
                $this->boxes, error: $error);
            $this->pendingBefore = PageBreak::Auto;
            $this->advance($last);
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

    private function lines(string $text, ?BlockBox $parent, bool $keepEmpty, string $name): Generator
    {
        $text = trim(preg_replace('/\s+/', ' ', $text));
        if ($text === '' && !$keepEmpty) {
            return;
        }
        $this->selectPage($name);
        $paper = $this->paper;
        $error = $parent?->measure($paper, $this->breaker);
        $left = $parent->contentLeft ?? $paper->marginLeftPx;
        $width = $parent->contentWidth ?? $paper->printableWidthPx;
        // A byte offset into the collapsed text stays valid when the page width changes mid-paragraph.
        $offset = 0;
        try {
            foreach ($this->breaker->wrap($text, $width, $keepEmpty) as [$line, $spaceAfter]) {
                yield $this->line($line, $left, $spaceAfter, $error);
                $offset += strlen($line) + ($spaceAfter ? 1 : 0);
                if ($this->rowCount === $this->resumeAfter && $offset < strlen($text)) {
                    yield from $this->lines(substr($text, $offset), $parent, $keepEmpty, $name);
                    return;
                }
            }
        } catch (InvalidArgumentException $failure) {
            yield $this->line(substr($text, $offset), $left, $keepEmpty, $error ?? $failure->getMessage());
        }
    }

    private function line(string $text, int $left, bool $spaceAfter, ?string $error): Row
    {
        $top = $this->cursor;
        $this->cursor += $this->lineHeight;
        $line = new TextLine($text, $left, $top + $this->baseline, $this->flow->fontSizePx, $this->paragraph, $spaceAfter);

        return $this->advance(new Row($top, $this->cursor, $this->paper, $this->pageName,
            $this->takeBreak(), $this->boxes, $line, $error));
    }
}
