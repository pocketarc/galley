<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;

final class CustomProperties
{
    private array $definitions = [];
    private array $indices = [];
    private array $lowest = [];
    private array $stack = [];

    private function __construct(private array $values) {}

    public static function compute(array &$style, array $inherited, array $strings): array
    {
        $scope = new self($inherited);
        foreach ($style as $name => [, $value]) {
            if (str_starts_with($name, '--')) {
                unset($style[$name]);
                if ($value instanceof VariableValue) {
                    $scope->definitions[$name] = $value;
                } elseif ($value === 'initial') {
                    unset($scope->values[$name]);
                }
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
        foreach ($style as $name => [, $value]) {
            if (!$value instanceof VariableValue) {
                continue;
            }
            $key = spl_object_id($value);
            if (!isset($parsed[$key])) {
                $source = trim($value->substitute($scope->values) ?? '');
                if ($source === '') {
                    $source = 'unset';
                }
                $parsed[$key] = array_column(Declarations::parse($value->property.':'.$source, strings: $strings), 1, 0);
            }
            $style[$name][1] = $parsed[$key][$name];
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
        $value = $this->definitions[$name];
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
        do {
            $member = array_key_last($this->stack);
            unset($this->stack[$member]);
            $this->values[$member] = $cyclic ? null : $value->substitute($this->values);
        } while ($member !== $name);
    }
}
