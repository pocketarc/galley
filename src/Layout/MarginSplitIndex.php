<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Closure;
use Generator;

final class MarginSplitIndex
{
    private array $columns = [];
    private array $order = [];
    private int $count = 0;

    public static function compatible(Generator $top, ?Generator $bottom, Closure $fits): bool
    {
        if ($bottom !== null && !$bottom->valid()) {
            return false;
        }
        $groups = [];
        foreach ($top as $first) {
            if (!$fits($first, $bottom === null)) {
                continue;
            }
            if ($bottom === null) {
                return true;
            }
            // Some splits fit both margins only if the titles differ.
            if ($bottom->valid()) {
                foreach ($bottom as $second) {
                    if ($fits([...$first, ...$second])) {
                        return true;
                    }
                    if (!$fits($second, false)) {
                        continue;
                    }
                    foreach ($groups as $group) {
                        if ($group->add($second)) {
                            continue 2;
                        }
                    }
                    $groups[] = new self($second);
                }
                if ($groups === []) {
                    return false;
                }
                continue;
            }
            foreach ($groups as $group) {
                foreach ($group->matching($first) as $second) {
                    if ($fits([...$first, ...$second])) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function __construct(private readonly array $template)
    {
        foreach ($template as $i => $constraint) {
            if (!isset($constraint[2]) && $constraint[0]->minimum !== $constraint[0]->maximum) {
                $this->columns[$i] = [];
            }
        }
        $this->add($template);
    }

    private function add(array $split): bool
    {
        if (count($this->template) !== count($split)) {
            return false;
        }
        foreach ($this->template as $i => $constraint) {
            if (isset($this->columns[$i])) {
                if ($constraint[0] !== $split[$i][0] || isset($split[$i][2])) {
                    return false;
                }
            } elseif ($constraint !== $split[$i] && (isset($constraint[2]) || isset($split[$i][2])
                || $split[$i][0]->maximum !== $split[$i][0]->minimum || $split[$i][1] !== $constraint[1])) {
                return false;
            }
        }
        foreach (array_keys($this->columns) as $i) {
            $this->columns[$i][] = $split[$i][1];
        }
        ++$this->count;

        return true;
    }

    private function matching(array $constraints): Generator
    {
        $start = 0;
        $end = $this->count;
        $index = -1;
        $intervals = [];
        foreach (array_keys($this->columns) as $i) {
            $weight = $this->template[$i][0];
            [$low, $high] = $intervals[$i] = $weight->interval($constraints);
            if ($low === $weight->minimum && $high === $weight->maximum) {
                continue;
            }
            $first = $this->lowerBound($i, $low);
            $last = $this->lowerBound($i, $high + 1);
            if ($first >= $last) {
                return;
            }
            if ($last - $first < $end - $start) {
                $index = $i;
                $start = $first;
                $end = $last;
            }
        }
        $split = $this->template;
        for ($p = $start; $p < $end; ++$p) {
            $row = $this->order[$index][$p] ?? $p;
            foreach ($intervals as $i => [$low, $high]) {
                $value = $this->columns[$i][$row];
                if ($value < $low || $value > $high) {
                    continue 2;
                }
                $split[$i][1] = $value;
            }
            yield $split;
        }
    }

    private function lowerBound(int $column, int $target): int
    {
        $values = $this->columns[$column];
        if (!isset($this->order[$column])) {
            $this->order[$column] = [];
            for ($i = 1; $i < $this->count; ++$i) {
                if ($values[$i] < $values[$i - 1]) {
                    asort($values, SORT_NUMERIC);
                    $this->order[$column] = array_keys($values);
                    break;
                }
            }
        }
        $low = 0;
        $high = $this->count;
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            $row = $this->order[$column][$middle] ?? $middle;
            if ($this->columns[$column][$row] < $target) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }
}
