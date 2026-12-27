<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final class ElementCounters
{
    private array $values = [];
    private array $created = [];
    private array $reversed = [];
    private array $listDirections = [];
    private int $next = 0;

    public function __construct(public private(set) bool $counting = false) {}

    public function finishCounting(): void
    {
        $this->leave(0);
        $this->counting = false;
    }

    public function apply(array $rules, int $depth, bool $listItem = false): void
    {
        // Galley applies counter-reset, counter-increment and counter-set in that order, regardless of declaration order.
        foreach ($rules['counter-reset'][1] ?? [] as $reset) {
            [$name, $value] = $reset;
            if ($name === 'list-item') {
                $this->listDirections[$depth] = ($reset[2] ?? false) ? -1 : 1;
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
        // Only an explicit increment for list-item replaces its automatic increment.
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
            $this->values[$name][$level] = min(2147483647, max(-2147483648, $value));
        }
        foreach ($rules['counter-set'][1] ?? [] as [$name, $value]) {
            $level = $this->innermost($name, $depth);
            $this->values[$name][$level] = $value;
        }
    }

    private function countSteps(array $rules): void
    {
        $steps = [];
        foreach ($rules['counter-increment'][1] ?? [] as [$name, $amount]) {
            $steps[$name] = ($steps[$name] ?? 0) + $amount;
        }
        $sets = array_column($rules['counter-set'][1] ?? [], 1, 0);
        foreach ($steps + $sets as $name => $_) {
            // A nested reset with a fixed starting value still directs increments to the inner counter.
            if (!isset($this->values[$name])) {
                continue;
            }
            $levels = $this->values[$name];
            $counter = $levels[array_key_last($levels)];
            if ($counter instanceof ReversedCounter) {
                $counter->visit($steps[$name] ?? 0, $sets[$name] ?? null);
            }
        }
    }

    private function create(string $name, int $depth, int|ReversedCounter $value): void
    {
        // Resetting the same counter on a sibling replaces its previous value.
        // Resetting it on a child creates a nested counter that stays in scope through the child's last sibling.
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
        unset($this->created[$depth], $this->listDirections[$depth]);
    }

    public function levels(string $name): array
    {
        return $this->values[$name] ?? [0];
    }

    public function observeReads(array $parts, int $depth): void
    {
        // A local-counter read creates the counter in the current scope even when this pass discards the text.
        foreach ($parts as $part) {
            if ($part instanceof CounterReference) {
                $this->innermost($part->name, $depth);
            }
        }
    }

    public function listNumber(): int
    {
        $levels = $this->values['list-item'];

        return $levels[array_key_last($levels)];
    }

    public function read(CounterReference $reference, int $depth): CounterValue
    {
        $this->innermost($reference->name, $depth);

        return new CounterValue($reference, $this->values[$reference->name]);
    }

    public function capture(CounterReference $reference): CounterValue|CounterReference
    {
        // Without a matching element counter in scope, the name may refer to a page counter whose value depends on pagination.
        $values = $this->values[$reference->name] ?? null;

        return $values === null ? $reference : new CounterValue($reference, $values);
    }
}
