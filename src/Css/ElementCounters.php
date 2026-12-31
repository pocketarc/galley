<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final class ElementCounters
{
    private array $values = [];
    private array $created = [];

    public function apply(array $rules, int $depth): void
    {
        // CSS applies counter-reset, counter-increment, then counter-set regardless of declaration order.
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
        unset($this->created[$depth]);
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
