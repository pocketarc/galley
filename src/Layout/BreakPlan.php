<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;

final class BreakPlan
{
    public private(set) int $gapHeight = 0;
    private int $offset = 0;
    private int $count = 0;
    private int $tallest = 0;
    private int $tallestStart = 0;
    private int $precedingStart = 0;
    private int $precedingHeight = 0;
    private int $lastGroupStart = 0;
    private RowHeights $heights;
    private readonly BreakPenalties $penalties;
    private array $fits = [];
    private array $previousCuts = [];
    private array $marginGaps = [];
    private array $minimumEnds = [];
    private array $discarded = [];
    private ?self $original = null;
    private int $lastChange = -1;

    public function __construct(
        Generator $rows,
        int $lineHeight,
        private int $side,
        private readonly ?int $endSide,
    ) {
        [$this->heights, $this->penalties] = $this->measure($rows, $lineHeight);
    }

    public static function candidates(Generator $penalties, bool $alternatives): array
    {
        $groups = [];
        foreach ($penalties as $index => $penalty) {
            $groups[$penalty][] = $index;
            if (!$alternatives && $penalty === 0) {
                break;
            }
        }
        ksort($groups);

        return array_merge(...array_values($groups));
    }

    public function advance(int $count): void
    {
        $this->offset += $count;
        $this->discarded = $this->afterBreak($this->discarded, $this->offset);
        $this->side = 1 - $this->side;
    }

    public function canFitPrefix(int $height, int $followingHeight, array $extra): bool
    {
        $extra = array_filter($extra, fn (int $row) => $row < $this->count, ARRAY_FILTER_USE_KEY);

        return $this->canStartAt(0, $height, $followingHeight, $extra, null);
    }

    public function endingSides(int $height, int $followingHeight, array $extra): array
    {
        $plan = $extra === [] ? $this : $this->adjustedPlan(0, max($height, $followingHeight), $extra);
        if ($plan === null) {
            return [];
        }
        foreach ($extra as $row => $space) {
            if ($row >= $this->precedingStart && $row < $this->tallestStart) {
                $plan->precedingHeight += $space;
            }
        }

        $sides = [];
        foreach ([0, 1] as $end) {
            // The final group must fit entirely on the last sheet.
            $endHeight = $end === $this->side ? $height : $followingHeight;
            [, $last] = $plan->heights->breakRange($this->lastGroupStart, $endHeight, 0);
            if ($last < $this->count) {
                continue;
            }
            if ($plan->fits(0, $this->side, $height, $followingHeight, true, $end)) {
                $sides[] = $end;
            }
        }

        return $sides;
    }

    public function choose(
        array $candidates,
        int $boundary,
        int $height,
        int $followingHeight,
        bool $partial = false,
    ): ?int {
        $endSide = $partial ? null : $this->endSide;
        // A fixed-height block may require leaving space unused several sheets earlier.
        foreach ([false, true] as $alternatives) {
            foreach ($candidates as $cut) {
                $start = $this->offset + $cut;
                if (!$this->fits($start, 1 - $this->side, $height, $followingHeight, $alternatives, $endSide)) {
                    continue;
                }
                $fallback ??= $cut;
                // A second break could leave the moved lines alone on the next page.
                $discarded = $this->afterBreak($this->discarded, $start);
                [$first, $last] = $this->heightsFor($discarded)->breakRange($start, $height, $followingHeight);
                $preferred = $this->penalties->preferred($first, $last);
                if ($preferred !== null && $preferred > $this->offset + $boundary) {
                    return $cut;
                }
            }
            if (isset($fallback)) {
                return $fallback;
            }
        }

        return null;
    }

    public function canStartAt(
        int $row,
        int $height,
        int $followingHeight,
        array $extra,
        ?int $endSide,
        int $minimumBreak = 0,
        bool $insideLine = false,
    ): bool {
        $continued = $insideLine && $this->heights->hasMinimumAt($row);
        $adjusted = $continued || $extra !== [];
        if (!$adjusted && $minimumBreak === 0) {
            return $this->fits($row, $this->side, $height, $followingHeight, true, $endSide);
        }
        $plan = $adjusted ? $this->adjustedPlan($row, max($height, $followingHeight), $extra, $continued) : $this;

        return $plan !== null && $plan->search($row, $this->side, $height, $followingHeight, true, $endSide, $minimumBreak);
    }

    private function adjustedPlan(int $start, int $maxHeight, array $extra, bool $continued = false): ?self
    {
        $heights = $this->heights->withExtra($extra, $continued ? $start : null);
        $changedRows = array_keys($extra);
        if ($continued && !isset($extra[$start])) {
            $changedRows[] = $start;
        }
        foreach ($changedRows as $row) {
            if ($row < $start) {
                continue;
            }
            $groupStart = max($start, $this->penalties->before($row + 1));
            [, $last] = $heights->breakRange($groupStart, $maxHeight, 0);
            if ($this->penalties->preferred($row + 1, $last) === null) {
                return null;
            }
        }

        $plan = clone $this;
        $plan->heights = $heights;
        $plan->fits = $plan->previousCuts = [];
        $plan->original = $this;
        $plan->lastChange = max($changedRows);

        return $plan;
    }

    private function cacheFor(int $row): self
    {
        // All rows after the section's last adjusted row share the same offset.
        return $this->original !== null && $row > $this->lastChange ? $this->original : $this;
    }

    private function measure(Generator $rows, int $lineHeight): array
    {
        $heights = $minimums = $starts = $penalties = $gaps = [];
        $bottom = null;
        $previousStart = $previousHeight = 0;
        // Most rows contain one line of text and can start a new page.
        foreach ($rows as $row) {
            $index = $this->count++;
            if (!isset($groupTop)) {
                $groupTop = $row->top;
            } elseif ($row->canBreakBefore) {
                $previousStart = $this->lastGroupStart;
                $previousHeight = $row->top - $groupTop;
                $groupTop = $row->top;
                $this->lastGroupStart = $index;
            }
            $required = $row->requiredBottom() - $groupTop;
            if ($required > $this->tallest) {
                $this->tallest = $required;
                $this->tallestStart = $this->lastGroupStart;
                $this->precedingStart = $previousStart;
                $this->precedingHeight = $previousHeight;
            }
            $height = $row->bottom - $row->top;
            // The gap between rows takes up space only when both rows share a sheet.
            $gap = $row->top - ($bottom ?? $row->top);
            $bottom = $row->bottom;
            if ($gap > 0) {
                $gaps[$index] = $gap;
                $this->gapHeight += $gap;
            }
            if ($row->marginGaps !== []) {
                $this->marginGaps[$index] = $row->marginGaps;
            }
            foreach ($row->minimumEnds as $id => [$surplus]) {
                $this->minimumEnds[$id] = [$index, $surplus];
            }
            if ($height !== $lineHeight || $gap > 0) {
                $heights[$index] = $height;
            }
            if ($row->minimumBottom > $row->bottom) {
                $minimums[$index] = $row->minimumBottom - $row->top;
            }
            // A single break-inside rule can span thousands of lines.
            $penalty = $row->canBreakBefore ? $row->breakPenalty() : PHP_INT_MAX;
            if ($penalty !== ($previous ?? null)) {
                $starts[] = $index;
                $penalties[] = $previous = $penalty;
            }
        }

        return [
            new RowHeights($this->count, $lineHeight, $heights, $minimums, $gaps),
            new BreakPenalties($this->count, $starts, $penalties),
        ];
    }

    private function afterBreak(array $discarded, int $cut): array
    {
        if ($discarded === [] && !isset($this->marginGaps[$cut])) {
            return [];
        }
        $added = 0;
        foreach ($discarded as $id => $gap) {
            [$last, $surplus] = $this->minimumEnds[$id];
            if ($last < $cut) {
                $added = max($added, $gap - $surplus);
                unset($discarded[$id]);
            } else {
                $discarded[$id] -= $added;
            }
        }
        foreach ($this->marginGaps[$cut] ?? [] as $id => $gap) {
            if (isset($this->minimumEnds[$id])) {
                $discarded[$id] = ($discarded[$id] ?? 0) + $gap;
            }
        }
        // Block IDs follow opening order. Count inner blocks first so their extra height contributes to each enclosing block's minimum height.
        krsort($discarded);

        return $discarded;
    }

    private function heightsFor(array $discarded): RowHeights
    {
        $extra = [];
        $added = 0;
        foreach ($discarded as $id => $gap) {
            [$last, $surplus] = $this->minimumEnds[$id];
            $space = $gap - $surplus - $added;
            if ($space > 0) {
                $extra[$last] = ($extra[$last] ?? 0) + $space;
                $added += $space;
            }
        }

        return $extra === [] ? $this->heights : $this->heights->withExtra($extra);
    }

    private function fits(
        int $start,
        int $side,
        int $height,
        int $followingHeight,
        bool $alternatives,
        ?int $endSide,
    ): bool {
        if ($this->marginGaps !== []) {
            return $this->search($start, $side, $height, $followingHeight, $alternatives, $endSide);
        }
        $taller = max($height, $followingHeight);
        $shorter = min($height, $followingHeight);
        // If every indivisible group fits on the shorter sheet, any overflowing group fits intact on the next page.
        if ($endSide === null && $this->tallest <= $shorter) {
            return true;
        }
        $group = $this->tallestStart;
        if ($group >= $start && $this->tallest > $taller) {
            return false;
        }
        // If the groups cannot fit together even on the taller sheet, the second must start on a new sheet.
        if ($start <= $this->precedingStart && $group < $this->lastGroupStart && $this->tallest > $shorter
            && $this->tallest + $this->precedingHeight > $taller) {
            $tallSide = $height > $followingHeight ? $side : 1 - $side;
            if (!$this->search($group, $tallSide, $taller, $shorter, true, $endSide)) {
                return false;
            }
        }

        return $this->search($start, $side, $height, $followingHeight, $alternatives, $endSide);
    }

    private static function mode(bool $alternatives, array $discarded): int|string
    {
        $mode = $alternatives ? 1 : 0;

        return $discarded === [] ? $mode : $mode.serialize($discarded);
    }

    private function search(
        int $start,
        int $side,
        int $height,
        int $followingHeight,
        bool $alternatives,
        ?int $endSide,
        int $minimumBreak = 0,
    ): bool {
        $end = $endSide ?? 2;
        // Even with the same first row on a sheet, each enclosing block can have a different height left to fill.
        $discarded = $this->afterBreak($this->discarded, $start);
        $mode = self::mode($alternatives, $discarded);
        $known = $this->cacheFor($start)->fits[$end][$mode][$side][$start] ?? null;
        if ($known !== null && ($minimumBreak === 0 || !$known)) {
            return $known;
        }
        $heights = [$side => $height, 1 - $side => $followingHeight];
        // A suspended generator per sheet can exhaust memory before the PDF writer checks the page limit.
        $stack = [];
        $current = $side;
        $row = $start;
        [$first, $last] = $this->heightsFor($discarded)->breakRange($start, $height, $followingHeight);
        $first = max($first, $minimumBreak);
        while (true) {
            $next = 1 - $current;
            $fits = false;
            // Once the remaining rows fit on the next sheet, later breaks can't change
            // which side the section ends on. Only the exhaustive search can skip them.
            // The first pass must stop at the first zero-penalty break.
            if ($this->marginGaps === [] && $alternatives && $current === $endSide && $last < $this->count) {
                $limit ??= $this->heights->firstFittingStart($heights[$next]) - 1;
                $last = min($last, $limit);
            }
            $cache = $this->cacheFor($last);
            $previousCut = &$cache->previousCuts[$end][$mode];
            // A shortcut from another trial can skip a newly possible page break at an adjusted row.
            $stop = $cache === $this ? 0 : $this->lastChange;
            while ($last > $stop && isset($previousCut[$next][$last])) {
                $earlier = $previousCut[$next][$last];
                $previousCut[$next][$last] = $previousCut[$next][$earlier] ?? $earlier;
                $last = max($stop, $earlier);
            }
            foreach ($this->penalties->breaks($first, $last) as $cut => $penalty) {
                if ($cut === $this->count) {
                    $fits = $endSide === null || $current === $endSide;
                    break;
                }
                $cache = $this->cacheFor($cut);
                $remaining = $this->afterBreak($discarded, $cut);
                $nextMode = self::mode($alternatives, $remaining);
                $known = $cache->fits[$end][$nextMode][$next][$cut] ?? null;
                if ($known === null) {
                    $stack[$row] = [$first, $discarded, $mode];
                    $row = $cut;
                    $current = $next;
                    $discarded = $remaining;
                    $mode = $nextMode;
                    [$first, $last] = $this->heightsFor($discarded)->breakRange($row, $heights[$current], $heights[1 - $current]);
                    continue 2;
                }
                if ($known || (!$alternatives && $penalty === 0)) {
                    $fits = $known;
                    break;
                }
                $cache->previousCuts[$end][$mode][$next][$cut] ??= $this->penalties->before($cut);
                $last = $cut;
                continue 2;
            }

            if ($row !== $start || $minimumBreak === 0) {
                $this->cacheFor($row)->fits[$end][$mode][$current][$row] = $fits;
            }
            if ($stack === []) {
                return $fits;
            }
            $last = $row;
            $row = array_key_last($stack);
            [$first, $discarded, $mode] = $stack[$row];
            unset($stack[$row]);
            $current = $next;
        }
    }
}
