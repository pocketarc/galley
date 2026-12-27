<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class CalculatedDimension
{
    public function __construct(public LengthScale $value, public string $unit) {}

    public static function angle(LengthScale $amount, string $unit): ?self
    {
        // Keep radians separate to avoid rounding values near zero.
        if ($unit === 'rad') {
            return new self($amount, 'rad');
        }
        $degrees = match ($unit) {
            'deg' => $amount,
            'grad' => $amount->multiply(9, 10),
            'turn' => $amount->multiply(360, 1),
            default => null,
        };

        return $degrees === null ? null : new self($degrees, 'deg');
    }

    public static function resolution(LengthScale $amount, string $unit): ?self
    {
        // Convert all resolutions to dots per inch. Mixed units then cancel exactly. One inch is 2.54 centimeters or 96 CSS pixels.
        $dpi = match ($unit) {
            'dpi' => $amount,
            'dpcm' => $amount->multiply(127, 50),
            'dppx', 'x' => $amount->multiply(96, 1),
            default => null,
        };

        return $dpi === null ? null : new self($dpi, 'dpi');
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
