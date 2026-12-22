<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;

final class BreakPenalties
{
    private array $tree = [];

    public function __construct(
        private readonly int $count,
        private readonly array $starts,
        private readonly array $penalties,
    ) {}

    public function preferred(int $first, int $last): ?int
    {
        if ($first > $last) {
            return null;
        }
        if ($last === $this->count) {
            return $last;
        }
        $run = $this->runAt($last);
        if ($this->penalties[$run] !== 0 && $first < $this->starts[$run]) {
            $run = $this->bestRun($this->runAt($first), $run);
        }
        if ($this->penalties[$run] === PHP_INT_MAX) {
            return null;
        }

        return min($last, ($this->starts[$run + 1] ?? $this->count) - 1);
    }

    public function before(int $cut): int
    {
        $run = $this->runAt($cut - 1);

        return $this->penalties[$run] === PHP_INT_MAX ? $this->starts[$run] - 1 : $cut - 1;
    }

    public function breaks(int $first, int $last): Generator
    {
        if ($last === $this->count) {
            yield $last => 0;
            return;
        }
        for ($run = $this->runAt($last); $last >= $first; --$run) {
            $start = max($first, $this->starts[$run]);
            $penalty = $this->penalties[$run];
            if ($penalty !== PHP_INT_MAX) {
                for ($cut = $last; $cut >= $start; --$cut) {
                    yield $cut => $penalty;
                }
            }
            $last = $start - 1;
        }
    }

    private function runAt(int $row): int
    {
        $low = 0;
        $high = count($this->starts) - 1;
        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);
            if ($this->starts[$middle] <= $row) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }

        return $low;
    }

    private function bestRun(int $first, int $last): int
    {
        // Cover trials measure overlapping ranges of penalty runs.
        $size = count($this->penalties);
        if ($this->tree === []) {
            $this->tree = array_merge(array_fill(0, $size, 0), array_keys($this->penalties));
            for ($node = $size - 1; $node > 0; --$node) {
                $this->tree[$node] = $this->better($this->tree[2 * $node], $this->tree[2 * $node + 1]);
            }
        }

        $best = $last;
        $left = $size + $first;
        $right = $size + $last;
        while ($left < $right) {
            if ($left % 2 === 1) {
                $best = $this->better($best, $this->tree[$left++]);
            }
            if ($right % 2 === 1) {
                $best = $this->better($best, $this->tree[--$right]);
            }
            $left = intdiv($left, 2);
            $right = intdiv($right, 2);
        }

        return $best;
    }

    private function better(int $a, int $b): int
    {
        if ($this->penalties[$a] === $this->penalties[$b]) {
            return max($a, $b);
        }

        return $this->penalties[$a] < $this->penalties[$b] ? $a : $b;
    }
}
