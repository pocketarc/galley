<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final class ElementCounters
{
    private array $values = [];
    private array $created = [];
    private array $reversed = [];
    private array $listDirections = [];
    private array $listOffsets = [];
    private int $next = 0;

    public function __construct(public private(set) bool $counting = false) {}

    public function finishCounting(): void
    {
        $this->leave(0);
        $this->counting = false;
    }

    public static function effectiveResets(array $rules): array
    {
        // In both passes, only the last reset for each name determines whether to calculate a starting value.
        $resets = $rules['counter-reset'][1] ?? [];

        return count($resets) > 1 ? array_column($resets, null, 0) : $resets;
    }

    public function apply(array $rules, int $depth, bool $listItem = false): void
    {
        // CSS applies counter-reset, counter-increment, then counter-set regardless of declaration order.
        foreach (self::effectiveResets($rules) as $reset) {
            [$name, $value] = $reset;
            if ($name === 'list-item') {
                $this->listDirections[$depth] = ($reset[2] ?? false) ? -1 : 1;
                unset($this->listOffsets[$depth]);
                // The HTML start value includes the first increment.
                // At either integer limit, retain the extra unit until that increment is applied.
                if ($value !== null && ($value < -2147483647 - 1 || $value > 2147483647)) {
                    $this->listOffsets[$depth] = $value < 0 ? -1 : 1;
                    $value = $value < 0 ? -2147483647 - 1 : 2147483647;
                }
            }
            if ($value === null) {
                if ($this->counting) {
                    $value = new ReversedCounter();
                    $this->reversed[] = $value;
                } else {
                    $value = $this->reversed[$this->next++]->start();
                }
            }
            $this->create($name, $depth, $value);
        }
        // Only an explicit increment for list-item overrides its automatic increment.
        if ($listItem && !in_array('list-item', array_column($rules['counter-increment'][1] ?? [], 0), true)) {
            $step = $this->listDirections === [] ? 1 : $this->listDirections[array_key_last($this->listDirections)];
            $rules['counter-increment'][1][] = ['list-item', $step];
        }
        if ($this->counting) {
            $this->countSteps($rules);
            return;
        }
        foreach ($rules['counter-increment'][1] ?? [] as [$name, $step]) {
            $level = $this->innermost($name, $depth);
            $value = $this->values[$name][$level] + $step;
            if ($name === 'list-item' && isset($this->listOffsets[$level])) {
                $value += $this->listOffsets[$level];
                unset($this->listOffsets[$level]);
            }
            $this->values[$name][$level] = min(2147483647, max(-2147483647 - 1, $value));
        }
        foreach ($rules['counter-set'][1] ?? [] as [$name, $value]) {
            $level = $this->innermost($name, $depth);
            $this->values[$name][$level] = $value;
            if ($name === 'list-item') {
                unset($this->listOffsets[$level]);
            }
        }
    }

    private function countSteps(array $rules): void
    {
        $steps = [];
        foreach ($rules['counter-increment'][1] ?? [] as [$name, $amount]) {
            $steps[$name] ??= new CounterSum();
            $steps[$name]->add($amount);
        }
        $sets = array_column($rules['counter-set'][1] ?? [], 1, 0);
        foreach ($steps + $sets as $name => $_) {
            // Increments still apply to the inner counter after a nested reset with a fixed starting value.
            if (!isset($this->values[$name])) {
                continue;
            }
            $levels = $this->values[$name];
            $counter = $levels[array_key_last($levels)];
            if ($counter instanceof ReversedCounter) {
                $counter->visit($steps[$name] ?? null, $sets[$name] ?? null);
            }
        }
    }

    private function create(string $name, int $depth, int|ReversedCounter $value): void
    {
        // A reset replaces a counter of the same name from an earlier sibling.
        // A child's reset starts a nested counter that stays in scope through its last sibling.
        $this->values[$name][$depth] = $value;
        $this->created[$depth][$name] = true;
    }

    private function innermost(string $name, int $depth): int
    {
        if (!isset($this->values[$name])) {
            $this->create($name, $depth, 0);
        }

        return array_key_last($this->values[$name]);
    }

    public function leave(int $depth): void
    {
        foreach ($this->created[$depth] ?? [] as $name => $_) {
            unset($this->values[$name][$depth]);
            if ($this->values[$name] === []) {
                unset($this->values[$name]);
            }
        }
        unset($this->created[$depth], $this->listDirections[$depth], $this->listOffsets[$depth]);
    }

    public function listNumber(): int
    {
        $levels = $this->values['list-item'];

        return $levels[array_key_last($levels)];
    }

    public function snapshot(array $names, ?int $depth = null): array
    {
        // Storing expanded text can duplicate a long prefix for every matching element.
        $values = [];
        foreach ($names as $name => $nested) {
            // Without a matching element counter, a label may use a page counter whose value depends on pagination.
            if ($depth === null && !isset($this->values[$name])) {
                continue;
            }
            $level = $depth === null ? array_key_last($this->values[$name]) : $this->innermost($name, $depth);
            $values[$name] = $nested ? $this->values[$name] : [$this->values[$name][$level]];
        }

        return $values;
    }
}
