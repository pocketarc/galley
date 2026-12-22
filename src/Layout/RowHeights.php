<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final class RowHeights
{
    private readonly array $rows;
    private array $bottoms = [];
    private array $limits = [];

    public function __construct(
        private readonly int $count,
        private readonly int $lineHeight,
        private readonly array $heights,
        private readonly array $minimums,
    ) {
        // All unindexed rows have the same line height.
        $this->rows = array_keys($heights);
        $adjustment = 0;
        foreach ($heights as $row => $height) {
            $adjustment += $height - $lineHeight;
            $this->bottoms[] = ($row + 1) * $lineHeight + $adjustment;
        }
    }

    public function withExtra(array $extra): self
    {
        $heights = $this->heights;
        foreach ($extra as $row => $space) {
            $heights[$row] = ($heights[$row] ?? $this->lineHeight) + $space;
        }
        ksort($heights);

        return new self($this->count, $this->lineHeight, $heights, $this->minimums);
    }

    public function breakRange(int $start, int $height, int $followingHeight): array
    {
        $end = $this->rowAt($this->top($start) + $height);
        if ($this->minimums !== []) {
            // A row's minimum height can extend past later rows.
            [$limits, $rows] = $this->limits[$height] ??= $this->minimumLimits($height);
            $end = min($end, $rows[self::upperBound($limits, $start - 1)] ?? $this->count);
        }
        if ($end === $this->count) {
            return [$end, $end];
        }

        // The first overflowing row must fit on the next sheet alongside any lines moved there.
        $required = max($this->heights[$end] ?? $this->lineHeight, $this->minimums[$end] ?? 0);
        if ($required > $followingHeight) {
            return [$end + 1, $end];
        }
        $earliest = $this->top($end) + $required - $followingHeight;

        return [max($start + 1, $this->rowAt($earliest - 1) + 1), $end];
    }

    private function minimumLimits(int $height): array
    {
        $limits = $rows = [];
        $previous = -1;
        foreach ($this->minimums as $row => $minimum) {
            // A row's minimum height applies only to pages that start on or before that row.
            $last = min($row, $this->rowAt($this->top($row) + $minimum - $height - 1));
            // Earlier minimum heights already cover all page starts through the previous limit.
            if ($last > $previous) {
                $limits[] = $previous = $last;
                $rows[] = $row;
            }
        }

        return [$limits, $rows];
    }

    private function top(int $row): int
    {
        $previous = self::upperBound($this->rows, $row - 1) - 1;
        if ($previous < 0) {
            return $row * $this->lineHeight;
        }

        return $this->bottoms[$previous] + ($row - $this->rows[$previous] - 1) * $this->lineHeight;
    }

    private function rowAt(int $position): int
    {
        if ($position < 0) {
            return -1;
        }
        $next = self::upperBound($this->bottoms, $position);
        $start = $next === 0 ? 0 : $this->rows[$next - 1] + 1;
        $space = $position - ($this->bottoms[$next - 1] ?? 0);

        // An indexed row can exceed the space left even when a standard line fits.
        return min($this->rows[$next] ?? $this->count, $start + intdiv($space, $this->lineHeight));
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
