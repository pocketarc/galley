<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use Closure;
use InvalidArgumentException;

final class CustomProperties
{
    private array $definitions = [];
    private array $indices = [];
    private array $lowest = [];
    private array $stack = [];

    private function __construct(private array $values) {}

    public static function compute(array &$style, array $inherited, Closure $parse, array &$reverted = []): array
    {
        $scope = new self($inherited);
        foreach ($style as $name => $entry) {
            if (str_starts_with($name, '--')) {
                unset($style[$name]);
                $scope->definitions[$name] = $entry;
            }
        }
        foreach ($scope->definitions as $name => $_) {
            if (!isset($scope->indices[$name])) {
                $scope->resolve($name);
            }
        }

        // Resolve each longhand in the cascade before resolving the shorthand. Parse the shorthand once and
        // use only the longhands from declarations selected by the cascade.
        $parsed = [];
        foreach ($style as $name => $entry) {
            if (!$entry[1] instanceof VariableValue && !$entry[1] instanceof Rollback) {
                continue;
            }
            foreach (Rollback::candidates($entry) as [$rank, $value]) {
                if ($value instanceof VariableValue) {
                    $key = spl_object_id($value);
                    if (!isset($parsed[$key])) {
                        $source = trim($value->substitute($scope->values) ?? '');
                        if ($source === '') {
                            $source = 'unset';
                        }
                        $parsed[$key] = array_column($parse($value->property.':'.$source), 1, 0);
                    }
                    $value = $parsed[$key][$value->property === 'all' ? 'all' : $name];
                    if ($value === Rollback::Layer) {
                        continue;
                    }
                }
                if ($value === Rollback::Origin) {
                    $reverted[$name] = true;
                    break;
                }
                $style[$name] = [$rank, $value];
                continue 2;
            }
            unset($style[$name]);
        }

        return $scope->values;
    }

    private function resolve(string $name): void
    {
        if (count($this->stack) >= 64) {
            throw new InvalidArgumentException('Invalid CSS rule.');
        }
        $index = count($this->indices);
        $this->indices[$name] = $this->lowest[$name] = $index;
        $this->stack[$name] = true;
        $result = $this->values[$name] ?? null;
        foreach (Rollback::candidates($this->definitions[$name]) as [, $value]) {
            if (!$value instanceof VariableValue) {
                if ($value === 'initial') {
                    $result = null;
                }
                break;
            }

            // Unused fallback references still count toward a cycle. Only properties in the cycle lose their
            // values.
            foreach ($value->references as $target => $_) {
                if (!isset($this->definitions[$target])) {
                    continue;
                }
                if (!isset($this->indices[$target])) {
                    $this->resolve($target);
                    $this->lowest[$name] = min($this->lowest[$name], $this->lowest[$target]);
                } elseif (isset($this->stack[$target])) {
                    $this->lowest[$name] = min($this->lowest[$name], $this->indices[$target]);
                }
            }
            if ($this->lowest[$name] !== $index) {
                return;
            }

            $cyclic = isset($value->references[$name]) || array_key_last($this->stack) !== $name;
            $substitution = $cyclic ? null : $value->substitute($this->values);
            $rollback = Rollback::tryFrom(strtolower(trim($substitution ?? '')));
            if ($rollback !== Rollback::Layer) {
                if ($rollback === null) {
                    $result = $substitution;
                }
                break;
            }
        }

        do {
            $member = array_key_last($this->stack);
            unset($this->stack[$member]);
            $this->values[$member] = $result;
        } while ($member !== $name);
    }
}
