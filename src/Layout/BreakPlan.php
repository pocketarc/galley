<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;

final class BreakPlan
{
    private int $offset = 0;
    private int $count = 0;
    private int $uniformPrefix = 0;
    private int $tallest = 0;
    private int $tallestStart = 0;
    private int $precedingStart = 0;
    private int $precedingHeight = 0;
    private int $lastGroupStart = 0;
    private array $heights = [];
    private array $minimums = [];
    private array $penaltyStarts = [];
    private array $penalties = [];
    private array $fits = [];
    private array $lastPageStarts = [];

    public function __construct(
        Generator $rows,
        private readonly int $lineHeight,
        private int $side,
        private readonly ?int $endSide,
    ) {
        $this->measure($rows);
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
        $this->side = 1 - $this->side;
    }

    public function endingSides(int $height, int $followingHeight, array $extra): array
    {
        $plan = $this;
        if ($extra !== []) {
            $plan = clone $this;
            $plan->fits = $plan->lastPageStarts = [];
            foreach ($extra as $row => $space) {
                $plan->heights[$row] = ($this->heights[$row] ?? $this->lineHeight) + $space;
                $plan->uniformPrefix = min($plan->uniformPrefix, $row);
                if ($row >= $this->precedingStart && $row < $this->tallestStart) {
                    $plan->precedingHeight += $space;
                }
            }
        }

        $sides = [];
        foreach ([0, 1] as $end) {
            // The final group must fit entirely on the last sheet.
            $endHeight = $end === $this->side ? $height : $followingHeight;
            [, $last] = $plan->breakRange($this->lastGroupStart, $endHeight, 0);
            if ($last < $this->count) {
                continue;
            }
            if ($plan->fits(0, $this->side, $height, $followingHeight, true, $end)) {
                $sides[] = $end;
            }
        }

        return $sides;
    }

    public function choose(array $candidates, int $boundary, int $height, int $followingHeight): ?int
    {
        // A fixed-height block may require leaving space unused several sheets earlier.
        foreach ([false, true] as $alternatives) {
            foreach ($candidates as $cut) {
                if (!$this->allows($cut, $height, $followingHeight, $alternatives)) {
                    continue;
                }
                $fallback ??= $cut;
                // A second break could leave the moved lines alone on the next page.
                $start = $this->offset + $cut;
                [$first, $last] = $this->breakRange($start, $height, $followingHeight);
                $breaks = self::candidates($this->breaks($first, $last), false);
                if ($breaks[0] > $this->offset + $boundary) {
                    return $cut;
                }
            }
            if (isset($fallback)) {
                return $fallback;
            }
        }

        return null;
    }

    private function allows(int $cut, int $height, int $followingHeight, bool $alternatives): bool
    {
        // If every indivisible group fits on the shorter sheet, any overflowing group fits intact on the next page.
        if ($this->endSide === null && $this->tallest <= min($height, $followingHeight)) {
            return true;
        }

        return $this->fits($this->offset + $cut, 1 - $this->side, $height, $followingHeight, $alternatives, $this->endSide);
    }

    public function canStartAt(int $row, int $height, int $followingHeight): bool
    {
        return $this->fits($row, $this->side, $height, $followingHeight, true, $this->endSide);
    }

    private function measure(Generator $rows): void
    {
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
            if ($height !== $this->lineHeight) {
                $this->heights[$index] = $height;
            }
            if ($row->minimumBottom > $row->bottom) {
                $this->minimums[$index] = $row->minimumBottom - $row->top;
            }
            // A single break-inside rule can span thousands of lines.
            $penalty = $row->canBreakBefore ? $row->breakPenalty() : PHP_INT_MAX;
            if ($penalty !== ($previous ?? null)) {
                $this->penaltyStarts[] = $index;
                $this->penalties[] = $previous = $penalty;
            }
        }
        $this->uniformPrefix = min(array_key_first($this->heights) ?? $this->count,
            array_key_first($this->minimums) ?? $this->count);
    }

    private function fits(
        int $start,
        int $side,
        int $height,
        int $followingHeight,
        bool $alternatives,
        ?int $endSide,
    ): bool {
        $taller = max($height, $followingHeight);
        $shorter = min($height, $followingHeight);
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

    private function search(
        int $start,
        int $side,
        int $height,
        int $followingHeight,
        bool $alternatives,
        ?int $endSide,
    ): bool {
        // The first page can have its own size. On subsequent pages, only the
        // starting row and the page side determine which rows fit.
        $memo = &$this->fits[$endSide ?? 2][$alternatives ? 1 : 0];
        if (isset($memo[$side][$start])) {
            return $memo[$side][$start];
        }
        $heights = [$side => $height, 1 - $side => $followingHeight];
        // A suspended generator per sheet can exhaust memory before the PDF writer checks the page limit.
        $stack = [];
        $previousCut = [];
        $current = $side;
        $row = $start;
        [$first, $last] = $this->breakRange($start, $height, $followingHeight);
        while (true) {
            $next = 1 - $current;
            $fits = false;
            while (isset($previousCut[$next][$last])) {
                $earlier = $previousCut[$next][$last];
                $previousCut[$next][$last] = $previousCut[$next][$earlier] ?? $earlier;
                $last = $earlier;
            }
            foreach ($this->breaks($first, $last) as $cut => $penalty) {
                if ($cut === $this->count) {
                    $fits = $endSide === null || $current === $endSide;
                    break;
                }
                if (!isset($memo[$next][$cut])) {
                    $stack[$row] = $first;
                    $row = $cut;
                    $current = $next;
                    [$first, $last] = $this->breakRange($row, $heights[$current], $heights[1 - $current]);
                    continue 2;
                }
                if ($memo[$next][$cut] || (!$alternatives && $penalty === 0)) {
                    $fits = $memo[$next][$cut];
                    break;
                }
            }

            $memo[$current][$row] = $fits;
            // Only exhaustive searches rule out an entire range of breaks.
            // A preferred break can end the search early.
            if ($alternatives && !$fits) {
                $previousCut[$current][$row] = $previousCut[$current][$row - 1] ?? $row - 1;
            }
            if ($stack === []) {
                return $fits;
            }
            $last = $row;
            $row = array_key_last($stack);
            $first = $stack[$row];
            unset($stack[$row]);
            $current = $next;
        }
    }

    private function breakRange(int $start, int $height, int $followingHeight): array
    {
        $end = $start + intdiv($height, $this->lineHeight);
        if ($end < $this->uniformPrefix) {
            return [max($start + 1, $end + 1 - intdiv($followingHeight, $this->lineHeight)), $end];
        }
        // If a section fits on the last sheet, every shorter suffix fits there too.
        if ($this->uniformPrefix === $this->count || $start >= ($this->lastPageStarts[$height] ?? $this->count)) {
            return [$this->count, $this->count];
        }
        $end = max($start, $this->uniformPrefix);
        $used = ($end - $start) * $this->lineHeight;
        while (true) {
            if ($end >= $this->count) {
                $this->lastPageStarts[$height] = $start;
                return [$this->count, $this->count];
            }
            $size = $this->heights[$end] ?? $this->lineHeight;
            $required = max($this->minimums[$end] ?? 0, $size);
            if ($used + $required > $height) {
                break;
            }
            $used += $size;
            ++$end;
        }

        $first = $end + 1;
        while ($first > $start + 1 && $required <= $followingHeight) {
            if ($first <= $this->uniformPrefix) {
                $first = max($start + 1, $first - 1 - intdiv($followingHeight - $required, $this->lineHeight));
                break;
            }
            --$first;
            $required += $this->heights[$first - 1] ?? $this->lineHeight;
        }

        return [$first, $end];
    }

    private function breaks(int $first, int $end): Generator
    {
        if ($end === $this->count) {
            yield $end => 0;
            return;
        }
        $run = 0;
        $last = count($this->penaltyStarts) - 1;
        while ($run < $last) {
            $middle = intdiv($run + $last + 1, 2);
            if ($this->penaltyStarts[$middle] <= $end) {
                $run = $middle;
            } else {
                $last = $middle - 1;
            }
        }
        for ($cut = $end; $cut >= $first; --$cut) {
            if ($cut < $this->penaltyStarts[$run]) {
                --$run;
            }
            if ($this->penalties[$run] !== PHP_INT_MAX) {
                yield $cut => $this->penalties[$run];
            }
        }
    }
}
