<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;
use InvalidArgumentException;
use PocketArc\Galley\Css\PageBreak;
use PocketArc\Galley\Html\Block;
use PocketArc\Galley\Html\BreakType;
use PocketArc\Galley\Paper;

final class TextLayout
{
    private const int FONT_SIZE = 16;
    private const int LINE_HEIGHT = 20;
    private const int BASELINE = 14;
    private const int COURIER_ADVANCE_PER_1000_EM = 600;

    private int $cursor = 0;
    private int $paragraph = 0;
    private PageBreak $pendingBefore = PageBreak::Auto;
    private PageBreak $pendingAfter = PageBreak::Auto;
    private array $boxes = [];

    private function __construct(private readonly int $pageHeight) {}

    public static function pages(iterable $flow, Paper $paper): Generator
    {
        $layout = new self($paper->heightPx - 2 * $paper->marginPx);
        $width = $paper->widthPx - 2 * $paper->marginPx;
        if (self::columns($width) < 1 || $layout->pageHeight < self::LINE_HEIGHT) {
            throw new InvalidArgumentException('The page must be at least one character wide and one line high.');
        }

        $rows = $layout->contents($flow, $paper->marginPx, $width);
        yield from Paginator::pages($rows, $layout->pageHeight, $paper->marginPx);
    }

    private static function columns(int $width): int
    {
        return intdiv($width * 1000, self::FONT_SIZE * self::COURIER_ADVANCE_PER_1000_EM);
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
        if ($contentWidth > $available || self::columns($contentWidth) < 1) {
            throw new InvalidArgumentException('The block must fit within the available width and be wide enough for at least one character.');
        }
        if ($block->minimumHeight + 2 * $border > $this->pageHeight) {
            throw new InvalidArgumentException('The block, including its borders, does not fit in the printable area.');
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
                $row->minimumBottom = max($row->minimumBottom, $minimumBottom + $block->borderWidth);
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
        foreach (self::wrap($text, self::columns($width), $keepEmpty) as [$line, $spaceAfter]) {
            $top = $this->cursor;
            $this->cursor += self::LINE_HEIGHT;
            $textLine = new TextLine($line, $left, $top + self::BASELINE, self::FONT_SIZE, $this->paragraph, $spaceAfter);
            yield new Row($top, $this->cursor, $this->takeBreak(), $this->boxes, $textLine);
        }
    }

    private static function wrap(string $text, int $columns, bool $keepEmpty): Generator
    {
        $text = trim(preg_replace('/\s+/', ' ', $text));
        if ($text === '' && !$keepEmpty) {
            return;
        }

        $offset = 0;
        foreach (explode("\n", wordwrap($text, $columns, "\n", true)) as $line) {
            $offset += strlen($line);
            $spaceAfter = ($text[$offset] ?? null) === ' ';
            if ($spaceAfter) {
                ++$offset;
            }
            yield [$line, $spaceAfter || ($keepEmpty && $line !== '' && $offset === strlen($text))];
        }
    }
}
