<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;
use InvalidArgumentException;
use PocketArc\Galley\Html\Block;
use PocketArc\Galley\Html\BreakType;
use PocketArc\Galley\Paper;

final class TextLayout
{
    private const int FONT_SIZE = 16;
    private const int LINE_HEIGHT = 20;
    private const int BASELINE = 14;
    private const int COURIER_ADVANCE_PER_1000_EM = 600;

    private readonly int $pageHeight;
    private array $page = [];
    private int $pageIndex = 0;
    private int $usedOnPreviousPages = 0;
    private int $cursor = 0;
    private int $paragraph = 0;
    private bool $pendingBreak = false;

    private function __construct(private readonly Paper $paper)
    {
        $this->pageHeight = $paper->heightPx - 2 * $paper->marginPx;
    }

    public static function pages(iterable $flow, Paper $paper): Generator
    {
        $layout = new self($paper);
        $width = $paper->widthPx - 2 * $paper->marginPx;
        if (self::columns($width) < 1 || $layout->pageHeight < self::LINE_HEIGHT) {
            throw new InvalidArgumentException('The page must be at least one character wide and one line high.');
        }

        yield from $layout->contents($flow, $paper->marginPx, $width);
        yield $layout->pageIndex => $layout->page;
    }

    private static function columns(int $width): int
    {
        return intdiv($width * 1000, self::FONT_SIZE * self::COURIER_ADVANCE_PER_1000_EM);
    }

    private function makeRoom(int $height): Generator
    {
        if ($this->cursor > 0 && ($this->pendingBreak || $this->cursor + $height > $this->pageHeight)) {
            yield $this->pageIndex => $this->page;
            ++$this->pageIndex;
            $this->page = [];
            $this->usedOnPreviousPages += $this->cursor;
            $this->cursor = 0;
        }
        $this->pendingBreak = false;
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
        $available = $width - $block->leftInset - $block->rightInset;
        $contentWidth = $block->width ?? $available;
        if ($contentWidth > $available || self::columns($contentWidth) < 1) {
            throw new InvalidArgumentException('The block must fit within the available width and be wide enough for at least one character.');
        }
        if ($block->minimumHeight > $this->pageHeight) {
            throw new InvalidArgumentException('The block is taller than the printable area of the page.');
        }

        $this->pendingBreak = $this->pendingBreak || $block->breakBefore;
        if ($block->minimumHeight > 0) {
            yield from $this->makeRoom($block->minimumHeight);
        }
        $start = $this->usedOnPreviousPages + $this->cursor;
        yield from $this->contents($block->children, $left + $block->leftInset, $contentWidth);

        $top = $start - $this->usedOnPreviousPages;
        $bottom = $top + $block->minimumHeight;
        if ($block->height !== null && ($top < 0 || $this->cursor > $bottom)) {
            throw new InvalidArgumentException("The content exceeds the block's fixed height.");
        }
        $this->cursor = max($this->cursor, $bottom);
        $this->pendingBreak = $this->pendingBreak || $block->breakAfter;
    }

    private function lines(string $text, int $left, int $width, bool $keepEmpty): Generator
    {
        foreach (self::wrap($text, self::columns($width), $keepEmpty) as [$line, $spaceAfter]) {
            yield from $this->makeRoom(self::LINE_HEIGHT);
            $baseline = $this->paper->marginPx + $this->cursor + self::BASELINE;
            $this->page[] = new TextLine($line, $left, $baseline, self::FONT_SIZE, $this->paragraph, $spaceAfter);
            $this->cursor += self::LINE_HEIGHT;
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
