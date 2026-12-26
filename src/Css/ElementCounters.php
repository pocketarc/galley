<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final class ElementCounters
{
    private array $values = [];
    private array $created = [];

    public function apply(array $rules, int $depth): void
    {
        // Galley applies counter-reset, counter-increment and counter-set in that order, regardless of declaration order.
        foreach ($rules['counter-reset'][1] ?? [] as [$name, $value]) {
            $this->create($name, $depth, $value);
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

    private function create(string $name, int $depth, int $value): void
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
        unset($this->created[$depth]);
    }

    public function fragments(CounterReference $reference, int $depth): iterable
    {
        $name = $reference->name;
        $level = $this->innermost($name, $depth);
        if ($reference->separator === null) {
            yield $reference->style->format($this->values[$name][$level]);
            return;
        }

        $first = true;
        foreach ($this->values[$name] as $value) {
            if (!$first) {
                yield $reference->separator;
            }
            yield $reference->style->format($value);
            $first = false;
        }
    }
}
