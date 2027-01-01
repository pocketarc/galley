<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Closure;
use Generator;
use InvalidArgumentException;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Css\PageBreak;
use PocketArc\Galley\Html\Block;
use PocketArc\Galley\Html\BreakType;
use PocketArc\Galley\Html\ElementStrings;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Html\HiddenStrings;
use PocketArc\Galley\Html\InlineContent;
use PocketArc\Galley\Html\TextRole;
use PocketArc\Galley\Html\TextRun;
use PocketArc\Galley\Html\WrapMode;
use PocketArc\Galley\Paper;
use PocketArc\Galley\PdfWriter;
use WeakMap;

final class TextLayout
{
    private readonly LineBreaker $breaker;

    private int $cursor = 0;
    private int $pendingMargin = 0;
    private int $pendingTop = 0;
    private ?int $leadingMargin = null;
    private int $minimumId = 0;
    private int $paragraph = 0;
    private int $structure = 0;
    private PageBreak $pendingBefore = PageBreak::Auto;
    private PageBreak $pendingAfter = PageBreak::Auto;
    private PageBreak $beforeFlowRoot = PageBreak::Auto;
    private array $boxes = [];
    private Paper $paper;
    private string $pageName;
    private int $sheetIndex;
    private int $rowCount = 0;
    private int $sourceLine = 0;
    private ?Row $previousRow = null;
    private array $pendingStrings = [];
    private array $pendingMarkers = [];
    private array $pendingHidden = [];
    private array $pendingInline = [];
    private array $inlineRanges = [];
    private ?InlineContent $inlineContent = null;
    private int $stringDepth = 0;
    private int $stringOrder = 0;
    private array $empty = [];
    private array $afterBreak = [];
    private array $forcedSheets = [];
    private bool $measuringSections = false;
    private bool $skippingSection = false;
    private ?string $sectionError = null;
    private array $openedMinimums = [];
    private array $closedMinimums = [];
    private bool $measuringCover = false;
    private ?WeakMap $wrappedText = null;
    private array $coverMinimums = [];
    private ?array $spanningMinimums = null;

    private function __construct(
        private readonly Flow $flow,
        private readonly int $resumeAfter = 0,
        private readonly bool $openingOnly = false,
        private readonly HeightLimits $heightLimits = new HeightLimits(),
        private readonly bool $openingGroupOnly = false,
        private readonly ?Closure $interrupted = null,
    ) {
        $breaker = new LineBreaker($flow->font, $flow->fontSizePx, $flow->lineHeightPx);
        $this->breaker = $breaker->withAlignment($flow->rootAlignment);
        $this->pageName = $flow->firstPageName;
        $this->paper = $this->paperFor($this->pageName, 0);
        $this->sheetIndex = $resumeAfter > 0 ? 1 : 0;
    }

    public static function checkOpeningRows(Flow $flow): void
    {
        $layout = new self($flow, openingGroupOnly: true);
        foreach ($layout->groups(null) as $rows) {
            $layout->heightLimits->checkOpeningRows($rows);
        }
    }

    public static function pages(Flow $flow): Generator
    {
        foreach (self::sheets($flow) as [, $page]) {
            yield $page;
        }
    }

    public static function sheets(Flow $flow, ?Closure $interrupted = null): Generator
    {
        // A forced break can change which side the next section starts on.
        // Once we yield a page, we can't revise its breaks.
        $layout = new self($flow, interrupted: $interrupted);
        $sections = $flow->needsSectionPlan() ? $layout->planSections() : null;
        foreach ($layout->groups($sections) as $rows) {
            $layout->heightLimits->check($rows);
            $name = $rows[0]->pageName ?? $flow->firstPageName;
            $paper = $flow->paperFor($name, $layout->sheetIndex);
            yield [$paper, $rows === [] ? $layout->takeStrings() : Paginator::place($rows, $paper), $name];
        }
    }

    private function planSections(): SectionPlan
    {
        return new SectionPlan((clone $this)->sections(0), (clone $this)->sections(1));
    }

    private function sections(int $side): Generator
    {
        $this->measuringSections = true;
        $rows = $this->rows();
        if ($this->resumeAfter === 0) {
            self::skipOpeningRows($rows, new PageCapacity(1, $this->paper->printableHeightPx, 0, 0));
        }
        if (($row = $rows->current()) instanceof Row) {
            try {
                $second = $this->paperFor($row->pageName, 1);
            } catch (InvalidArgumentException) {
                yield [];
                return;
            }
            $following = Paginator::followingHeight($this->paperFor(...), $row->pageName, $second);
            if ($this->resumeAfter === 0 && $rows->key() > 0
                && $row->paper->printableWidthPx !== $second->printableWidthPx) {
                yield from (new self($this->flow, $rows->key(), heightLimits: $this->heightLimits))->sections($side);
                return;
            }
            $height = $second->printableHeightPx;
            $capacity = new PageCapacity(PdfWriter::MAX_PAGES - 1, $height, $following, $height);
            if (self::skipOpeningRows($rows, $capacity) !== null) {
                yield [];
                return;
            }
        }
        // The innermost block's minimum height must be on top of the stack.
        yield array_reverse($this->openedMinimums);
        $this->sheetIndex = $side === 0 ? 2 : 1;
        while ($rows->current() === PageBreak::Forced) {
            $this->openedMinimums = $this->closedMinimums = [];
            $this->sectionError = null;
            yield $this->measureSection($rows, $side);
            // Both page-side iterators must reach the same forced break, even if one side has failed.
            $this->skippingSection = true;
            while ($rows->current() instanceof Row) {
                $rows->next();
            }
            $this->skippingSection = false;
        }
    }

    private function measureSection(Generator $rows, int $side): SectionSpan|Closure
    {
        $offset = $this->rowCount;
        $rows->next();
        $top = $rows->current()->top;
        $next = Paginator::followingHeight($this->paperFor(...), $this->pageName, $this->paper, $this->sheetIndex + 1);
        $available = PdfWriter::MAX_PAGES - count($this->forcedSheets);
        $height = $this->paper->printableHeightPx;
        $section = $this->sectionRows($rows, $available, $next);
        $plan = new BreakPlan($section, $this->breaker->lineHeight, $side, null);
        $failure = $section->getReturn();
        if ($failure === SectionFailure::Block || ($failure !== null && $next === 0)) {
            return static fn (array $remaining) => $failure;
        }

        $closed = $this->closedMinimums;
        $opened = array_reverse($this->openedMinimums);
        $span = $this->previousRow->bottom - $top;
        $limit = $available * max($height, $next) + $plan->gapHeight;
        if ($closed === [] && $failure === null) {
            $ends = $plan->endingSides($height, $next, []);
            if ($opened === [] && $ends !== [] && $span <= $limit) {
                return new SectionSpan($span, $ends);
            }

            return static fn (array $remaining) => self::sectionResult($ends, $span, $limit, $remaining, $opened);
        }

        // For a given starting side, only the space needed to finish an open block can vary.
        return static function (array $remaining) use (
            $offset, $top, $plan, $height, $next, $closed, $opened, $span, $limit, $failure,
        ): array|SectionFailure|string {
            $extra = [];
            $added = 0;
            foreach ($closed as [$row, $bottom]) {
                $space = array_pop($remaining) - ($bottom - $top + $added);
                if ($space > 0) {
                    $index = $row - $offset - 1;
                    $extra[$index] = ($extra[$index] ?? 0) + $space;
                    $added += $space;
                }
            }
            if ($failure !== null) {
                // The capacity estimate is a lower bound, so it may skip short sheets.
                // Layout cannot skip a sheet, but a valid break earlier in the section
                // can move the block to a taller sheet.
                return $plan->canFitPrefix($height, $next, $extra) ? $failure : SectionFailure::Block;
            }

            return self::sectionResult($plan->endingSides($height, $next, $extra), $span + $added, $limit, $remaining, $opened);
        };
    }

    private static function skipOpeningRows(Generator $rows, PageCapacity $capacity): SectionFailure|string|null
    {
        while (($row = $rows->current()) instanceof Row) {
            if ($row->retryOnNextPage) {
                return SectionFailure::Width;
            }
            if (($failure = $capacity->add($row)) !== null) {
                return $failure;
            }
            $rows->next();
        }

        return null;
    }

    private static function sectionResult(
        array $ends,
        int $used,
        int $limit,
        array $remaining,
        array $opened,
    ): array|SectionFailure {
        if ($ends === []) {
            return [[], []];
        }
        if ($used > $limit) {
            return SectionFailure::PageLimit;
        }
        foreach ($remaining as $index => $minimum) {
            $remaining[$index] = max(0, $minimum - $used);
        }

        return [$ends, array_merge($remaining, $opened)];
    }

    private function sectionRows(Generator $rows, int $available, int $next): Generator
    {
        $first = $rows->current();
        $height = $first->paper->printableHeightPx;
        $firstBottom = $first->top + $height;
        if ($first->requiredBottom() > $firstBottom) {
            return $this->sectionError ?? $first->error ?? SectionFailure::Block;
        }
        $capacity = new PageCapacity($available, $height, $next, $height);
        while (($row = $rows->current()) instanceof Row) {
            if (($error = $this->sectionError ?? $row->error) !== null) {
                return $error;
            }
            if ($firstBottom !== null && $row->requiredBottom() > $firstBottom) {
                if ($this->closedMinimums === [] && $next > 0 && $row->requiredBottom() - $row->top > $next) {
                    return SectionFailure::Block;
                }
                $firstBottom = null;
            }
            $failure = $capacity->add($row);
            if ($failure === SectionFailure::Width) {
                try {
                    $this->paperFor($row->pageName, $this->sheetIndex + 1);
                } catch (InvalidArgumentException $error) {
                    return $error->getMessage();
                }
            }
            if ($failure !== null) {
                return $failure;
            }
            yield $row;
            $rows->next();
            if ($row->error !== null) {
                return $row->error;
            }
        }

        return $this->sectionError;
    }

    private function groups(?SectionPlan $sections, ?int $coverProgress = null): Generator
    {
        if ($this->resumeAfter > 0 && $sections?->hasCoverMinimum) {
            // Rewrapping the cover text can change each block's remaining minimum height.
            $sections = $this->planSections();
        }
        $resume = $this->resumeAfter === 0 ? $this->rewrap(...) : null;
        $nextPaper = fn (string $name, int $offset): Paper => $this->paperFor($name, $this->sheetIndex + $offset);
        $probe = clone $this;
        $preview = $probe->rows();
        $planFrom = function (int $top, int $height, int $next, int $following) use ($probe, $preview, $sections): array {
            $capacity = new PageCapacity(PdfWriter::MAX_PAGES - $this->sheetIndex, $height, $next, $following);
            $rows = $this->remainingRows($probe, $preview, $top, $capacity);
            $plan = new BreakPlan($rows, $this->breaker->lineHeight, $this->sheetIndex % 2, $sections?->endSide());

            return [$plan, $rows->getReturn() === SectionFailure::PageLimit];
        };
        foreach (Paginator::groups($this->rows(), $nextPaper, $planFrom, $resume, $coverProgress, $sections, $this->interrupted) as $rows) {
            yield $rows;
            ++$this->sheetIndex;
        }
    }

    private function rewrap(
        array $page,
        array $cuts,
        Paper $next,
        ?SectionPlan $sections,
        int $earliestTop,
        bool $openingOnly = false,
    ): array {
        $trial = count($cuts) > 1;
        $resume = fn (int $cut) => fn (int $moved) =>
            (new self($this->flow, $cut, $openingOnly, $this->heightLimits, $this->openingGroupOnly, $this->interrupted))
                ->groups($sections, $trial ? $moved : null);
        $following = Paginator::followingHeight($this->paperFor(...), $this->pageName, $next);
        $trials = fn (int $bound) => $this->continuations(
            $page, $cuts, $next, $sections, $earliestTop, $following, $resume, $bound,
        );
        $firstProgressCut = $trial && $following > 0 ? $this->earliestCoverBreak($page, $next, min($cuts)) : 1;

        return Paginator::chooseCoverBreak($page, $cuts, $trials, $earliestTop, $firstProgressCut);
    }

    private function continuations(
        array $page,
        array $cuts,
        Paper $next,
        ?SectionPlan $sections,
        int $earliestTop,
        int $following,
        Closure $resume,
        int $bound,
    ): Generator {
        $preferred = $cuts[0];
        $minimum = $preferred + 1;
        if ($preferred >= $bound) {
            $minimum = yield $preferred => [$resume($preferred), []];
        }
        if ($following === 0) {
            $minimum = $this->earliestCoverBreak($page, $next, $minimum);
        }
        $remaining = array_filter($cuts, static fn (int $cut) => $cut >= $minimum && $cut >= $bound);
        if ($remaining === [] || ($minimum >= $bound && $remaining === [$preferred])) {
            return null;
        }

        $first = min($remaining);
        $probe = new self($this->flow, $first, heightLimits: $this->heightLimits, openingGroupOnly: $this->openingGroupOnly);
        $height = $next->printableHeightPx;
        $capacity = new PageCapacity(PdfWriter::MAX_PAGES - 1, $height, $following, $height);
        if ($minimum >= $bound && count($remaining) === 1) {
            yield $first => [$resume($first), []];
            // The paginator resumes here only if it rejects the last cover break.
            $failure = self::skipOpeningRows($probe->rows(), $capacity);
            return is_string($failure) ? $failure : null;
        }

        $rows = (clone $probe)->coverRows($page, $height, $capacity, $sections);
        $plan = new BreakPlan($rows, $this->breaker->lineHeight, 1, null);
        $cover = $rows->getReturn();
        $minimumBreak = 0;
        $runStart = count($page);
        if (isset($cover->matches[$runStart]) && !array_any($page, static fn (Row $part) => $part->error !== null)) {
            $minimumBreak = array_key_first($cover->matches[$runStart]) + 1;
            // A <br> starts a new line within the same PDF paragraph.
            while ($runStart > $first && $page[$runStart - 1]->softWrapAfter) {
                --$runStart;
            }
        }
        if ($cover->openings !== []) {
            $measure = SectionPlan::trials((clone $probe)->sections(0), (clone $probe)->sections(1));
        }
        $failureToReport = $bound > 1 ? $cover->failureAfterCover : null;
        foreach ($remaining as $cut) {
            if ($cut === $preferred || $cut < $minimum) {
                continue;
            }
            if (isset($cover->fitsOnSecond[$cut]) && !$sections?->hasCoverMinimum && $sections?->endSide() === 0) {
                continue;
            }
            $matches = $cover->matches[$cut] ?? null;
            if ($matches !== null) {
                $possible = false;
                $hasError = isset($cover->errors[$cut]);
                $required = isset($page[$cut]) && $page[$cut]->top < $earliestTop && !$hasError
                    ? $minimumBreak : 0;
                $split = $page[$cut - 1]->softWrapAfter ? array_key_first($matches) : null;
                if ($required > 0 && $cut > $runStart && count($matches) > 1) {
                    --$required;
                }
                foreach ($matches as $row => $extra) {
                    if (isset($cover->starts[$cut]) && $row !== $cover->starts[$cut] && !$hasError) {
                        continue;
                    }
                    [$failure, $endSide] = isset($measure, $cover->openings[$cut][$row])
                        ? $measure($cover->openings[$cut][$row])
                        : [$sections?->failure(), $sections?->endSide()];
                    if ($failure !== null && $failure !== SectionFailure::PageLimit) {
                        continue;
                    }
                    if ($plan->canStartAt($row, $next->printableHeightPx, $following, $extra, $endSide, $required,
                        insideLine: $row === $split)) {
                        if ($failure === SectionFailure::PageLimit) {
                            $failureToReport = $failure;
                            continue;
                        }
                        $possible = true;
                        break;
                    }
                }
                if (!$possible) {
                    continue;
                }
            }
            $minimum = yield $cut => [$resume($cut), $cover->errors];
        }

        return $failureToReport;
    }

    private function earliestCoverBreak(array $page, Paper $next, int $minimum): int
    {
        $remaining = $next->printableHeightPx;
        $lineHeight = $this->breaker->lineHeight;
        $perLine = $this->breaker->maxCharactersPerLine($next->printableWidthPx) + 1;
        $overflow = 0;
        for ($index = count($page) - 1; $index >= $minimum; --$index) {
            $row = $page[$index];
            if ($row->line === null) {
                continue;
            }
            // A line can have more characters than columns when preserved spaces hang past the line end or take up no width.
            if ($row->preservesSpaces) {
                return $minimum;
            }
            $breaker = $row->breaker ?? $this->breaker;
            $columns = $breaker->maxCharactersPerLine($next->printableWidthPx);
            if ($row->constraint !== null) {
                $row->constraint->measure($next->printableWidthPx);
                $columns = $breaker->maxCharactersPerLine($row->constraint->content) ?: $columns;
            }
            // Galley consumes the space at a line break without counting its width.
            $capacity = $columns + 1;
            if ($capacity !== $perLine || $lineHeight !== $breaker->lineHeight) {
                $remaining -= intdiv($overflow, $perLine) * $lineHeight;
                $lineHeight = $breaker->lineHeight;
                $overflow = 0;
                $perLine = $capacity;
            }
            // Counting each cover row's first line here can hide deferred layout errors.
            $overflow += max(0, $row->progress() - $perLine);
            if ($overflow > intdiv($remaining, $lineHeight) * $perLine) {
                return $index + 1;
            }
        }

        return $minimum;
    }

    /** @return Generator<int, Row, mixed, CoverMeasurements> */
    private function coverRows(array $page, int $height, PageCapacity $capacity, ?SectionPlan $sections): Generator
    {
        $cut = $this->resumeAfter;
        $matches = [$cut => [0 => []]];
        $this->wrappedText = new WeakMap();
        $splits = $starts = [];
        $lastLines = [];
        $tops = [];
        $onCover = $rewrapped = $bottom = 0;
        $start = $page[$cut - 1]->bottom;
        if ($sections?->hasCoverMinimum) {
            $this->spanningMinimums = [];
        }
        $this->measuringCover = $this->spanningMinimums !== null
            || array_any($page, static fn (Row $row) => $row->minimumBottom > $start);
        $boundaries = [0 => $cut];
        $positions = [0 => $start];
        $errors = [];
        $unchecked = $cut;
        $rows = $this->rows();
        while (($row = $rows->current()) instanceof Row) {
            $index = $rows->key();
            // Text may still fit with different wrapping even if every matching
            // cover break falls before the remaining rows.
            $failure = $cut === count($page) ? $capacity->add($row) : null;
            if ($failure === SectionFailure::PageLimit) {
                break;
            }
            // Equal row counts can hide different split points within a word.
            $rewrapped += $row->progress();
            $bottom = max($bottom, $row->requiredBottom());
            $previousCut = $cut;
            while (isset($page[$cut]) && $onCover + $page[$cut]->progress() <= $rewrapped) {
                $onCover += $page[$cut]->progress();
                ++$cut;
                if ($onCover === $rewrapped) {
                    $matches[$cut] = [$index + 1 => []];
                } elseif ($row->canMeasureSuffix && !$row->differentFirstWidth && !$row->variableHeight) {
                    // Breaking a wider or narrower line can change the line count by more than one.
                    $tops[$cut] = $row->top;
                    if ($row->line !== null && $row->error === null) {
                        $topInset = $row->line->baselinePx - $row->line->baselineOffsetPx - $row->top;
                        $extra = $topInset === 0 ? [] : [$index => -$topInset];
                        if ($row->softWrapAfter) {
                            // A break inside a rewrapped line can save at most one line.
                            $matches[$cut] = [$index => $extra, $index + 1 => []];
                            $splits[$cut] = $onCover;
                        } else {
                            // If the last line fits on the next sheet and the row already meets the minimum
                            // height, moving the break changes only the space below the text.
                            $lastLines[$cut] = [$index => $extra];
                        }
                    }
                }
            }
            if (!$row->softWrapAfter && $splits !== []) {
                $this->matchSplits($starts, $splits, $row, $index, $rewrapped);
                $splits = [];
            }
            if ($this->measuringCover && $cut > $previousCut) {
                $boundaries[$index + 1] = $cut;
                $positions[$index] = $row->top;
                $positions[$index + 1] = $row->bottom;
                $this->measuringCover = $cut < count($page);
            }
            yield $row;
            if ($failure === SectionFailure::Width && !$sections?->hasCoverMinimum) {
                break;
            }
            // Moving the cover break can reduce the extra space needed to meet the minimum height.
            if ($failure === SectionFailure::Block
                && !array_any($this->coverMinimums, static fn (array $minimum) => $minimum[1] === $index && $minimum[2] > 0)) {
                $failureAfterCover = $failure;
                break;
            }
            if (!is_string($failure)) {
                $rows->next();
            }
            if ($row->error !== null) {
                // Only the first width error matters for each break. Any earlier break would still put that row on a later sheet.
                while ($unchecked <= $previousCut) {
                    $errors[$unchecked++] = $row->error;
                }
            }
            if (is_string($failure)) {
                return new CoverMeasurements(errors: $errors, failureAfterCover: $failure);
            }
        }

        foreach ($lastLines as $cut => $match) {
            if (!isset($errors[$cut])) {
                $matches[$cut] = $match;
            }
        }
        $this->adjustCoverMinimums($page, $matches, $boundaries, $positions);
        // If a section fits on the last sheet, every shorter suffix fits there too.
        $fitsOnSecond = array_filter(array_diff_key($tops, $matches), static fn (int $top) => $bottom - $top <= $height);

        $openings = [];
        foreach (array_reverse($this->spanningMinimums ?? []) as [$first, $gap]) {
            $start = $first === null ? null : $boundaries[$first] ?? null;
            $offset = $start === null ? 0 : $page[$start - 1]->bottom - $positions[$first];
            foreach ($matches as $cut => $trials) {
                foreach ($trials as $row => $extra) {
                    $shift = $start === null || $cut <= $start
                        ? 0
                        : $page[$cut - 1]->bottom - $positions[$row] - $offset + array_sum($extra);
                    $openings[$cut][$row][] = max(0, $gap - $shift);
                }
            }
        }

        return new CoverMeasurements(
            errors: $errors,
            failureAfterCover: $failureAfterCover ?? $errors[count($page)] ?? null,
            matches: $matches,
            fitsOnSecond: $fitsOnSecond,
            openings: $openings,
            starts: $starts,
        );
    }

    private function matchSplits(array &$starts, array $splits, Row $last, int $index, int $rewrapped): void
    {
        if (!isset($this->wrappedText[$last])) {
            return;
        }
        [$inline, $width] = $this->wrappedText[$last];
        // Each explicit line break adds a space to the PDF text but no width to the run.
        $start = $rewrapped - strlen($inline->text) - ($last->line->spaceAfter ? 1 : 0);
        $breaker = $last->breaker ?? $this->breaker;
        foreach ($breaker->suffixStarts($inline->text, $width, $inline->breaks) as $offset) {
            while ($splits !== [] && end($splits) >= $start + $offset) {
                $starts[array_key_last($splits)] = $index;
                array_pop($splits);
            }
            if ($splits === []) {
                return;
            }
            --$index;
        }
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
                $failure = $capacity->add($row);
                if ($failure === SectionFailure::PageLimit) {
                    return $failure;
                }
                yield $row;
                if ($failure !== null) {
                    return;
                }
            }
            $rows->next();
        }
    }

    private function selectPage(string $name, PageBreak $before): Generator
    {
        // At a forced page break, the PDF writer may receive the previous line before Galley creates the next.
        $previous = $this->previousRow?->line;
        if ($previous !== null && $previous->text !== '' && $previous->structure === $this->structure
            && $previous->paragraph !== $this->paragraph) {
            $this->previousRow->spaceAfterBlock = true;
        }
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
            $this->sectionError = $error->getMessage();
            $this->paper = $this->flow->paper;
        }
    }

    private function paperFor(string $name, int $index): Paper
    {
        $paper = $this->flow->paperFor($name, $index);
        $this->breaker->checkPaper($paper);

        return $paper;
    }

    private function rows(): Generator
    {
        $skip = $this->resumeAfter;
        $opening = true;
        $forced = false;
        foreach ($this->contents($this->flow, null, $this->pageName) as $row) {
            if ($row === PageBreak::Forced) {
                if ($this->openingOnly) {
                    return;
                }
                $forced = true;
            } elseif ($opening || $forced) {
                // The next row keeps its top margin after a forced break and starts at the top of the printable area after an automatic break.
                $row->top = $opening ? 0 : $row->top - $row->leadingMargin;
                $opening = $forced = false;
            }
            if ($skip > 0) {
                --$skip;
            } else {
                yield $row;
            }
            if ($this->openingGroupOnly && $row instanceof Row && !$row->continuesHeightLimit) {
                return;
            }
        }
        // The final string assignment can affect the page header even if no row follows it.
        if ($this->previousRow !== null && $this->pendingStrings !== []) {
            array_push($this->previousRow->stringsAfter, ...$this->takeStrings());
        }
        $error = $this->measureEmpty($this->empty, $this->paper) ?? $this->measureEmpty($this->afterBreak, $this->paper);
        if ($error !== null) {
            if (!$this->measuringSections) {
                throw new InvalidArgumentException($error);
            }
            $this->sectionError ??= $error;
        }
    }

    private function measureEmpty(array $constraints, Paper $paper): ?string
    {
        foreach ($constraints as $constraint) {
            $error = $constraint instanceof BlockWidth
                ? $constraint->measure($paper->printableWidthPx)
                : $this->measureEmpty($constraint, $paper);
            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    private function advance(Row $row): Row
    {
        $row->error ??= $this->measureEmpty($this->empty, $row->paper) ?? $this->measureEmpty($this->afterBreak, $row->paper);
        $this->empty = $this->afterBreak = [];
        if ($this->pendingStrings !== []) {
            $row->stringsBefore = $this->takeStrings();
        }
        $row->leadingMargin = $this->leadingMargin ?? 0;
        $row->afterCover = $this->resumeAfter > 0 && $this->rowCount === $this->resumeAfter;
        $this->leadingMargin = null;
        $this->previousRow = $row;
        ++$this->rowCount;

        return $row;
    }

    private function takeStrings(): array
    {
        $strings = $this->pendingStrings;
        $this->pendingStrings = $this->pendingHidden = [];

        return $strings;
    }

    private function pendingBreak(): PageBreak
    {
        return $this->pendingBefore->combine($this->beforeFlowRoot)->combine($this->pendingAfter);
    }

    private function takeBreak(): PageBreak
    {
        $break = $this->pendingBreak();
        $this->pendingBefore = $this->pendingAfter = $this->beforeFlowRoot = PageBreak::Auto;

        return $break;
    }

    private function contents(iterable $flow, ?BlockBox $parent, string $name): Generator
    {
        $start = $this->rowCount;
        $firstInBlock = true;
        $color = $parent->color ?? Color::BLACK;
        $language = $parent->language->tag ?? $this->flow->language;
        $base = ($parent->breaker ?? $this->breaker)->base;
        $inline = new InlineText($color, $language, $base);
        foreach ($flow as $part) {
            if (is_string($part) || $part instanceof TextRun || $part instanceof InlineBox) {
                $offset = strlen($inline->text);
                $inline->append($part);
                if ($this->inlineContent !== null && !$part instanceof InlineBox) {
                    $this->inlineContent->append($part->text ?? $part, $part->language ?? $parent?->language,
                        $part->generated ?? false);
                }
                if ($this->pendingInline !== []) {
                    // Preserved spaces can stay on the previous sheet when the first word wraps.
                    $offset += strspn($inline->text, " \t", $offset);
                    if ($offset < strlen($inline->text)) {
                        foreach ($this->pendingInline as $title) {
                            $inline->addStrings($title, $offset);
                        }
                        $this->pendingInline = [];
                    }
                }
                continue;
            }
            if ($part instanceof ElementStrings) {
                if ($part !== ElementStrings::end()) {
                    $part->order = ++$this->stringOrder;
                    $part->language = $language;
                    $this->pendingInline[] = $part;
                    $this->inlineContent ??= new InlineContent();
                    $this->inlineRanges[] = $this->inlineContent->open($part);
                } else {
                    $this->inlineContent->close(array_pop($this->inlineRanges));
                    if ($this->inlineRanges === []) {
                        $this->inlineContent = null;
                    }
                    if ($this->pendingInline !== []) {
                        $title = array_pop($this->pendingInline);
                        if ($inline->text === '') {
                            $this->pendingStrings[] = $title;
                        } else {
                            $inline->addStrings($title);
                        }
                    }
                }
                continue;
            }
            if ($part instanceof HiddenStrings) {
                $part = $part->at(++$this->stringOrder);
                if ($inline->text !== '') {
                    // A hidden block can change the running title without interrupting the surrounding text.
                    $inline->addStrings($part);
                } elseif ($this->pendingBreak() === PageBreak::Forced) {
                    $this->pendingStrings[] = $part;
                } elseif ($this->rowCount === $start) {
                    // Applying a hidden heading's title before paginating the section's first row can put the title on the previous page.
                    $this->pendingStrings[] = $part;
                    $this->pendingHidden[] = array_key_last($this->pendingStrings);
                } else {
                    $this->previousRow->stringsAfter[] = $part;
                }
                continue;
            }
            if ($part === BreakType::Opportunity) {
                $inline->opportunity($firstInBlock && $parent?->insideMarker !== null);
                continue;
            }

            $next = new InlineText($color, $language, $base);
            if ($part === BreakType::GeneratedLine) {
                $inline->continueLabel($next);
            }
            // The marker must precede the item's first block even if the block contains no text.
            $markerLine = $this->pendingMarkers !== [] && $part instanceof Block && $part->isRule;
            yield from $this->lines($inline, $parent, $part instanceof BreakType, $name, $firstInBlock, $markerLine);
            $firstInBlock = false;
            $inline = $next;

            if ($part instanceof Block) {
                $this->blockBoundary($part);
                yield from $this->block($part, $parent);
                // An empty child has no row of its own, so its width depends on the sheet its parent places it on.
                if ($this->rowCount > $start && $this->empty !== []) {
                    $this->previousRow->error ??= $this->measureEmpty($this->empty, $this->previousRow->paper);
                    $this->empty = [];
                }
                $this->blockBoundary($part);
            } else {
                if ($part === BreakType::Line) {
                    ++$this->sourceLine;
                }
                $this->inlineContent?->lineBreak($part === BreakType::GeneratedLine);
            }
        }

        // A list item with a marker still occupies a line when all its content is hidden.
        $markerLine = $this->pendingMarkers !== [] && $parent !== null && isset($this->pendingMarkers[spl_object_id($parent)]);
        yield from $this->lines($inline, $parent, false, $name, $firstInBlock, $markerLine);
        if ($this->rowCount > $start && $this->afterBreak !== []) {
            $this->previousRow->error ??= $this->measureEmpty($this->afterBreak, $this->previousRow->paper);
            $this->afterBreak = [];
        }
    }

    private function blockBoundary(Block $block): void
    {
        $this->inlineContent?->blockBoundary();
        ++$this->paragraph;
        // A block span can start a new line without starting a new PDF paragraph or heading.
        if (!$block->continuesParagraph) {
            $this->structure = $this->paragraph;
        }
    }

    private function applyMargins(bool $leading = true): int
    {
        if ($leading) {
            $this->leadingMargin ??= $this->pendingTop;
        }
        $this->cursor += $this->pendingMargin;
        $this->pendingMargin = $this->pendingTop = 0;

        return $this->cursor;
    }

    private function block(Block $block, ?BlockBox $parent): Generator
    {
        // Even an empty first row of a block can trigger a page break before the inline title.
        if ($this->pendingInline !== []) {
            array_push($this->pendingStrings, ...$this->pendingInline);
            $this->pendingInline = [];
        }
        $hasPendingTitle = $this->pendingHidden !== [];
        $firstRow = $this->rowCount;
        if ($block->stringSource !== null) {
            $this->pendingStrings[] = new BlockStrings($block->stringSource, ++$this->stringOrder);
            ++$this->stringDepth;
        }
        $reservesSpace = $block->minimumHeight > 0 || $block->topInset > 0 || $block->bottomInset > 0;
        $incoming = $reservesSpace ? $this->takeBreak() : $this->pendingBefore;
        $outside = $this->beforeFlowRoot;
        $after = $this->pendingAfter;
        if ($block->flowRoot && $after !== PageBreak::Auto) {
            $this->beforeFlowRoot = $outside->combine($after);
            $this->pendingAfter = PageBreak::Auto;
        }
        $this->pendingBefore = $incoming->combine($block->breakBefore);
        $afterBreak = $this->pendingBreak() === PageBreak::Forced;
        $outerTop = $this->pendingTop;
        $outerLeading = $this->leadingMargin;
        $this->pendingTop = max($outerTop, $block->marginTop);
        $this->pendingMargin = max($this->pendingMargin, $block->marginTop);
        $breaker = ($parent->breaker ?? $this->breaker)->withAlignment($block->alignment);
        $box = new BlockBox($block, $parent, $breaker, $this->flow->language);
        // A nested item and its parent can share their first line.
        if ($block->marker !== null) {
            // A marker stays with its list item when the first line is rendered by a child with a tighter clip.
            $owner = $block->paints ? $box : ($this->boxes === [] ? null : $this->boxes[array_key_last($this->boxes)]);
            $this->pendingMarkers[spl_object_id($box)] = [$box, $owner];
        }
        $children = $this->contents($block->children, $box, $block->pageName);
        if (!$reservesSpace && !$block->paints && !$block->flowRoot && $block->height === null
            && $block->maximumHeight === null && $block->breakInside === PageBreak::Auto) {
            yield from $children;
        } else {
            yield from $this->blockRows($block, $children, $box);
        }
        if ($block->stringSource !== null) {
            --$this->stringDepth;
            if ($firstRow === $this->rowCount) {
                $this->pendingStrings[] = BlockStrings::end();
            } else {
                $this->previousRow->stringsAfter[] = BlockStrings::end();
            }
        }
        // A hidden title stays on its original sheet even if an empty block moves to the next row.
        if (!$hasPendingTitle && $this->previousRow !== null) {
            $this->attachHiddenTitles($this->previousRow);
        }
        $this->pendingMargin = max($this->pendingMargin, $block->marginBottom);
        if ($firstRow === $this->rowCount) {
            $this->pendingTop = $outerTop;
            $this->leadingMargin = $outerLeading;
            if ($block->flowRoot && $after !== PageBreak::Auto) {
                $this->beforeFlowRoot = $outside;
                $this->pendingAfter = $after->combine($this->pendingAfter);
            }
        }
        if ($firstRow === $this->rowCount && $box->constraint->needsMeasurement()) {
            if ($this->rowCount === 0) {
                $error = $box->measure($this->paper);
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

    private function attachHiddenTitles(Row $row): void
    {
        foreach ($this->pendingHidden as $index) {
            $row->stringsAfter[] = $this->pendingStrings[$index];
            unset($this->pendingStrings[$index]);
        }
        $this->pendingHidden = [];
    }

    private function blockRows(Block $block, iterable $children, BlockBox $box): Generator
    {
        $first = $this->measuringCover ? max(0, $this->rowCount - $this->resumeAfter) : null;
        // The first child's margin can shift the parent's top edge unless a border, padding or a new formatting context separates them.
        $start = $block->topInset > 0 || $block->flowRoot ? $this->applyMargins() : null;
        $this->cursor += $block->topInset;
        $minimumBottom = $this->cursor + $block->minimumHeight;
        $maximum = $block->height === null ? $block->maximumHeight : null;
        $keepBox = $block->paints || $block->isRule;
        if ($keepBox) {
            $this->boxes[] = $box;
        }

        $started = false;
        $spanning = false;
        $minimum = $block->height === null && $block->minimumHeight > 0 ? ++$this->minimumId : null;
        $gaps = 0;
        $beforeBreak = null;
        $last = null;
        foreach ($children as $row) {
            if ($row === PageBreak::Forced) {
                if ($last !== null) {
                    if ($block->height !== null) {
                        throw new InvalidArgumentException(HeightLimits::FIXED);
                    }
                    if ($this->spanningMinimums !== null && $block->minimumHeight > 0) {
                        $this->spanningMinimums[] = [$first, $minimumBottom - $last->bottom];
                    }
                    if ($this->measuringSections && !$spanning && $block->minimumHeight > 0) {
                        // A block's remaining minimum height depends on how its text wrapped before the forced break.
                        $this->openedMinimums[] = max(0, $minimumBottom - $last->bottom);
                        $spanning = true;
                    }
                    // The block's bottom border belongs on its last row, even across a forced break.
                    $beforeBreak = $last->bottom;
                    if ($this->openingGroupOnly && $maximum !== null) {
                        $last->continuesHeightLimit = true;
                    }
                    yield $last;
                    $last = null;
                }
                yield $row;
                continue;
            }
            if ($beforeBreak !== null) {
                $minimumBottom += $row->top - $row->leadingMargin - $beforeBreak;
                $beforeBreak = null;
            }
            if (!$started) {
                $started = true;
                $start ??= $row->top;
                $box->top = $row->top = $start;
                $minimumBottom = $start + $block->topInset + $block->minimumHeight;
                if ($maximum !== null) {
                    $this->heightLimits->open($row, $start + $block->topInset + $maximum);
                }
                if ($block->reservedHeight > 0) {
                    $row->minimumBottom = max($row->minimumBottom, $start + $block->reservedHeight);
                }
            } elseif ($last !== null) {
                if ($minimum !== null && $last->bottom - $gaps < $minimumBottom && $row->top > $last->bottom) {
                    $gap = $row->top - $last->bottom;
                    if ($row->afterCover) {
                        // Rewrapping starts after an automatic break, so the discarded gap cannot count toward the minimum height.
                        $minimumBottom += $gap;
                    } else {
                        $row->marginGaps[$minimum] = $gap;
                        $gaps += $gap;
                    }
                }
                if ($block->height !== null) {
                    $row->canBreakBefore = false;
                }
                // A height error for the whole block may appear only on the last row.
                if ($this->openingGroupOnly && ($block->height !== null || $maximum !== null)) {
                    $last->continuesHeightLimit = true;
                }
                if ($block->breakInside === PageBreak::Avoid) {
                    ++$row->avoidInsideDepth;
                }
                yield $last;
            }
            if ($block->height !== null && $row->bottom > $minimumBottom) {
                $row->error ??= HeightLimits::FIXED;
            }
            $last = $row;
        }

        if (!$started) {
            if ($start === null && ($block->minimumHeight > 0 || $block->bottomInset > 0)) {
                $start = $this->applyMargins();
            }
            $box->top = $start ??= $this->cursor;
            $minimumBottom = $start + $block->topInset + $block->minimumHeight;
        }
        if ($block->flowRoot || $block->bottomInset > 0 || ($block->height !== null && ($started || $block->topInset > 0))) {
            $this->applyMargins(leading: false);
            if ($block->height !== null && $this->cursor > $minimumBottom) {
                if ($last === null) {
                    throw new InvalidArgumentException(HeightLimits::FIXED);
                }
                $last->error ??= HeightLimits::FIXED;
            }
        }

        if ($gaps > 0 && $last !== null) {
            $last->closeMinimum($minimum, max(0, $this->cursor - $minimumBottom), count($this->boxes));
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
        $this->cursor += $block->bottomInset;
        if ($last === null && $this->cursor > $start) {
            $before = $this->pendingBefore->combine($this->beforeFlowRoot);
            yield from $this->selectPage($block->pageName, $before);
            $error = $box->measure($this->paper);
            $last = new Row($start, $this->cursor, $this->paper, $this->pageName, $before,
                $this->boxes, error: $error);
            $this->pendingBefore = $this->beforeFlowRoot = PageBreak::Auto;
            $this->advance($last);
            if ($maximum !== null) {
                $this->heightLimits->open($last, $start + $block->topInset + $maximum);
            }
        }
        if ($keepBox) {
            $box->bottom = $this->cursor;
            array_pop($this->boxes);
        }
        if ($last !== null) {
            if ($maximum !== null) {
                $this->heightLimits->close($last, $this->cursor - $block->bottomInset);
            }
            $last->bottom = $this->cursor;
            yield $last;
        }
    }

    private function lines(
        InlineText $inline,
        ?BlockBox $parent,
        bool $keepEmpty,
        string $name,
        bool $firstInBlock,
        bool $markerLine = false,
        bool $continuation = false,
    ): Generator {
        if (!$continuation) {
            $inline->trimEnd();
        }
        if ($inline->text === '' && !$keepEmpty && !$markerLine && !($firstInBlock && $parent?->insideMarker !== null)) {
            return;
        }
        yield from $this->selectPage($name, $this->pendingBreak());
        if ($this->skippingSection) {
            // One row keeps the enclosing blocks open across the forced break.
            yield $this->line('', 0, false, null, $parent);
            return;
        }

        yield from $this->wrapLines($inline, $parent, $keepEmpty, $name, $firstInBlock, $continuation);
    }

    private function wrapLines(
        InlineText $inline,
        ?BlockBox $parent,
        bool $keepEmpty,
        string $name,
        bool $firstInBlock,
        bool $continuation,
    ): Generator {
        $text = $inline->text;
        $inside = $firstInBlock ? $parent?->insideMarker : null;
        $paper = $this->paper;
        $error = $parent?->measure($paper);
        $left = $parent->contentLeft ?? $paper->printableLeftPx;
        $width = $parent->contentWidth ?? $paper->printableWidthPx;
        $alignment = $parent->alignment ?? $this->flow->rootAlignment;
        $breaker = $parent->breaker ?? $this->breaker;
        // A negative indent can move text left of the block up to the printable edge.
        $constraint = $this->sheetIndex === 0 && !$alignment->indent?->mayBeNegative ? $parent?->constraint : null;
        $offset = 0;
        $spaceModes = $inline->spaceModes();
        $preservesSpaces = $spaceModes !== [] || str_contains($text, InlineText::NO_BREAK_SPACE);
        try {
            $firstIndent = $restIndent = 0;
            if ($alignment->indent !== null && ($text !== '' || $inside !== null)) {
                [$firstIndent, $restIndent] = $alignment->indent->offsets($width, $firstInBlock, $continuation);
            }
            $breaks = $alignment->anywhere && $inside === null ? [] : $inline->breaks;
            $breaker = $breaker->withFonts($inline->fonts(), $alignment, $breaks);
            $wrapModes = $inline->wrapModes();
            $markerAdvance = 0;
            $breakAfterMarker = false;
            if ($inside !== null) {
                $markerAdvance = $parent->insideAdvance($width - $firstIndent);
                $mode = $parent->wrapping;
                if ($mode !== WrapMode::NoWrap && ($inside->spaceAfter || !$inside->content instanceof TextRun
                    || $alignment->anywhere || $mode->breaksBetween(substr($inside->content->text, -1), $text[0] ?? ''))) {
                    $breaks[0] = true;
                }
                $breakAfterMarker = isset($breaks[0]) || $mode->allowsEmergencyBreak();
            }
            $lines = $breaker->wrap($text, $width - $restIndent, $keepEmpty, $width - $firstIndent,
                $breaks, $wrapModes, $spaceModes, $firstIndent, $restIndent, $markerAdvance, $breakAfterMarker);
            foreach ($lines as $index => $result) {
                $indent = $index === 0 ? $firstIndent : $restIndent;
                $advance = $index === 0 ? $markerAdvance : 0;
                $lineStart = $offset;
                $hyphen = $result->hyphen;
                $hyphenLength = strlen($hyphen?->hyphen() ?? '');
                $sourceLength = strlen($result->text) - $hyphenLength;
                $source = $inline->originalFor($offset, substr($result->text, 0, $sourceLength));
                $offset += $sourceLength + ($result->spaceAfter ? 1 : 0);
                $wraps = $offset < strlen($text);
                $styles = $result->text === '' && $wraps ? null : $inline->takeStyles($lineStart, $sourceLength, $hyphen);
                $free = $width - $indent - $advance / 1000 - $result->widthPx;
                [$shift, $word, $letter] = $alignment->offsets($result->alignedText(), $free, $wraps);
                $position = $left + $indent + $shift;
                $lineError = $position < $paper->printableLeftPx
                    ? 'With this value of text-indent, the text extends beyond the printable area.' : null;
                if ($source !== null && $hyphen !== null) {
                    $source .= $hyphen->hyphen();
                }
                $row = $this->line($result->printable(), $position, $result->spaceAfter,
                    $error ?? $lineError, $parent, $constraint, $result->spacing($breaker, $word, $letter, $styles),
                    $source === null ? null : $result->printable($source), $styles,
                    $this->stringDepth > 0 && str_contains($result->text, InlineText::NO_BREAK_SPACE)
                        ? ($source ?? $result->text) : null, $firstInBlock, $inline->labelFor($wraps, $keepEmpty),
                    hyphenLength: $hyphenLength);
                $firstInBlock = false;
                $inline->placeStrings($row, $lineStart, $offset, !$wraps);
                $row->breaker = $breaker;
                $row->softWrapAfter = $wraps;
                $row->markerAdvance = $advance;
                $row->differentFirstWidth = $advance > 0 || $indent !== $restIndent;
                $row->variableHeight = $inline->variableHeight;
                $row->preservesSpaces = $preservesSpaces;
                $row->canMeasureSuffix = !$row->differentFirstWidth && !$inline->variableHeight && $wrapModes === []
                    && !$row->preservesSpaces && !$inline->hasHyphens && $breaker->canMeasureSuffix();
                if ($this->wrappedText !== null && !$row->softWrapAfter && $result->text !== $text) {
                    // Rows from several paragraphs can be buffered at once.
                    $this->wrappedText[$row] = [$inline, $width - $restIndent];
                }
                yield $row;
                if ($this->skippingSection) {
                    return;
                }
                if ($this->rowCount === $this->resumeAfter && $row->softWrapAfter) {
                    // For each-line, a page break within a wrapped line doesn't count as a forced line break.
                    yield from $this->lines($inline->slice($offset), $parent, $keepEmpty, $name,
                        firstInBlock: false, continuation: true);
                    return;
                }
            }
        } catch (InvalidArgumentException $failure) {
            // A glyph too wide for the cover may fit on the next sheet.
            $remaining = substr($text, $offset);
            $row = $this->line($remaining, $left, $keepEmpty, $error ?? $failure->getMessage(),
                $parent, $constraint, original: $inline->originalFor($offset, $remaining),
                styles: $inline->takeStyles($offset, strlen($remaining)));
            $row->breaker = $breaker;
            $row->preservesSpaces = $preservesSpaces;
            $row->canMeasureSuffix = !$row->preservesSpaces && $breaker->canMeasureSuffix();
            if ($error === null && $this->sheetIndex === 0 && $this->rowCount > 1) {
                $row->retryOnNextPage = $this->secondPageIsWider($name);
            }
            yield $row;
        }
    }

    private function secondPageIsWider(string $name): bool
    {
        try {
            return $this->paperFor($name, 1)->printableWidthPx > $this->paper->printableWidthPx;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    private function line(
        string $text,
        int|float $left,
        bool $spaceAfter,
        ?string $error,
        ?BlockBox $parent,
        ?BlockWidth $constraint = null,
        ?LineSpacing $spacing = null,
        ?string $original = null,
        ?LineStyle $styles = null,
        ?string $stringText = null,
        bool $firstInBlock = false,
        ?LabelText $label = null,
        int $hyphenLength = 0,
    ): Row {
        $top = $this->applyMargins();
        $breaker = $parent->breaker ?? $this->breaker;
        $styles ??= LineStyle::plain($parent->color ?? Color::BLACK, $breaker->base);
        $above = $styles->above;
        $below = $styles->below;
        foreach ($this->pendingMarkers as [$item]) {
            $metrics = $item->markerMetrics();
            $above = max($above, $metrics->above);
            $below = max($below, $metrics->below);
        }
        $this->cursor += $above + $below;
        $line = new TextLine($text, $left, $top + $above, $styles->font->sizePx,
            $this->paragraph, $spaceAfter, $styles->color, $spacing->wordPx ?? 0, $spacing->letterPx ?? 0, $original,
            $parent->role ?? TextRole::P, $parent?->bookmark, $parent?->language,
            $styles->font->face, $above, colorChanges: $styles->colorChanges,
            languageChanges: $styles->languageChanges, fontChanges: $styles->fontChanges,
            decorationChanges: $styles->decorationChanges, sizeChanges: $styles->sizeChanges,
            blockFontSizePx: $breaker->base->sizePx, riseChanges: $styles->riseChanges, group: $parent?->group,
            tabAdjustments: $spacing->tabAdjustments ?? [], wordSpacingChanges: $spacing->wordChanges ?? [],
            letterSpacingChanges: $spacing->letterChanges ?? [],
            stringText: $stringText, firstInBlock: $firstInBlock, label: $label, sourceLine: $this->sourceLine,
            structure: $this->structure, hyphenLength: $hyphenLength);

        $row = new Row($top, $this->cursor, $this->paper, $this->pageName,
            $this->takeBreak(), $this->boxes, $line, $error, $constraint);
        $row->markers = $this->pendingMarkers;
        $this->pendingMarkers = [];

        return $this->advance($row);
    }
}
