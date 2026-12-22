<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;

final class BreakPlan
{
    private int $offset = 0;
    private int $count = 0;
    private int $tallest = 0;
    private array $heights = [];
    private array $minimums = [];
    private array $penaltyStarts = [];
    private array $penalties = [];
    private array $fits = [];

    public function __construct(Generator $rows, private readonly int $lineHeight)
    {
        $this->measure($rows);
    }

    public static function candidates(Generator $penalties, bool $keepTies = true): array
    {
        $groups = [];
        foreach ($penalties as $index => $penalty) {
            if ($penalty === PHP_INT_MAX || $penalty > ($initial ?? PHP_INT_MAX)) {
                continue;
            }
            $initial ??= $penalty;
            if ($initial === 0) {
                return [$index];
            }
            if ($keepTies || !isset($groups[$penalty])) {
                $groups[$penalty][] = $index;
            }
            if (!$keepTies && $penalty === 0) {
                break;
            }
        }
        ksort($groups);

        return array_merge(...array_values($groups));
    }

    public function advance(int $count): void
    {
        $this->offset += $count;
    }

    public function choose(array $candidates, int $boundary, int $height, int $followingHeight): int
    {
        // A second break could leave the moved lines alone on the next page.
        foreach ($candidates as $cut) {
            // A soft break can leave too little room for a fixed-height block several sheets later.
            if (!$this->allows($cut, $height, $followingHeight)) {
                continue;
            }
            $fallback ??= $cut;
            $breaks = $this->breaks($this->offset + $cut, $height, $followingHeight);
            if ($breaks[0] > $this->offset + $boundary) {
                return $cut;
            }
        }

        return $fallback ?? max($candidates);
    }

    public function allows(int $cut, int $height, int $followingHeight): bool
    {
        // If every indivisible group fits on the shorter sheet, any overflowing group fits intact on the next page.
        return $this->tallest <= min($height, $followingHeight)
            || $this->fits($this->offset + $cut, $height, $followingHeight);
    }

    private function measure(Generator $rows): void
    {
        // Most rows contain one line of text and can start a new page.
        foreach ($rows as $row) {
            $index = $this->count++;
            if (!isset($groupTop) || $row->canBreakBefore) {
                $groupTop = $row->top;
            }
            $this->tallest = max($this->tallest, $row->requiredBottom() - $groupTop);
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
    }

    private function fits(int $start, int $height, int $followingHeight): bool
    {
        // The remaining layout depends only on the row's starting position and page side.
        return $this->fits[$height][$start] ??= $this->canFinish($start, $height, $followingHeight);
    }

    private function canFinish(int $start, int $height, int $followingHeight): bool
    {
        foreach ($this->breaks($start, $height, $followingHeight) as $cut) {
            if ($cut === $this->count || $this->fits($cut, $followingHeight, $height)) {
                return true;
            }
        }

        return false;
    }

    private function breaks(int $start, int $height, int $followingHeight): array
    {
        $used = 0;
        for ($end = $start; ; ++$end) {
            if ($end >= $this->count) {
                return [$this->count];
            }
            $size = $this->heights[$end] ?? $this->lineHeight;
            $required = $this->minimums[$end] ?? $size;
            if ($used + $required > $height) {
                break;
            }
            $used += $size;
        }

        return self::candidates($this->penalties($start, $end, $required, $followingHeight));
    }

    private function penalties(int $start, int $end, int $required, int $followingHeight): Generator
    {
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
        for ($cut = $end; $cut > $start && $required <= $followingHeight; --$cut) {
            if ($cut < $this->penaltyStarts[$run]) {
                --$run;
            }
            yield $cut => $this->penalties[$run];
            $required += $this->heights[$cut - 1] ?? $this->lineHeight;
        }
    }
}
