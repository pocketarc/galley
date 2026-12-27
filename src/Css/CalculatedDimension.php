<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class CalculatedDimension
{
    public function __construct(public LengthScale $value, public string $unit) {}

    public static function from(LengthScale $amount, string $unit): ?self
    {
        // Keep radians separate to avoid rounding values near zero.
        [$value, $base] = match ($unit) {
            'deg', 'rad', 's', 'hz', 'dpi' => [$amount, $unit],
            'grad' => [$amount->multiply(9, 10), 'deg'],
            'turn' => [$amount->multiply(360, 1), 'deg'],
            'ms' => [$amount->multiply(1, 1000), 's'],
            'khz' => [$amount->multiply(1000, 1), 'hz'],
            'dpcm' => [$amount->multiply(127, 50), 'dpi'],
            'dppx', 'x' => [$amount->multiply(96, 1), 'dpi'],
            default => [null, $unit],
        };

        return $value === null ? null : new self($value, $base);
    }

    public static function combine(string $operator, array $arguments): ?self
    {
        $unit = null;
        $values = [];
        foreach ($arguments as $argument) {
            if (!$argument instanceof self || ($unit !== null && $argument->unit !== $unit)) {
                return null;
            }
            $unit = $argument->unit;
            $values[] = $argument->value;
        }
        if ($unit === null) {
            return null;
        }
        if (in_array($operator, ['min', 'max', 'clamp'], true)) {
            return new self(LengthScale::choose($operator, $values), $unit);
        }
        if (count($values) !== 2) {
            return null;
        }
        $result = $values[0]->stepped($operator, $values[1]);

        return $result === null ? null : new self($result, $unit);
    }
}
