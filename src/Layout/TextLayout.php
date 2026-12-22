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
use PocketArc\Galley\PageLimitExceeded;
use PocketArc\Galley\Paper;
use PocketArc\Galley\PdfWriter;

final class TextLayout
{
    private readonly LineBreaker $breaker;

    private int $cursor = 0;
    private int $paragraph = 0;
    private PageBreak $pendingBefore = PageBreak::Auto;
    private PageBreak $pendingAfter = PageBreak::Auto;
    private array $boxes = [];
    private Paper $paper;
    private string $pageName;
    private int $sheetIndex;
    private int $rowCount = 0;
    private ?Row $previousRow = null;
    private array $empty = [];
    private array $afterBreak = [];
    private array $forcedSheets = [];
    private bool $measuringSections = false;
    private bool $invalidSection = false;
    private array $openedMinimums = [];
    private array $closedMinimums = [];
    private bool $measuringCover = false;
    private array $coverMinimums = [];

    private function __construct(
        private readonly Font $font,
        private readonly Flow $flow,
        private readonly int $resumeAfter = 0,
    ) {
        $this->breaker = new LineBreaker($font, $flow->fontSizePx);
        $this->pageName = $flow->firstPageName;
        $this->paper = $this->paperFor($this->pageName, 0);
        $this->sheetIndex = $resumeAfter > 0 ? 1 : 0;
    }

    public static function pages(Flow $flow, Font $font = Font::Courier): Generator
    {
        foreach (self::sheets($flow, $font) as [, $page]) {
            yield $page;
        }
    }

    public static function sheets(Flow $flow, Font $font = Font::Courier): Generator
    {
        // A forced break can change which side the next section starts on.
        // Once we yield a page, we can't revise its breaks.
        $layout = new self($font, $flow);
        $sections = $flow->needsSectionPlan() ? $layout->planSections() : null;
        foreach ($layout->groups($sections) as $rows) {
            $name = $rows[0]->pageName ?? $flow->firstPageName;
            $paper = $flow->paperFor($name, $layout->sheetIndex);
            yield [$paper, Paginator::place($rows, $paper, $layout->breaker), $name];
        }
    }

    private function planSections(): SectionPlan
    {
        return new SectionPlan((clone $this)->sections(0), (clone $this)->sections(1));
    }

    private function sections(int $side): Generator
    {
        // The first section always starts on the cover.
        $this->measuringSections = true;
        $rows = $this->rows();
        while ($rows->current() instanceof Row) {
            $rows->next();
        }
        // The innermost block's minimum height must be on top of the stack.
        yield array_reverse($this->openedMinimums);
        $this->sheetIndex = $side === 0 ? 2 : 1;
        while ($rows->current() === PageBreak::Forced) {
            $this->openedMinimums = $this->closedMinimums = [];
            $this->invalidSection = false;
            $offset = $this->rowCount;
            $rows->next();
            $top = $rows->current()->top;
            $next = Paginator::followingHeight($this->paperFor(...), $this->pageName, $this->paper, $this->sheetIndex + 1);
            $available = PdfWriter::MAX_PAGES - count($this->forcedSheets);
            $height = $this->paper->printableHeightPx;
            $capacity = new PageCapacity($available, $height, $next, $height);
            $section = $this->sectionRows($rows, $capacity);
            $plan = new BreakPlan($section, $this->breaker->lineHeight, $side, null);
            $overLimit = $section->getReturn();
            // For a given starting side, only the space needed to finish an open block can vary.
            yield function (array $remaining) use ($offset, $top, $plan, $next, $overLimit): ?array {
                if ($overLimit) {
                    return null;
                }
                if ($this->invalidSection) {
                    return [[], []];
                }
                $extra = [];
                $added = 0;
                foreach ($this->closedMinimums as [$row, $bottom]) {
                    $space = array_pop($remaining) - ($bottom - $top + $added);
                    if ($space > 0) {
                        $index = $row - $offset - 1;
                        $extra[$index] = ($extra[$index] ?? 0) + $space;
                        $added += $space;
                    }
                }
                $ends = $plan->endingSides($this->paper->printableHeightPx, $next, $extra);
                if ($ends === []) {
                    return [[], []];
                }
                $used = $this->previousRow->bottom - $top + $added;
                $available = PdfWriter::MAX_PAGES - count($this->forcedSheets);
                if ($used > $available * max($this->paper->printableHeightPx, $next)) {
                    return null;
                }
                foreach ($remaining as $index => $minimum) {
                    $remaining[$index] = max(0, $minimum - $used);
                }

                return [$ends, array_merge($remaining, array_reverse($this->openedMinimums))];
            };
        }
    }

    private function sectionRows(Generator $rows, PageCapacity $capacity): Generator
    {
        $overLimit = false;
        while (($row = $rows->current()) instanceof Row) {
            if (!$this->invalidSection && !$overLimit) {
                if ($capacity->accepts($row)) {
                    yield $row;
                } else {
                    $overLimit = true;
                }
            }
            $rows->next();
            if ($row->error !== null) {
                $this->invalidSection = true;
            }
        }

        return $overLimit;
    }

    private function groups(?SectionPlan $sections, ?int $coverProgress = null): Generator
    {
        if ($this->resumeAfter > 0 && $sections?->hasCoverMinimum) {
            // Rewrapping the cover text can change each block's remaining minimum height.
            $sections = $this->planSections();
        }
        $resume = $this->resumeAfter === 0 ? $this->continuations(...) : null;
        $nextPaper = fn (string $name, int $offset): Paper => $this->paperFor($name, $this->sheetIndex + $offset);
        $probe = clone $this;
        $preview = $probe->rows();
        $planFrom = function (int $top, int $height, int $next, int $following) use ($probe, $preview, $sections): BreakPlan {
            $capacity = new PageCapacity(PdfWriter::MAX_PAGES - $this->sheetIndex, $height, $next, $following);

            return new BreakPlan($this->remainingRows($probe, $preview, $top, $capacity), $this->breaker->lineHeight,
                $this->sheetIndex % 2, $sections?->endSide());
        };
        foreach (Paginator::groups($this->rows(), $nextPaper, $planFrom, $resume, $coverProgress, $sections) as $rows) {
            yield $rows;
            ++$this->sheetIndex;
        }
    }

    private function continuations(array $page, array $cuts, Paper $next, ?SectionPlan $sections): Generator
    {
        $trial = count($cuts) > 1;
        $first = min($cuts);
        $matches = [];
        $fitsOnSecond = [];
        $overLimit = false;
        $measured = $sections;
        $following = Paginator::followingHeight($this->paperFor(...), $this->pageName, $next);
        foreach ($cuts as $index => $cut) {
            if ($index === 1) {
                $probe = new self($this->font, $this->flow, $first);
                if ($sections?->hasCoverMinimum) {
                    $measured = $probe->planSections();
                }
                $height = $next->printableHeightPx;
                $capacity = new PageCapacity(PdfWriter::MAX_PAGES - 1, $height, $following, $height);
                $rows = $probe->coverRows($page, $height, $capacity, $measured);
                $plan = new BreakPlan($rows, $this->breaker->lineHeight, 1, $measured?->endSide());
                [$matches, $fitsOnSecond, $overLimit] = $rows->getReturn();
                $overLimit = $overLimit || $measured?->overLimit;
            }
            if (isset($fitsOnSecond[$cut]) && $measured?->endSide() === 0) {
                continue;
            }
            if (isset($plan, $matches[$cut])) {
                if ($overLimit || $measured?->feasible === false) {
                    continue;
                }
                if (!array_any($matches[$cut], static fn (array $extra, int $row) =>
                    $plan->canStartAt($row, $next->printableHeightPx, $following, $extra))) {
                    continue;
                }
            }
            yield $cut => fn (int $moved) => (new self($this->font, $this->flow, $cut))
                ->groups($sections, $trial ? $moved : null);
        }

        return $overLimit;
    }

    private function coverRows(array $page, int $height, PageCapacity $capacity, ?SectionPlan $sections): Generator
    {
        $cut = $this->resumeAfter;
        $matches = [$cut => [0 => []]];
        $tops = [];
        $onCover = $rewrapped = $bottom = 0;
        $start = $page[$cut - 1]->bottom;
        $hasMinimum = array_any($page, static fn (Row $row) => $row->minimumBottom > $start);
        $spansSection = $hasMinimum && $sections?->hasCoverMinimum;
        $sharedMinimum = $spansSection && !$sections->hasRemainingMinimum && !array_any(array_slice($page, $cut),
            static fn (Row $row) => $row->minimumBottom > 0);
        $this->measuringCover = $hasMinimum;
        $boundaries = [0 => $cut];
        $positions = [0 => $start];
        foreach ($this->rows() as $index => $row) {
            if ($row === PageBreak::Forced) {
                break;
            }
            // Text may still fit with different wrapping even if every matching
            // cover break falls before the remaining rows.
            if ($cut === count($page) && !$capacity->accepts($row)) {
                return [$matches, [], true];
            }
            // Equal row counts can hide different split points within a word.
            $rewrapped += $row->progress();
            $bottom = max($bottom, $row->requiredBottom());
            $previousCut = $cut;
            while (isset($page[$cut]) && $onCover + $page[$cut]->progress() <= $rewrapped) {
                $onCover += $page[$cut]->progress();
                ++$cut;
                if ($spansSection) {
                    $shift = $page[$cut - 1]->bottom - $row->bottom;
                    $aligned = $shift === 0 && isset($matches[$cut - 1]) && $onCover === $rewrapped;
                    if (!$aligned && (!$sharedMinimum || $shift < 0)) {
                        continue;
                    }
                }
                if ($onCover === $rewrapped) {
                    $matches[$cut] = [$index + 1 => []];
                } else {
                    $tops[$cut] = $row->top;
                    // A break inside a rewrapped line can leave the same number of lines or one fewer.
                    if ($row->line !== null && $row->error === null && $row->minimumBottom === 0
                        && $row->bottom - $row->top === $this->breaker->lineHeight) {
                        $matches[$cut] = [$index => [], $index + 1 => []];
                    }
                }
            }
            if ($this->measuringCover && $cut > $previousCut) {
                $boundaries[$index + 1] = $cut;
                $positions[$index] = $row->top;
                $positions[$index + 1] = $row->bottom;
                $this->measuringCover = $cut < count($page);
            }
            yield $row;
        }

        $this->adjustCoverMinimums($page, $matches, $boundaries, $positions);
        // If a section fits on the last sheet, every shorter suffix fits there too.
        $fitsOnSecond = array_filter(array_diff_key($tops, $matches), static fn (int $top) => $bottom - $top <= $height);

        return [$matches, $fitsOnSecond, false];
    }

    private function adjustCoverMinimums(array $page, array &$matches, array $boundaries, array $positions): void
    {
        foreach ($this->coverMinimums as [$first, $last, $gap]) {
            if (!isset($boundaries[$first])) {
                continue;
            }
            $start = $boundaries[$first];
            $offset = $page[$start - 1]->bottom - $positions[$first];
            $end = $boundaries[$last + 1] ?? count($page);
            for ($cut = $start + 1; $cut <= $end; ++$cut) {
                foreach ($matches[$cut] ?? [] as $row => $extra) {
                    if ($row > $last) {
                        continue;
                    }
                    // Extra height in inner blocks counts toward the enclosing block's minimum height.
                    $shift = $page[$cut - 1]->bottom - $positions[$row] - $offset + array_sum($extra);
                    $change = max(0, $gap - $shift) - max(0, $gap);
                    if ($change !== 0) {
                        $matches[$cut][$row][$last] = ($extra[$last] ?? 0) + $change;
                    }
                }
            }
        }
    }

    private function remainingRows(self $probe, Generator $rows, int $top, PageCapacity $capacity): Generator
    {
        while (($row = $rows->current()) !== null) {
            if ($row === PageBreak::Forced) {
                // Earlier forced breaks must fall on the same sheets in both iterators.
                $index = $this->forcedSheets[count($probe->forcedSheets)] ?? null;
                if ($index === null) {
                    return;
                }
                $probe->sheetIndex = $index;
            } elseif ($row->top >= $top) {
                if (!$capacity->accepts($row)) {
                    throw new PageLimitExceeded();
                }
                yield $row;
            }
            $rows->next();
        }
    }

    private function selectPage(string $name, PageBreak $before): Generator
    {
        if ($this->rowCount > 0 && ($name !== $this->pageName || $before === PageBreak::Forced)) {
            // A preceding block can span several sheets and change which side the next section starts on.
            yield PageBreak::Forced;
            $this->forcedSheets[] = $this->sheetIndex;
        } elseif ($this->resumeAfter === 0 || $this->rowCount !== $this->resumeAfter) {
            return;
        }
        $this->pageName = $name;
        try {
            $this->paper = $this->paperFor($name, $this->sheetIndex);
        } catch (InvalidArgumentException $error) {
            if (!$this->measuringSections) {
                throw $error;
            }
            // A sheet can be invalid on one side and valid on the other.
            $this->invalidSection = true;
            $this->paper = $this->flow->paper;
        }
    }

    private function paperFor(string $name, int $index): Paper
    {
        $paper = $this->flow->paperFor($name, $index);
        if (!$this->breaker->fitsCharacter($paper->printableWidthPx) || $paper->printableHeightPx < $this->breaker->lineHeight) {
            throw new InvalidArgumentException('The page must be at least one character wide and one line high.');
        }

        return $paper;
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
            if (!$this->measuringSections) {
                throw new InvalidArgumentException($error);
            }
            $this->invalidSection = true;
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
        $first = $this->measuringCover ? max(0, $this->rowCount - $this->resumeAfter) : null;
        $start = $this->cursor;
        $this->cursor += $block->borderWidth;
        $minimumBottom = $this->cursor + $block->minimumHeight;
        $paint = $block->background !== null || $block->borderWidth > 0;
        if ($paint) {
            $this->boxes[] = $box;
        }

        $started = false;
        $spanning = false;
        $last = null;
        foreach ($children as $row) {
            if ($row === PageBreak::Forced) {
                if ($last !== null) {
                    if ($block->height !== null) {
                        throw new InvalidArgumentException("The content exceeds the block's fixed height.");
                    }
                    if ($this->measuringSections && !$spanning && $block->minimumHeight > 0) {
                        // A block's remaining minimum height depends on how its text wrapped before the forced break.
                        $this->openedMinimums[] = max(0, $minimumBottom - $last->bottom);
                        $spanning = true;
                    }
                    // The block's bottom border belongs on its last row, even across a forced break.
                    yield $last;
                    $last = null;
                }
                yield $row;
                continue;
            }
            if (!$started) {
                $started = true;
                $row->top = $start;
                if ($block->minimumHeight > 0) {
                    $row->minimumBottom = max($row->minimumBottom, $minimumBottom + $block->borderWidth);
                }
            } elseif ($last !== null) {
                if ($block->height !== null) {
                    $row->canBreakBefore = false;
                }
                if ($block->breakInside === PageBreak::Avoid) {
                    ++$row->avoidInsideDepth;
                }
                yield $last;
            }
            if ($block->height !== null && $row->bottom > $minimumBottom) {
                $row->error ??= "The content exceeds the block's fixed height.";
            }
            $last = $row;
        }

        if ($spanning) {
            $this->closedMinimums[] = [$this->rowCount, $this->cursor];
        } else {
            // The cover break determines how much extra height the last row needs to meet the block's minimum height.
            if ($first !== null && $block->height === null && $block->minimumHeight > 0 && $last !== null
                && $this->rowCount > $this->resumeAfter) {
                $this->coverMinimums[] = [$first, $this->rowCount - $this->resumeAfter - 1, $minimumBottom - $this->cursor];
            }
            $this->cursor = max($this->cursor, $minimumBottom);
        }
        $this->cursor += $block->borderWidth;
        if ($last === null && $this->cursor > $start) {
            yield from $this->selectPage($block->pageName, $this->pendingBefore);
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
        yield from $this->selectPage($name, $this->pendingBefore->combine($this->pendingAfter));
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
        $this->cursor += $this->breaker->lineHeight;
        $line = new TextLine($text, $left, $top + $this->breaker->baseline, $this->flow->fontSizePx, $this->paragraph, $spaceAfter);

        return $this->advance(new Row($top, $this->cursor, $this->paper, $this->pageName,
            $this->takeBreak(), $this->boxes, $line, $error));
    }
}
