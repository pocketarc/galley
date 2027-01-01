<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final class RowHeights
{
    private readonly array $rows;
    private array $bottoms = [];
    private readonly array $minimumRows;
    private int $firstLeaf = 1;
    private array $maximums = [];
    private array $extra = [];
    private array $changes = [];
    private array $shifts = [];
    private array $changedBottoms = [];
    private ?int $continued = null;

    public function __construct(
        private readonly int $count,
        private readonly int $lineHeight,
        private readonly array $heights,
        private readonly array $minimums,
        private readonly array $gaps = [],
    ) {
        // All unindexed rows have the same line height.
        $this->rows = array_keys($heights);
        $adjustment = 0;
        foreach ($heights as $row => $height) {
            $adjustment += $height + ($gaps[$row] ?? 0) - $lineHeight;
            $this->bottoms[] = ($row + 1) * $lineHeight + $adjustment;
        }

        $this->minimumRows = array_keys($minimums);
        if ($minimums === []) {
            return;
        }
        // An earlier row at its minimum height can extend past the page break even if the last row fits.
        while ($this->firstLeaf < count($minimums)) {
            $this->firstLeaf *= 2;
        }
        $this->maximums = array_fill(0, 2 * $this->firstLeaf, 0);
        foreach ($this->minimumRows as $index => $row) {
            $this->maximums[$this->firstLeaf + $index] = $this->baseTop($row) + $minimums[$row];
        }
        for ($node = $this->firstLeaf - 1; $node > 0; --$node) {
            $this->maximums[$node] = max($this->maximums[2 * $node], $this->maximums[2 * $node + 1]);
        }
    }

    public function hasMinimumAt(int $row): bool
    {
        return isset($this->minimums[$row]);
    }

    public function withExtra(array $extra, ?int $continued = null): self
    {
        // The section's indexes exclude the cumulative offset from the few rows adjusted per trial.
        $trial = clone $this;
        $trial->continued = $continued ?? $this->continued;
        foreach ($extra as $row => $space) {
            $trial->extra[$row] = ($trial->extra[$row] ?? 0) + $space;
        }
        ksort($trial->extra);
        $trial->changes = array_keys($trial->extra);
        $trial->shifts = $trial->changedBottoms = [];
        $shift = 0;
        foreach ($trial->extra as $row => $space) {
            $shift += $space;
            $trial->shifts[] = $shift;
            $trial->changedBottoms[] = $this->baseTop($row + 1) - ($this->gaps[$row + 1] ?? 0) + $shift;
        }

        return $trial;
    }

    public function breakRange(int $start, int $height, int $followingHeight): array
    {
        $bottom = $this->top($start) + $height;
        $end = $this->rowAt($bottom);
        if ($this->minimums !== [] && $start < $end) {
            $end = $this->minimumLimit($start, $end, $bottom);
        }
        if ($end === $this->count) {
            return [$end, $end];
        }

        // The first overflowing row must fit on the next sheet alongside any lines moved there.
        $rowHeight = ($this->heights[$end] ?? $this->lineHeight) + ($this->extra[$end] ?? 0);
        $required = max($rowHeight, $this->minimums[$end] ?? 0);
        if ($required > $followingHeight) {
            return [$end + 1, $end];
        }
        $earliest = $this->top($end) + $required - $followingHeight;

        return [max($start + 1, $this->firstStartAt($earliest)), $end];
    }

    public function firstFittingStart(int $height): int
    {
        $first = $this->firstStartAt($this->top($this->count) - $height);
        if ($this->minimums === []) {
            return $first;
        }

        // At a forced break, a row's minimum height can put its bottom edge below the section's last line.
        $last = $this->count;
        while ($first < $last) {
            $middle = intdiv($first + $last, 2);
            if ($this->minimumLimit($middle, $this->count, $this->top($middle) + $height) === $this->count) {
                $last = $middle;
            } else {
                $first = $middle + 1;
            }
        }

        return $first;
    }

    private function minimumLimit(int $start, int $end, int $bottom): int
    {
        // When a page starts mid-line, the block's first row is already on the cover.
        if ($start === $this->continued) {
            ++$start;
        }
        $change = self::upperBound($this->changes, $start - 1);
        while ($start < $end) {
            $limit = $bottom - ($this->shifts[$change - 1] ?? 0);
            $row = $this->firstOverflow($start, $limit);
            // Minimum height is measured from the row's top, so extra space shifts only subsequent rows.
            $last = $this->changes[$change] ?? $this->count;
            if ($row <= $last || $last >= $end) {
                return min($end, $row);
            }
            $start = $last + 1;
            ++$change;
        }

        return $end;
    }

    private function firstOverflow(int $start, int $limit): int
    {
        $node = $this->firstLeaf + self::upperBound($this->minimumRows, $start - 1);
        $end = 2 * $this->firstLeaf;
        while ($node < $end) {
            if ($node % 2 === 1 && $this->maximums[$node] > $limit) {
                while ($node < $this->firstLeaf) {
                    $node *= 2;
                    if ($this->maximums[$node] <= $limit) {
                        ++$node;
                    }
                }

                return $this->minimumRows[$node - $this->firstLeaf];
            }
            $node = intdiv($node + 1, 2);
            $end = intdiv($end, 2);
        }

        return $this->count;
    }

    private function top(int $row): int
    {
        $change = self::upperBound($this->changes, $row - 1) - 1;

        return $this->baseTop($row) + ($this->shifts[$change] ?? 0);
    }

    private function baseTop(int $row): int
    {
        $gap = $this->gaps[$row] ?? 0;
        $previous = self::upperBound($this->rows, $row - 1) - 1;
        if ($previous < 0) {
            return $gap + $row * $this->lineHeight;
        }

        return $gap + $this->bottoms[$previous] + ($row - $this->rows[$previous] - 1) * $this->lineHeight;
    }

    private function firstStartAt(int $position): int
    {
        // A page can start in the gap before a row because Galley discards that gap at the break.
        $row = $this->rowAt($position - 1);

        return isset($this->gaps[$row]) && $this->top($row) >= $position ? $row : $row + 1;
    }

    private function rowAt(int $position): int
    {
        if ($position < 0) {
            return -1;
        }
        // The indexed bottom excludes extra space added during the trial.
        $change = self::upperBound($this->changedBottoms, $position);
        $position -= $this->shifts[$change - 1] ?? 0;
        $next = self::upperBound($this->bottoms, $position);
        $start = $next === 0 ? 0 : $this->rows[$next - 1] + 1;
        $space = $position - ($this->bottoms[$next - 1] ?? 0);

        // An indexed row can exceed the space left even when a standard line fits.
        return min($this->changes[$change] ?? $this->count, $this->rows[$next] ?? $this->count,
            $start + intdiv($space, $this->lineHeight));
    }

    private static function upperBound(array $values, int $target): int
    {
        $low = 0;
        $high = count($values);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($values[$middle] <= $target) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }
}
