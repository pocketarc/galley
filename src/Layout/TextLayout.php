<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Closure;
use Generator;
use InvalidArgumentException;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Css\ComputedFont;
use PocketArc\Galley\Css\NonRepeatingPageSize;
use PocketArc\Galley\Css\PageBreak;
use PocketArc\Galley\Css\TextAlignment;
use PocketArc\Galley\Css\TextSpacing;
use PocketArc\Galley\Html\Block;
use PocketArc\Galley\Html\BreakType;
use PocketArc\Galley\Html\ElementStrings;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Html\TextRole;
use PocketArc\Galley\Html\TextRun;
use PocketArc\Galley\Html\WrapMode;
use PocketArc\Galley\Paper;
use PocketArc\Galley\PdfWriter;
use SplQueue;
use WeakMap;

final class TextLayout
{
    private readonly LineBreaker $breaker;
    private array $breakers = [];

    private int $cursor = 0;
    private int $pendingMargin = 0;
    private int $pendingTop = 0;
    private int $pendingKeptTop = 0;
    private ?int $leadingMargin = null;
    private int $keptMargin = 0;
    private bool $forcedBreak = false;
    private array $percentageMargins = [];
    private array $openingMargins = [];
    private array $pendingOpenings = [];
    private ?string $marginError = null;
    private int $paragraph = 0;
    private int $paragraphLines = 0;
    private int $structure = 0;
    private PageBreak $pendingBefore = PageBreak::Auto;
    private PageBreak $pendingAfter = PageBreak::Auto;
    private array $boxes = [];
    private Paper $paper;
    private string $pageName;
    private int $sheetIndex;
    private int $rowCount = 0;
    private ?Row $previousRow = null;
    private array $pendingStrings = [];
    private array $pendingMarkers = [];
    private array $stringBlocks = [];
    private array $empty = [];
    private array $afterBreak = [];
    private array $forcedSheets = [];
    private array $openingSheets = [];
    private bool $measuringSections = false;
    private bool $skippingSection = false;
    private ?string $sectionError = null;
    private array $openedMinimums = [];
    private array $closedMinimums = [];
    private bool $measuringCover = false;
    private ?WeakMap $wrappedText = null;
    private array $coverMinimums = [];
    private ?array $spanningMinimums = null;
    private ?int $sheetBottom = null;

    private function __construct(
        private readonly Flow $flow,
        private readonly int $resumeAfter = 0,
        private readonly bool $openingOnly = false,
        private readonly bool $wrapPerSheet = false,
        private readonly bool $keepLineBreaks = false,
        private readonly ?string $sizeError = null,
    ) {
        $this->breaker = $this->breakerFor($flow->rootAlignment->font);
        $this->pageName = $flow->firstPageName;
        $this->paper = $this->paperFor($this->pageName, 0);
        $this->sheetIndex = $resumeAfter > 0 ? 1 : 0;
    }

    private function breakerFor(ComputedFont $font): LineBreaker
    {
        return $this->breakers[$font->face->value][$font->sizePx][$font->lineHeightPx]
            ??= new LineBreaker($font->face, $font->sizePx, $font->lineHeightPx);
    }

    public static function pages(Flow $flow): Generator
    {
        foreach (self::sheets($flow) as [, $page]) {
            yield $page;
        }
    }

    public static function sheets(Flow $flow): Generator
    {
        // A forced break can change which side the next section starts on.
        // Once we yield a page, we can't revise its breaks.
        $needsSections = $flow->needsSectionPlan();
        $layout = self::forFlow($flow, $needsSections);
        $sections = !$layout->wrapPerSheet && !$layout->keepLineBreaks && $needsSections ? $layout->planSections() : null;
        // Final page breaks are required to determine which margins disappear and how much space the rewrapped lines use.
        $limits = [];
        $used = 0;
        foreach ($layout->groups($sections) as $rows) {
            if ($rows === null) {
                // An inserted sheet has no page name. Ordinary unnamed pages use the empty string.
                yield [$flow->paperFor(null, $layout->sheetIndex), [], null];
                continue;
            }
            if ($rows !== []) {
                $offset = $used - $rows[0]->top;
                foreach ($rows as $row) {
                    foreach (array_reverse($row->maximumBottoms) as $bottom) {
                        $limits[] = $offset + $bottom;
                    }
                    foreach ($row->contentBottoms as $bottom) {
                        if ($offset + $bottom > array_pop($limits)) {
                            throw new InvalidArgumentException("Content exceeds the block's maximum height.");
                        }
                    }
                }
                $used = $offset + $rows[array_key_last($rows)]->bottom;
            }
            $name = $rows[0]->pageName ?? $flow->firstPageName;
            $paper = $layout->paperFor($name, $layout->sheetIndex);
            yield [$paper, $rows === [] ? $layout->pendingStrings : Paginator::place($rows, $paper), $name];
        }
    }

    private static function forFlow(Flow $flow, bool $needsSections): self
    {
        $positional = $flow->sizeMayVaryByPosition();
        $trial = $positional ? self::tryKeepingLineBreaks($flow) : null;
        if ($trial instanceof self) {
            return $trial;
        }
        $alternating = $needsSections && $flow->mayForceBreakAtAlternatingWidths();
        if (!$positional && !$alternating) {
            return new self($flow);
        }
        // Even if the first three sheets fit an alternating pattern, a later sheet in this flow can change
        // which lines stay on the cover. The first printable width or height that differs from
        // the reference for that page name and side rules out the pattern.
        $probe = new self($flow, wrapPerSheet: true);
        $rewrap = false;
        try {
            foreach ($probe->rows() as $row) {
                if ($row instanceof Row) {
                    if ($row->error !== null) {
                        return new self($flow, sizeError: $trial);
                    }
                    continue;
                }
                // Blank sheets inserted at forced breaks count toward `:nth()`.
                $probe->sheetIndex = $probe->nextSheetIndex($row);
                if ($probe->sheetIndex >= PdfWriter::MAX_PAGES) {
                    break;
                }
                // The section planner accounts for width changes at forced breaks and between sheets 1 and 2.
                // After sheet 2, the printable width at an automatic break depends on the section's page name.
                $checkWidth = $alternating && !$rewrap && $probe->sheetIndex >= 2 && $row === PageBreak::Auto;
                if ($checkWidth || ($positional && $probe->sheetIndex >= 3)) {
                    $next = $flow->paperFor($probe->pageName, $probe->sheetIndex);
                    if ($checkWidth && $next->printableWidthPx !== $probe->paper->printableWidthPx) {
                        $rewrap = true;
                    }
                }
            }
            // A break restriction in a later section can force Galley to use the regular break planner for the whole document.
            if ($rewrap) {
                return new self($flow, wrapPerSheet: true);
            }
        } catch (NonRepeatingPageSize $change) {
            return new self($flow, wrapPerSheet: true, sizeError: $trial ?? $change->getMessage());
        } catch (InvalidArgumentException) {
            // If the probe fails early, the regular break planner must still enforce break restrictions.
        }

        // A tall block may fit after an earlier page break. Use the stable trial's original layout error only if the
        // regular planner fails because the sheet sizes don't repeat.
        return new self($flow, sizeError: $trial);
    }

    private static function tryKeepingLineBreaks(Flow $flow): self|string|null
    {
        // The width after a forced break depends on which sheet holds the preceding row. If the actual sheet
        // positions differ from the first trial's estimates, Galley retries once with the corrected positions. If
        // the rows shift again, Galley rewraps the text on each sheet.
        $openings = [];
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $probe = new self($flow, keepLineBreaks: true);
            $probe->openingSheets = $openings;
            $actual = [];
            $changed = $probe->measureSheetPositions($actual);
            if (array_diff_assoc($actual, $probe->openingSheets) !== []) {
                $openings = $actual;
                continue;
            }
            if (!is_bool($changed)) {
                return $changed;
            }

            // When sheet sizes repeat by side, the regular planner can use upcoming sheet heights to check whether
            // tall blocks fit.
            $layout = new self($flow, keepLineBreaks: $changed || $attempt > 0);
            $layout->openingSheets = $actual;

            return $layout;
        }

        return null;
    }

    private function measureSheetPositions(array &$actual): bool|string|null
    {
        // Check the full layout before emitting any sheets. A height change can shift a later automatic break to a
        // pair of sheets with different printable widths.
        $placed = 0;
        $changed = false;
        try {
            foreach ($this->groups(null) as $rows) {
                if ($this->sheetIndex >= PdfWriter::MAX_PAGES) {
                    break;
                }
                if ($rows === null) {
                    continue;
                }
                if ($rows === []) {
                    return null;
                }
                $end = $placed + count($rows);
                if ($this->openingSheets !== []) {
                    for ($row = $placed + 1; $row <= $end; ++$row) {
                        if (isset($this->openingSheets[$row])) {
                            $actual[$row] = $this->sheetIndex;
                        }
                    }
                }
                $placed = $end;
                if (!$changed && $this->sheetIndex >= 3) {
                    try {
                        $this->flow->paperFor($rows[0]->pageName, $this->sheetIndex);
                    } catch (NonRepeatingPageSize) {
                        $changed = true;
                    }
                }
            }
        } catch (RewrapRequired) {
            return null;
        } catch (InvalidArgumentException $error) {
            return $error->getMessage();
        }

        return $changed;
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
                yield from (new self($this->flow, $rows->key()))->sections($side);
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
        while (($break = $rows->current()) instanceof PageBreak) {
            // A blank page can follow either ending side.
            $start = $break->parity($this->flow->startsLeft) ?? $side;
            $this->sheetIndex = $start === 0 ? 2 : 1;
            $this->openedMinimums = $this->closedMinimums = [];
            $this->sectionError = null;
            yield $this->measureSection($rows, $start);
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
        // With a page name or an explicit starting side, Galley can run the section planner for a single
        // section.
        $wrap = !$this->openingOnly && !$this->wrapPerSheet && ($sections === null || $this->flow->selectsFirstPage())
            ? $this->resumeText(...) : null;
        $groups = Paginator::groups($this->rows(), $nextPaper, $this->keepLineBreaks ? null : $planFrom,
            $resume, $coverProgress, $sections, $this->flow->startsLeft, $wrap);
        foreach ($groups as $rows) {
            yield $rows;
            ++$this->sheetIndex;
        }
    }

    private function resumeText(int $preceding): Generator
    {
        if ($this->sheetIndex !== 1 || $this->forcedSheets !== []) {
            throw new InvalidArgumentException(Paginator::WIDTH_CHANGE);
        }
        // Only the first sheet has been emitted. One replay locates where to resume wrapping the text one sheet at a time.
        $layout = new self($this->flow, $this->resumeAfter + $preceding, wrapPerSheet: true);

        return $layout->groups(null);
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
        $resume = fn (int $cut) => fn (int $moved) => (new self($this->flow, $cut, $openingOnly))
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
        $probe = new self($this->flow, $first);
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
            // Clipping alone or preserved spaces alone can each let a line carry more characters than its width predicts,
            // so the cover page estimator cannot bound line length.
            if ($row->unboundedLineLength) {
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
                } elseif ($row->canMeasureSuffix) {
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
        [$text, $width, $breaks] = $this->wrappedText[$last];
        // Each explicit line break adds a space to the PDF text but no width to the run.
        $start = $rewrapped - strlen($text) - ($last->line->spaceAfter ? 1 : 0);
        $breaker = $last->breaker ?? $this->breaker;
        foreach ($breaker->suffixStarts($text, $width, $breaks) as $offset) {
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
            if ($row instanceof PageBreak) {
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
        if ($this->rowCount > 0 && ($name !== $this->pageName || $before->forcesPage())) {
            if ($this->wrapPerSheet) {
                if ($this->resumeAfter > 0) {
                    throw $this->sizeError();
                }
                // After sheet 3, the printable size at a given position can depend on the incoming page name.
                $this->pageName = $name;
            }
            yield $before->forcesPage() ? $before : PageBreak::Forced;
            $this->forcedBreak = true;
            if ($this->wrapPerSheet) {
                $this->sheetBottom = null;
            } else {
                $this->forcedSheets[] = $this->sheetIndex;
            }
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

    private function sizeError(): InvalidArgumentException
    {
        return new InvalidArgumentException($this->sizeError ?? Paginator::WIDTH_CHANGE);
    }

    private function paperFor(string $name, int $index): Paper
    {
        $perSheet = $this->keepLineBreaks || ($this->wrapPerSheet && $this->resumeAfter === 0);
        try {
            $paper = $this->flow->paperFor($name, $index, $perSheet);
        } catch (NonRepeatingPageSize $change) {
            if ($this->sizeError !== null) {
                throw $this->sizeError();
            }
            throw $change;
        }
        if (!$this->breaker->fitsCharacter($paper->printableWidthPx) || $paper->printableHeightPx < $this->breaker->lineHeight) {
            throw new InvalidArgumentException('The page must be at least one character wide and one line high.');
        }

        return $paper;
    }

    private function rows(): Generator
    {
        // Only the last few lines may violate the widow limit.
        $pending = null;
        $rows = $this->layoutRows();
        while (true) {
            $row = $rows->current();
            if ($row instanceof Row && $row->widows > 1) {
                $pending ??= new SplQueue();
                $pending->enqueue($row);
                if ($pending->count() >= $row->widows) {
                    $line = $pending->dequeue();
                    $line->widowHeight = $row->requiredBottom() - $line->top;
                    yield $line;
                }
            } else {
                while ($pending !== null && !$pending->isEmpty()) {
                    $line = $pending->dequeue();
                    $line->widowHeight = PHP_INT_MAX;
                    yield $line;
                }
                if ($row === null) {
                    return;
                }
                yield $row;
            }
            $rows->next();
        }
    }

    private function layoutRows(): Generator
    {
        $skip = $this->resumeAfter;
        $opening = true;
        foreach ($this->contents($this->flow, null, $this->pageName) as $row) {
            if ($this->openingOnly && $row instanceof PageBreak) {
                return;
            }
            if ($row instanceof Row) {
                // A page break discards part of a collapsed gap, so only the surviving portion contributes to the next row's height.
                $row->top = $opening ? 0 : $row->top - $row->leadingMargin;
                $opening = false;
            }
            if ($skip > 0) {
                --$skip;
            } else {
                yield $row;
            }
        }
        // The final string assignment can affect the page header even if no row follows it.
        if ($this->pendingStrings !== [] && $this->previousRow !== null) {
            array_push($this->previousRow->stringsAfter, ...$this->pendingStrings);
            $this->pendingStrings = [];
        }
        $this->resolveOpeningMargins();
        $this->resolveMargins($this->percentageMargins, false);
        $error = $this->marginError ?? $this->measureEmpty($this->empty, $this->paper)
            ?? $this->measureEmpty($this->afterBreak, $this->paper);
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
        $row->stringsBefore = $this->pendingStrings;
        $this->pendingStrings = [];
        $row->error ??= $this->marginError;
        $this->marginError = null;
        $row->leadingMargin = $this->forcedBreak ? ($this->leadingMargin ?? 0) : $this->keptMargin;
        $this->forcedBreak = false;
        $this->leadingMargin = null;
        $this->keptMargin = 0;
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
        $firstInBlock = true;
        $color = $parent->color ?? Color::BLACK;
        $language = $parent->language->tag ?? $this->flow->language;
        $base = ($parent->breaker ?? $this->breaker)->base;
        $inline = new InlineText($color, $language, $base);
        $margins = $this->wrapPerSheet
            ? $parent?->watchTrailingMargins($this->breakerFor(...), $this->blockPaper(...)) : null;
        $index = -1;
        foreach ($flow as $part) {
            ++$index;
            if (is_string($part) || $part instanceof TextRun || $part instanceof InlineBox) {
                $inline->append($part);
                continue;
            }
            if ($part instanceof ElementStrings) {
                if ($inline->text !== '') {
                    // A hidden block can change the running title without interrupting the surrounding text.
                    $inline->addStrings($part);
                } elseif ($part->inline || $this->rowCount === $start || $this->pendingStrings !== []
                    || $this->pendingAfter->forcesPage() || $this->pendingBefore->forcesPage()) {
                    // Applying a hidden heading's title before paginating the section's first row can put the title on the previous page.
                    $this->pendingStrings[] = $part;
                } else {
                    $this->previousRow->stringsAfter[] = $part;
                }
                continue;
            }
            if ($part === BreakType::Opportunity) {
                $inline->opportunity($firstInBlock && $parent?->insideMarker !== null);
                continue;
            }

            if ($margins !== null) {
                // A following block's margin can still apply to the line that ends at the final line break.
                $margins->from = $part === BreakType::Line ? $index + 1 : $index;
            }
            yield from $this->lines($inline, $parent, $part === BreakType::Line, $name, $firstInBlock,
                endsBlock: $margins !== null);
            $firstInBlock = false;
            $inline = new InlineText($color, $language, $base);

            if ($part instanceof Block) {
                if ($margins !== null) {
                    // Only later siblings contribute to the trailing margins of this block's last row.
                    $margins->from = $index + 1;
                }
                $this->blockBoundary($part);
                yield from $this->block($part, $parent, $margins !== null);
                // An empty child has no row of its own, so its width depends on the sheet its parent places it on.
                if ($this->rowCount > $start && $this->empty !== []) {
                    $this->previousRow->error ??= $this->measureEmpty($this->empty, $this->previousRow->paper);
                    $this->empty = [];
                }
                $this->blockBoundary($part);
            }
        }

        if ($margins !== null) {
            $parent->trailingMargins = null;
        }
        yield from $this->lines($inline, $parent, false, $name, $firstInBlock, endsBlock: true);
        if ($this->pendingMarkers !== [] && $parent !== null && isset($this->pendingMarkers[spl_object_id($parent)])) {
            yield from $this->lines(new InlineText($color, $language, $base), $parent, true, $name, $firstInBlock,
                endsBlock: true);
        }
        if ($this->rowCount > $start && $this->afterBreak !== []) {
            $this->previousRow->error ??= $this->measureEmpty($this->afterBreak, $this->previousRow->paper);
            $this->afterBreak = [];
        }
    }

    private function blockBoundary(Block $block): void
    {
        ++$this->paragraph;
        $this->paragraphLines = 0;
        // A span can start a new block while remaining in the same PDF paragraph or heading.
        if (!$block->continuesParagraph) {
            $this->structure = $this->paragraph;
        }
    }

    private function nextSheetIndex(PageBreak $before): int
    {
        // If the first trial measures an empty block before placing the preceding row, it can use the wrong sheet
        // width after a forced break before the block. At the new width, padding or an inner margin can give the
        // block a row of its own.
        $index = $this->sheetIndex;
        if ($this->keepLineBreaks) {
            $index = $this->openingSheets[$this->rowCount] ??= $index;
        }
        $blank = $before->parity($this->flow->startsLeft) === $index % 2;

        return $index + ($blank ? 2 : 1);
    }

    private function openingPaper(string $name, PageBreak $before): Paper
    {
        if ($this->resumeAfter > 0 && $this->rowCount === $this->resumeAfter) {
            return $this->flow->paperFor($name, $this->sheetIndex);
        }
        if ($this->rowCount > 0 && ($name !== $this->pageName || $before->forcesPage())) {
            // If the block shrinks to zero height, the next sheet may never be created.
            return $this->flow->paperFor($name, $this->nextSheetIndex($before), perSheet: true);
        }

        return $this->paper;
    }

    private function blockPaper(Block $block, PageBreak &$before): array
    {
        try {
            $name = $block->pageName;
            if ($this->rowCount > 0 && $block->openingPage !== null) {
                [$name, $before] = ($block->openingPage)($before);
            }

            return [$this->openingPaper($name, $before), $name !== $this->pageName];
        } catch (InvalidArgumentException) {
            return [$this->paper, true];
        }
    }

    private function hasInnerMargin(string $name): bool
    {
        if ($this->pendingMargin > 0) {
            return true;
        }
        if ($this->percentageMargins === []) {
            return false;
        }
        try {
            $paper = $this->openingPaper($name, $this->pendingBefore);
            foreach ($this->percentageMargins as [$constraint, $length]) {
                if ($constraint->verticalMargin($length, $paper->printableWidthPx) > 0) {
                    return true;
                }
            }
        } catch (InvalidArgumentException) {
            return true;
        }

        return false;
    }

    private function resolveMargins(array $margins, bool $leading): int
    {
        $gap = 0;
        foreach ($margins as [$constraint, $length, $marginBreak]) {
            try {
                $pixels = $constraint->verticalMargin($length, $this->paper->printableWidthPx);
            } catch (InvalidArgumentException $error) {
                // A trial layout on the cover can fail even when the same percentage is resolved to a whole
                // number on the next sheet.
                $this->marginError ??= $error->getMessage();
                continue;
            }
            if ($leading && $marginBreak === 'discard' && $this->rowCount === 0) {
                continue;
            }
            $gap = max($gap, $pixels);
            if ($leading && ($marginBreak === 'auto' || $marginBreak === 'keep')) {
                $this->leadingMargin = max($this->leadingMargin ?? 0, $pixels);
                if ($marginBreak === 'keep') {
                    $this->keptMargin = max($this->keptMargin, $pixels);
                }
            }
        }

        return $gap;
    }

    // The sheet is selected by the first row. An enclosing block can start before that row. The block's top
    // edge may move after the printable width is known.
    private function resolveOpeningMargins(): void
    {
        $shift = 0;
        foreach ($this->openingMargins as [$box, $fixed, $margins, $leading]) {
            $shift += max(0, $this->resolveMargins($margins, $leading) - $fixed);
            $box->top += $shift;
            if ($box->variablePadding) {
                $prior = $box->topInset;
                $box->measurePadding($this->paper);
                $shift += $box->topInset - $prior;
            }
        }
        $this->cursor += $shift;
        $this->openingMargins = [];
    }

    private function applyMargins(bool $leading = true, ?BlockBox $opening = null): int
    {
        $first = $leading && $this->leadingMargin === null;
        if ($first) {
            $this->leadingMargin = $this->pendingTop;
            $this->keptMargin = $this->pendingKeptTop;
        }
        if ($opening !== null && ($opening->variablePadding
            || $this->percentageMargins !== [] || $this->openingMargins !== [])) {
            $this->openingMargins[] = [$opening, $this->pendingMargin, $this->percentageMargins, $first];
        } elseif ($this->percentageMargins !== []) {
            $this->pendingMargin = max($this->pendingMargin, $this->resolveMargins($this->percentageMargins, $first));
        }
        $this->cursor += $this->pendingMargin;
        $this->pendingMargin = $this->pendingTop = $this->pendingKeptTop = 0;
        $this->percentageMargins = [];

        return $this->cursor;
    }

    private function block(Block $block, ?BlockBox $parent, bool $checkParentEdge): Generator
    {
        if ($this->wrapPerSheet && ($block->breakBefore === PageBreak::Avoid
            || $block->breakAfter === PageBreak::Avoid || $block->breakInside === PageBreak::Avoid)) {
            throw $this->sizeError();
        }
        $breaker = $this->breakerFor($block->alignment->font);
        $box = new BlockBox($block, $parent, $breaker, $checkParentEdge);
        // An empty block can occupy its own sheet. For a block with children, top padding uses the width of
        // the sheet containing the first row.
        if ($box->variablePadding) {
            $before = $this->pendingBefore->combine($this->pendingAfter)->combine($block->breakBefore);
            [$opening] = $this->blockPaper($block, $before);
            $box->measurePadding($opening);
        }
        $reservesSpace = $box->reservesSpace();
        $incoming = $reservesSpace || $block->flowRoot || $block->breakBefore->specifiesSide()
            ? $this->takeBreak() : $this->pendingBefore;
        $this->pendingBefore = $incoming->combine($block->breakBefore);
        $afterBreak = $this->pendingBefore->forcesPage() || $this->pendingAfter->forcesPage();
        $start = $this->rowCount;
        $outerTop = $this->pendingTop;
        $outerKeptTop = $this->pendingKeptTop;
        $top = null;
        if (is_int($block->marginTop)) {
            if ($block->marginBreak !== 'discard') {
                $this->pendingTop = max($outerTop, $block->marginTop);
                if ($block->marginBreak === 'keep') {
                    $this->pendingKeptTop = max($outerKeptTop, $block->marginTop);
                }
            }
            if ($start > 0 || $this->leadingMargin !== null || $block->marginBreak !== 'discard') {
                $this->pendingMargin = max($this->pendingMargin, $block->marginTop);
            }
        } else {
            $this->percentageMargins[] = [$box->constraint, $block->marginTop, $block->marginBreak];
            $top = array_key_last($this->percentageMargins);
        }
        $capture = false;
        if ($block->target !== null || ($block->strings !== [] && $this->flow->needsPageNumbers())) {
            // The paragraph number assigned when Galley enters the block stays the same when it rewraps text after the cover.
            $strings = new BlockStrings($this->paragraph, $block->strings, $block->target);
            // The first row may fall on the next sheet, whether it comes from the block or its first non-empty child.
            $this->pendingStrings[] = $strings;
            $capture = $strings->needsText || $strings->needsInitial;
            if ($capture) {
                $this->stringBlocks[] = $strings->id;
            }
        }
        // A list item's first line can fall inside a child block and double as the first line of a nested item.
        if ($block->marker !== null) {
            // A marker stays with its list item when the first line is rendered by a child with a tighter clip.
            $owner = $block->paints ? $box : ($this->boxes === [] ? null : $this->boxes[array_key_last($this->boxes)]);
            $this->pendingMarkers[spl_object_id($box)] = [$box, $this->breakerFor($block->marker->font), $owner];
        }
        if ($block->flowRoot && !$reservesSpace) {
            $outerMargins = [$this->cursor, $this->pendingMargin, $this->percentageMargins,
                $this->leadingMargin, $this->keptMargin, count($this->openingMargins)];
        }
        $children = $this->contents($box->children(), $box, $block->pageName);
        if (!$reservesSpace && !$box->variablePadding && !$block->paints && !$block->flowRoot && $block->height === null
            && $block->maximumHeight === null && $block->breakInside === PageBreak::Auto) {
            yield from $children;
        } else {
            yield from $this->blockRows($block, $children, $box);
        }
        if ($capture) {
            array_pop($this->stringBlocks);
        }
        if ($start === $this->rowCount) {
            // An empty sibling's top margin cannot cross a page break, so it enlarges only the gap on the current page.
            if (isset($outerMargins)) {
                [$this->cursor, $this->pendingMargin, $this->percentageMargins,
                    $this->leadingMargin, $this->keptMargin, $openings] = $outerMargins;
                unset($outerMargins);
                while (count($this->openingMargins) > $openings) {
                    array_pop($this->openingMargins);
                }
            }
            $this->pendingTop = $outerTop;
            $this->pendingKeptTop = $outerKeptTop;
            if ($top !== null && isset($this->percentageMargins[$top]) && $block->marginBreak !== 'discard') {
                $this->percentageMargins[$top][2] = null;
            }
        }
        if (is_int($block->marginBottom)) {
            $this->pendingMargin = max($this->pendingMargin, $block->marginBottom);
        } elseif ($start === $this->rowCount) {
            $this->percentageMargins[] = [$box->constraint, $block->marginBottom, null];
        } else {
            try {
                $bottom = $box->bottomMargin($this->paper);
                $this->pendingMargin = max($this->pendingMargin, $bottom);
            } catch (InvalidArgumentException $error) {
                $this->previousRow->error ??= $error->getMessage();
            }
        }
        if ($start === $this->rowCount && $box->constraint->needsMeasurement()) {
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
        $this->pendingAfter = $start === $this->rowCount
            ? $this->pendingAfter->combine($block->breakAfter)
            : $block->breakAfter->combine($this->pendingAfter);
    }

    private function containedRows(Block $block, iterable $children, BlockBox $box): Generator
    {
        // A forced break can separate a block's edge from its first or last child even without a border or padding.
        $start = $this->rowCount;
        if ($block->separateOpening) {
            yield from $this->containmentEdge($block, $box, opening: true);
        }
        yield from $children;
        if ($this->rowCount > $start && ($this->pendingBefore->forcesPage() || $this->pendingAfter->forcesPage())) {
            yield from $this->containmentEdge($block, $box, opening: false);
        }
    }

    private function containmentEdge(Block $block, BlockBox $box, bool $opening): Generator
    {
        $before = $this->takeBreak();
        yield from $this->selectPage($block->pageName, $before);
        if ($opening) {
            if ($this->sheetBottom !== null && $this->beforeRow()->cursor > $this->sheetBottom) {
                yield from $this->nextTextSheet();
            }
            $this->startRow($box);
        } elseif ($this->wrapPerSheet) {
            // The last child's margin stays inside the container even when the closing edge is at the top of a new sheet.
            $this->sheetBottom = $this->cursor + $this->paper->printableHeightPx;
        }
        $error = $box->measure($this->paper);
        yield $this->advance(new Row($this->cursor, $this->cursor, $this->paper, $this->pageName, $before,
            $this->boxes, error: $error));
    }

    private function blockRows(Block $block, iterable $children, BlockBox $box): Generator
    {
        $first = $this->measuringCover ? max(0, $this->rowCount - $this->resumeAfter) : null;
        // A first child's margin can move the parent's top edge until a border, padding, or new formatting context separates them.
        $deferred = $this->wrapPerSheet && $this->rowCount >= $this->resumeAfter
            && ($box->variablePadding || $box->topInset > 0 || $block->flowRoot);
        if ($deferred) {
            // If percentage top padding resolves to zero on the next sheet, the parent's and first child's top margins
            // can collapse unless a top border or another barrier separates them.
            $this->pendingOpenings[] = [$box, $block->flowRoot, $this->takeMargins()];
        } elseif ($box->topInset > 0 || $block->flowRoot) {
            $box->top = $this->applyMargins(opening: $box);
            $this->cursor += $box->topInset;
        }
        $minimumBottom = $this->cursor + $box->minimumHeight;
        $maximum = null;
        if ($block->paints) {
            $this->boxes[] = $box;
        }

        $started = false;
        $spanning = false;
        $beforeBreak = null;
        $last = null;
        if ($block->containsLayout) {
            $children = $this->containedRows($block, $children, $box);
        }
        foreach ($children as $row) {
            if ($row instanceof PageBreak) {
                if ($last !== null) {
                    if ($block->height !== null) {
                        throw new InvalidArgumentException("The content exceeds the block's fixed height.");
                    }
                    if ($this->spanningMinimums !== null && $box->minimumHeight > 0) {
                        $this->spanningMinimums[] = [$first, $minimumBottom - $last->bottom];
                    }
                    if ($this->measuringSections && !$spanning && $box->minimumHeight > 0) {
                        // A block's remaining minimum height depends on how its text wrapped before the forced break.
                        $this->openedMinimums[] = max(0, $minimumBottom - $last->bottom);
                        $spanning = true;
                    }
                    // The block's bottom border belongs on its last row, even across a forced break.
                    $beforeBreak = $last->bottom;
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
                // A height limit on a block with text or child rows may require an earlier page break.
                if ($this->wrapPerSheet
                    && ($block->height !== null || $block->minimumHeight > 0 || $block->intrinsicHeight > 0)) {
                    throw $this->sizeError();
                }
                $started = true;
                $row->error ??= $box->topError;
                $maximum = $block->height === null ? $box->maximumHeight : null;
                $start = $box->top ?? $row->top;
                $box->top = $row->top = $start;
                $minimumBottom = $start + $box->topInset + $box->minimumHeight;
                if ($maximum !== null) {
                    $row->maximumBottoms[] = $start + $box->topInset + $maximum;
                }
                if ($box->reservedHeight > 0) {
                    $row->minimumBottom = max($row->minimumBottom, $start + $box->reservedHeight);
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

        $selected = false;
        if (!$started) {
            // A new sheet can be started by an empty block with a height, border, or padding, even when it has
            // no text.
            if ($box->reservesSpace()
                || ($block->flowRoot && $this->hasInnerMargin($block->pageName))) {
                yield from $this->selectPage($block->pageName, $this->pendingBefore);
                $selected = true;
                if ($this->sheetBottom !== null && ($this->cursor >= $this->sheetBottom
                    || $this->emptyBottom($block, $box) > $this->sheetBottom)) {
                    yield from $this->nextTextSheet();
                }
                $box->top = $this->startRow($box);
            } elseif ($block->flowRoot) {
                $this->percentageMargins = [];
            }
            if ($deferred && !$selected) {
                [, , $margins] = array_pop($this->pendingOpenings);
                if (!$block->flowRoot) {
                    $this->collapseMargins($margins);
                }
            }
            $maximum = $block->height === null ? $box->maximumHeight : null;
            $box->top ??= $this->cursor;
            $minimumBottom = $box->top + $box->topInset + $box->minimumHeight;
            $this->marginError ??= $box->topError;
        } elseif (!is_int($block->paddingBottom)) {
            // The sheet containing the last row may be wider than the sheet containing the first row. Bottom
            // padding uses the containing block's content width on the sheet containing the last row.
            $box->measureBottomPadding($this->paper);
        }
        $this->marginError ??= $box->bottomError;
        if (self::enclosesBottomMargin($block, $box, $started)) {
            $this->applyMargins(leading: false);
            if ($block->height !== null && $this->cursor > $minimumBottom) {
                if ($last === null) {
                    throw new InvalidArgumentException("The content exceeds the block's fixed height.");
                }
                $last->error ??= "The content exceeds the block's fixed height.";
            }
        }

        if ($spanning) {
            $this->closedMinimums[] = [$this->rowCount, $this->cursor];
        } else {
            // The cover break determines how much extra height the last row needs to meet the block's minimum height.
            if ($first !== null && $block->height === null && $box->minimumHeight > 0 && $last !== null
                && $this->rowCount > $this->resumeAfter) {
                $this->coverMinimums[] = [$first, $this->rowCount - $this->resumeAfter - 1, $minimumBottom - $this->cursor];
            }
            $this->cursor = max($this->cursor, $minimumBottom);
        }
        $this->cursor += $box->bottomInset;
        // At the new width, an empty block can shrink to zero height and leave no row to start the sheet.
        if ($selected && $this->wrapPerSheet && $this->cursor === $box->top && $this->marginError === null) {
            throw $this->sizeError();
        }
        // A block can add a margin after the last line without adding a row. The space reserved for that line
        // may exclude the margin.
        if ($this->sheetBottom !== null && $last !== null && $this->cursor > $this->sheetBottom
            && $this->cursor > $last->bottom) {
            throw $this->sizeError();
        }
        if ($last === null && $this->cursor > $box->top) {
            if (!$selected) {
                yield from $this->selectPage($block->pageName, $this->pendingBefore);
                $this->resolveOpeningMargins();
            }
            $error = $box->measure($this->paper);
            $last = new Row($box->top, $this->cursor, $this->paper, $this->pageName, $this->pendingBefore,
                $this->boxes, error: $error);
            $this->pendingBefore = PageBreak::Auto;
            $this->advance($last);
            if ($maximum !== null) {
                $last->maximumBottoms[] = $box->top + $box->topInset + $maximum;
            }
        }
        if ($block->paints) {
            $box->bottom = $this->cursor;
            array_pop($this->boxes);
        }
        if ($last !== null) {
            if ($maximum !== null) {
                $last->contentBottoms[] = $this->cursor - $box->bottomInset;
            }
            $last->error ??= $this->marginError;
            $this->marginError = null;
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
        bool $endsBlock = false,
        int $start = 0,
        bool $continuation = false,
    ): Generator {
        $text = $inline->textFrom($start);
        // An inside marker can occupy the first line alone before text or a child block.
        if ($text === '' && !$keepEmpty && !($firstInBlock && $parent?->insideMarker !== null)) {
            return;
        }
        yield from $this->selectPage($name, $this->pendingBefore->combine($this->pendingAfter));
        if ($this->skippingSection) {
            // One row keeps the enclosing blocks open across the forced break.
            yield $this->line('', 0, false, null, $parent);
            return;
        }

        if ($this->wrapPerSheet) {
            $alignment = $parent->alignment ?? $this->flow->rootAlignment;
            if ($alignment->widows > 1 || $alignment->orphans > 1) {
                throw $this->sizeError();
            }
            // If the line and the gap above it don't fit, the line must wrap at the next sheet's width.
            if ($this->sheetBottom !== null && $this->cursor + $this->gapBeforeLine()
                + $this->lineHeight($parent->breaker ?? $this->breaker) > $this->sheetBottom) {
                yield from $this->nextTextSheet();
            }
        }
        yield from $this->wrapLines($text, $parent, $keepEmpty, $name, $inline, $firstInBlock, $endsBlock, $start,
            $continuation);
    }

    private function lineHeight(LineBreaker $breaker, ?array $styles = null): int
    {
        if ($styles === null && $this->pendingMarkers === []) {
            return $breaker->lineHeight;
        }

        [$above, $below] = $this->lineMetrics($breaker->base, $styles[8] ?? [])->place($styles[7] ?? [], []);

        return $above + $below;
    }

    private function lineMetrics(InlineBox $base, array $struts): LineMetrics
    {
        $metrics = new LineMetrics($base);
        foreach ($this->pendingMarkers as [, $markerBreaker]) {
            $metrics->include($markerBreaker->base);
        }
        foreach ($struts as $strut) {
            $metrics->include($strut);
        }

        return $metrics;
    }

    private function takeMargins(): array
    {
        $margins = [$this->pendingMargin, $this->pendingTop, $this->pendingKeptTop, $this->percentageMargins];
        $this->pendingMargin = $this->pendingTop = $this->pendingKeptTop = 0;
        $this->percentageMargins = [];

        return $margins;
    }

    private function collapseMargins(array $margins): void
    {
        [$fixed, $top, $kept, $percentages] = $margins;
        $this->pendingMargin = max($this->pendingMargin, $fixed);
        $this->pendingTop = max($this->pendingTop, $top);
        $this->pendingKeptTop = max($this->pendingKeptTop, $kept);
        $this->percentageMargins = [...$percentages, ...$this->percentageMargins];
    }

    private function openBlocks(bool $trial = false): ?int
    {
        $outer = null;
        $inner = $this->takeMargins();
        foreach ($this->pendingOpenings as [$box, $flowRoot, $margins]) {
            $this->collapseMargins($margins);
            if (!$trial && $box->variablePadding) {
                $box->measurePadding($this->paper);
            }
            if ($box->topInset > 0 || $flowRoot) {
                $top = $this->applyMargins();
                if (!$trial) {
                    $box->top = $top;
                }
                $outer ??= $top;
                $this->cursor += $box->topInset;
            }
        }
        $this->collapseMargins($inner);
        $this->pendingOpenings = [];

        return $outer;
    }

    private function startRow(?BlockBox $empty = null): int
    {
        $this->resolveOpeningMargins();
        $outer = $this->pendingOpenings === [] ? null : $this->openBlocks();
        $top = $empty->top ?? $this->applyMargins();
        if ($this->wrapPerSheet && $this->sheetBottom === null && $this->rowCount >= $this->resumeAfter) {
            // After a forced break, the first block's top margin reduces the space available for lines unless
            // explicitly discarded.
            $gap = $this->forcedBreak ? ($this->leadingMargin ?? 0) : $this->keptMargin;
            $origin = $this->rowCount === 0 ? 0 : ($outer ?? $top) - $gap;
            $this->sheetBottom = $origin + $this->paper->printableHeightPx;
        }

        return $top;
    }

    private static function enclosesBottomMargin(Block $block, BlockBox $box, bool $started): bool
    {
        // If only the top edge takes up space, the last child's bottom margin can still collapse with
        // the next block's top margin.
        return $block->flowRoot || $box->bottomInset > 0 || ($block->height !== null && ($started || $box->topInset > 0));
    }

    private function emptyBottom(Block $block, BlockBox $box): int
    {
        $probe = $this->beforeRow();
        if ($box->topInset === 0 && !$block->flowRoot) {
            $probe->applyMargins();
        }
        // Enclosed margins can account for part or all of a block's minimum height.
        $minimum = $probe->cursor + $box->minimumHeight;
        // A child's bottom margin can collapse through an empty block's bottom edge and take up space inside an
        // ancestor.
        $bottom = $probe->cursor;
        $withMargin = $probe->applyMargins(leading: false);
        if (self::enclosesBottomMargin($block, $box, false)) {
            $bottom = $withMargin;
        }

        return max($minimum, $bottom) + $box->closingSpace($this->paper, $withMargin - $bottom);
    }

    private function gapBeforeLine(): int
    {
        if ($this->percentageMargins === [] && $this->pendingOpenings === []) {
            return $this->pendingMargin;
        }

        return $this->beforeRow()->applyMargins() - $this->cursor;
    }

    private function beforeRow(): self
    {
        // The same percentage margin can resolve to a fractional pixel on this sheet and a whole number of pixels on
        // the next.
        $probe = clone $this;
        if ($probe->pendingOpenings !== []) {
            $probe->openBlocks(trial: true);
        }

        return $probe;
    }

    private function nextTextSheet(): Generator
    {
        yield PageBreak::Auto;
        $this->paper = $this->paperFor($this->pageName, $this->sheetIndex);
        $this->sheetBottom = null;
    }

    private function indents(TextAlignment $alignment, int $width, bool $firstInBlock, bool $continuation): array
    {
        $root = $this->flow->rootAlignment->font;
        $pixels = $alignment->indent->length->pixels($alignment->indentFont ?? $root, $root, $width, $this->flow->paper);

        return $alignment->indent->offsets($pixels, $firstInBlock, $continuation);
    }

    private function spacing(?TextSpacing $value, int $size): int
    {
        return $value?->pixels($this->flow->rootAlignment->font, $size, $this->flow->paper) ?? 0;
    }

    private function spacingDeltas(TextAlignment $alignment, int $word, int $letter, array $faces, array $breaks): array
    {
        // A zero sum for the block font can differ in a span because the percentage uses the span's font size.
        if (!$alignment->wordSpacing?->hasPercentage && !$alignment->letterSpacing?->hasPercentage) {
            return [];
        }

        $sizes = [];
        foreach ($faces as $face) {
            $sizes[$face->sizePx] = true;
        }
        foreach ($breaks as $break) {
            if ($break instanceof TextRun && $break->box !== null && $break->hyphen() !== '') {
                $sizes[$break->box->sizePx] = true;
            }
        }
        unset($sizes[$alignment->font->sizePx]);
        $deltas = [];
        foreach ($sizes as $size => $_) {
            $deltas[$size] = [
                $this->spacing($alignment->wordSpacing, $size) - $word,
                $this->spacing($alignment->letterSpacing, $size) - $letter,
            ];
        }

        return $deltas;
    }

    private function wrapLines(
        string $text,
        ?BlockBox $parent,
        bool $keepEmpty,
        string $name,
        InlineText $inline,
        bool $firstInBlock,
        bool $endsBlock,
        int $start,
        bool $continuation,
    ): Generator {
        $paper = $this->paper;
        $error = $parent?->measure($paper);
        $left = $parent->contentLeft ?? $paper->printableLeftPx;
        $width = $parent->contentWidth ?? $paper->printableWidthPx;
        $alignment = $parent->alignment ?? $this->flow->rootAlignment;
        $font = $alignment->font;
        // If the calculation can become negative on the next sheet, the current block width cannot bound how many characters fit there.
        $constraint = $this->sheetIndex === 0 && !$alignment->indent?->mayBeNegative ? $parent?->constraint : null;
        $inside = $firstInBlock ? $parent?->insideMarker : null;
        // Each displayed glyph maps to a source byte, including the placeholder for the second letter of an expanded sharp s.
        $offset = 0;
        $spaceModes = $inline->spaceModesFrom($start, strlen($text));
        $leader = $inline->leader;
        if ($leader !== null) {
            $leader[0] -= $start;
        }
        $allowOverflow = $parent->constraint->allowsTextOverflow ?? false;
        $unbounded = $allowOverflow || $leader !== null || $spaceModes !== [] || str_contains($text, InlineText::NO_BREAK_SPACE);
        try {
            $firstIndent = $restIndent = 0;
            if ($alignment->indent !== null && ($text !== '' || $inside !== null)) {
                [$firstIndent, $restIndent] = $this->indents($alignment, $width, $firstInBlock, $continuation);
            }
            $word = $this->spacing($alignment->wordSpacing, $font->sizePx);
            $letter = $this->spacing($alignment->letterSpacing, $font->sizePx);
            $faces = $inline->fontsFrom($start, strlen($text));
            $breaks = $alignment->anywhere && $inside === null ? [] : $inline->breaksFrom($start);
            $deltas = $this->spacingDeltas($alignment, $word, $letter, $faces, $breaks);
            $breaker = $word === 0 && $letter === 0 && !$alignment->anywhere && $faces === [] && $deltas === []
                ? ($parent->breaker ?? $this->breaker)
                : new LineBreaker($font->face, $font->sizePx, $font->lineHeightPx, $word, $letter, $alignment->anywhere,
                    $faces, $deltas);
            $wrapModes = $inline->wrapModesFrom($start, strlen($text));
            $markerAdvance = 0;
            $breakAfterMarker = false;
            if ($inside !== null) {
                $markerAdvance = $parent->insideAdvance($this->breakerFor($inside->font), $width - $firstIndent);
                $mode = $parent->wrapping;
                if ($mode !== WrapMode::NoWrap && (!is_string($inside->content) || str_ends_with($inside->content, ' ')
                    || $alignment->anywhere || $mode->breaksBetween(substr($inside->content, -1), $text[0] ?? ''))) {
                    $breaks[0] = true;
                }
                $breakAfterMarker = isset($breaks[0]) || $mode->allowsEmergencyBreak();
            }
            $lines = $breaker->wrap($text, $width - $restIndent, $keepEmpty, $width - $firstIndent,
                $breaks, $wrapModes, $spaceModes, $firstIndent, $restIndent, $markerAdvance, $breakAfterMarker, $leader,
                $allowOverflow, $alignment->wrapStyle);
            $firstLine = true;
            $positions = null;
            while (true) {
                if ($lines === null) {
                    yield from $this->nextTextSheet();
                    if ($firstLine) {
                        yield from $this->wrapLines($text, $parent, $keepEmpty, $name, $inline, $firstInBlock,
                            $endsBlock, $start, $continuation);
                        return;
                    }
                    $paper = $this->paper;
                    $error = $parent?->measure($paper);
                    $left = $parent->contentLeft ?? $paper->printableLeftPx;
                    $width = $parent->contentWidth ?? $paper->printableWidthPx;
                    if ($alignment->indent !== null) {
                        [, $restIndent] = $this->indents($alignment, $width, false, true);
                    }
                    // A fixed origin for text offsets avoids rescanning all remaining spans when the printable width changes.
                    $positions ??= [array_keys($faces), array_keys($wrapModes), array_keys($spaceModes)];
                    // The leader position and wrap offset are both relative to the start of the run's original text.
                    $lines = $breaker->wrap($text, $width - $restIndent, $keepEmpty, null, $breaks, $wrapModes,
                        $spaceModes, $restIndent, $restIndent, leader: $leader, allowOverflow: $allowOverflow,
                        wrapStyle: $alignment->wrapStyle, offset: $offset, positions: $positions);
                }
                if (!$lines->valid()) {
                    return;
                }
                $result = $lines->current();
                [$line, $spaceAfter, $lineWidth] = $result;
                $tabs = $result[3] ?? [];
                $hung = $result[4] ?? 0;
                $indent = $firstLine ? $firstIndent : $restIndent;
                $advance = $firstLine ? $markerAdvance : 0;
                $lineStart = $start + $offset;
                $source = $inline->original === null ? null : substr($inline->original, $lineStart, strlen($line));
                $next = $offset + strlen($line) + ($spaceAfter ? 1 : 0);
                $wraps = $next < strlen($text);
                $hyphen = $result[5] ?? null;
                $length = strlen($line);
                $bottomInset = 0;
                // If the last line wraps onto several lines on a narrower sheet, reserve space for the bottom
                // padding and border only on the final line.
                if ($this->sheetBottom !== null && $endsBlock && !$wraps && $parent !== null) {
                    $bottomInset = $parent->closingSpace($paper);
                }
                // Each trial must start at the same style positions because different spans may fit at the next width.
                $trial = $this->sheetBottom !== null && ($inline->variableHeight || $hyphen !== null || $bottomInset > 0);
                $candidate = $trial ? clone $inline : $inline;
                $styles = $line === '' && $wraps ? null : $candidate->takeStyles($lineStart, $length, !$wraps, $hyphen);
                if ($trial && $styles !== null && $this->cursor + $this->gapBeforeLine()
                    + $this->lineHeight($breaker, $styles) + $bottomInset > $this->sheetBottom) {
                    $lines = null;
                    continue;
                }
                $inline = $candidate;
                $firstLine = false;
                $suffix = $hyphen?->hyphen() ?? '';
                if ($suffix !== '') {
                    $line .= $suffix;
                    if ($source !== null) {
                        $source .= $suffix;
                    }
                }
                $offset = $next;
                $available = ($width - $indent) * 1000 - $advance;
                $free = $available / 1000 - $lineWidth;
                $ellipsis = $free < 0 && $parent !== null && $styles !== null
                    ? $breaker->ellipsis($line, $source, $styles[7], $tabs, $available, $parent) : null;
                $gaps = [];
                $leaderShift = $leaderBytes = 0;
                if (isset($result[6])) {
                    [$line, $source, $styles, $gaps, $leaderShift, $leaderBytes] =
                        Leader::fill($result[6], $line, $source, $styles);
                    $free = 0;
                }
                // Use ordinary spaces after line breaking so that PDF word spacing applies and readers can copy the text easily.
                if (str_contains($line, InlineText::NO_BREAK_SPACE)) {
                    $line = str_replace(InlineText::NO_BREAK_SPACE, ' ', $line);
                    if ($source !== null) {
                        $source = str_replace(InlineText::NO_BREAK_SPACE, ' ', $source);
                    }
                }
                $aligned = $hung === 0 ? $line : substr($line, 0, -$hung);
                // Overlong lines use the leading edge, including for centered and right-aligned text.
                [$shift, $wordSpacing, $letterSpacing] = $alignment->offsets($aligned, max(0, $free), $wraps);
                if ($tabs !== []) {
                    // PDF word spacing applies to the space used for copying a tab and counts toward the tab stop.
                    foreach ($tabs as $at => $adjustment) {
                        $tabs[$at] = $adjustment / 1000 - $wordSpacing;
                    }
                    $line = str_replace("\t", ' ', $line);
                    if ($source !== null) {
                        $source = str_replace("\t", ' ', $source);
                    }
                }
                if ($word !== 0 && str_contains($line, ' ')) {
                    $wordSpacing += $word;
                }
                if (strlen($line) > 1) {
                    $letterSpacing += $letter;
                }
                $position = $left + $indent + $shift + $leaderShift;
                $lineError = $position < $paper->printableLeftPx
                    ? 'With this value of text-indent, the text extends beyond the printable area.' : null;
                $row = $this->line($line, $position, $spaceAfter, $error ?? $lineError, $parent,
                    $constraint, $wordSpacing, $letterSpacing, $source === $line ? null : $source, $styles, $tabs, strlen($suffix),
                    $deltas, $gaps, $ellipsis);
                $row->leaderBytes = $leaderBytes;
                $inline->placeStrings($row, $lineStart, $lineStart + $length, !$wraps);
                $row->breaker = $breaker;
                $row->softWrapAfter = $wraps;
                $row->unboundedLineLength = $unbounded;
                $row->markerAdvance = $advance;
                // Balancing can move earlier breaks, so wrapped lines cannot be predicted by scanning backward.
                $row->canMeasureSuffix = in_array($alignment->wrapStyle, ['auto', 'stable'], true)
                    && $deltas === [] && $advance === 0 && $indent === $restIndent
                    && !$inline->variableHeight && $wrapModes === [] && !$unbounded && !$inline->hasHyphens;
                if ($this->wrappedText !== null && !$row->softWrapAfter && $line !== $text) {
                    // Rows from several paragraphs can be buffered at once.
                    $this->wrappedText[$row] = [$text, $width - $restIndent, $breaks];
                }
                yield $row;
                if ($this->skippingSection) {
                    return;
                }
                if ($this->rowCount === $this->resumeAfter && $row->softWrapAfter) {
                    // For text-indent: each-line, a soft wrap does not start a new indent, even across a page break.
                    yield from $this->lines($inline, $parent, $keepEmpty, $name, false, $endsBlock, $start + $offset, true);
                    return;
                }
                if (!$row->softWrapAfter || $this->sheetBottom === null
                    || $this->cursor + $font->lineHeightPx <= $this->sheetBottom) {
                    $lines->next();
                    continue;
                }
                $lines = null;
            }
        } catch (InvalidArgumentException $failure) {
            $row = $this->line(substr($text, $offset), $left, $keepEmpty, $error ?? $failure->getMessage(),
                $parent, $constraint);
            $row->unboundedLineLength = $unbounded;
            yield $row;
        }
    }

    private static function spacingChanges(int $firstSize, array $sizes, array $deltas): array
    {
        if ($deltas === []) {
            return [];
        }

        [$word, $letter] = $deltas[$firstSize] ?? [0, 0];
        $changes = isset($deltas[$firstSize]) ? [0 => [$word, $letter]] : [];
        foreach ($sizes as $at => $size) {
            [$nextWord, $nextLetter] = $deltas[$size] ?? [0, 0];
            if ($letter !== $nextLetter) {
                $changes[$at - 1] = [$word, ($letter + $nextLetter) / 2];
            }
            $changes[$at] = [$nextWord, $nextLetter];
            $word = $nextWord;
            $letter = $nextLetter;
        }

        return $changes;
    }

    private function line(
        string $text,
        int|float $left,
        bool $spaceAfter,
        ?string $error,
        ?BlockBox $parent,
        ?BlockWidth $constraint = null,
        float $wordSpacing = 0,
        float $letterSpacing = 0,
        ?string $original = null,
        ?array $styles = null,
        array $tabs = [],
        int $hyphenLength = 0,
        array $deltas = [],
        array $gaps = [],
        ?Ellipsis $ellipsis = null,
    ): Row {
        $top = $this->startRow();
        $breaker = $parent->breaker ?? $this->breaker;
        $base = $breaker->base;
        [$color, $colors, $languages, $font, $faces, $decorations, $sizes, $boxes, $struts, $links] = $styles
            ?? [$parent->color ?? Color::BLACK, [], [], $base, [], [], [], [], [], []];
        $metrics = $this->lineMetrics($base, $struts);
        [$above, $below, $rises, $decorations] = $metrics->place($boxes, $decorations);
        $this->cursor += $above + $below;
        $changes = self::spacingChanges($font->sizePx, $sizes, $deltas);
        if ($changes !== [] && $tabs !== []) {
            $positions = array_keys($changes);
            $index = $letterDelta = 0;
            foreach ($tabs as $offset => $adjustment) {
                while (isset($positions[$index]) && $positions[$index] <= $offset) {
                    $letterDelta = $changes[$positions[$index]][1];
                    ++$index;
                }
                $tabs[$offset] = $adjustment - $letterDelta;
            }
        }
        foreach ($gaps as $at => $extra) {
            $tabs[$at] = ($tabs[$at] ?? 0) + $extra;
        }
        $line = new TextLine($text, $left, $top + $above, $font->sizePx,
            $this->paragraph, $spaceAfter, $color, $wordSpacing, $letterSpacing, $original,
            $parent->role ?? TextRole::P, $parent?->bookmark, $parent?->language,
            $font->face, $above, $colors, $languages, $faces, $decorations, $sizes, $rises, $below, $tabs,
            $this->stringBlocks, structure: $this->structure, hyphenLength: $hyphenLength,
            spacingChanges: $changes, linkChanges: $links, ellipsis: $ellipsis);

        $row = new Row($top, $this->cursor, $this->paper, $this->pageName,
            $this->takeBreak(), $this->boxes, $line, $error, $constraint);
        if ($this->paragraphLines > 0) {
            $alignment = $parent->alignment ?? $this->flow->rootAlignment;
            $row->orphan = $this->paragraphLines < $alignment->orphans;
            if ($alignment->widows > 1) {
                if ($alignment->widows > intdiv(Paper::MAX_DIMENSION_PX, $alignment->font->lineHeightPx)) {
                    $row->widowHeight = PHP_INT_MAX;
                } else {
                    $row->widows = $alignment->widows;
                }
            }
        }
        ++$this->paragraphLines;
        $row->markers = $this->pendingMarkers;
        $this->pendingMarkers = [];

        return $this->advance($row);
    }
}
