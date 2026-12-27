<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class Resolution
{
    public function __construct(public LengthScale $dpi) {}

    public static function from(LengthScale $amount, string $unit): ?self
    {
        // Convert all resolutions to dots per inch. Mixed units then cancel exactly. One inch is 2.54 centimeters or 96 CSS pixels.
        $dpi = match ($unit) {
            'dpi' => $amount,
            'dpcm' => $amount->multiply(127, 50),
            'dppx', 'x' => $amount->multiply(96, 1),
            default => null,
        };

        return $dpi === null ? null : new self($dpi);
    }

    public static function combine(string $operator, array $arguments): ?self
    {
        $values = [];
        foreach ($arguments as $argument) {
            if (!$argument instanceof self) {
                return null;
            }
            $values[] = $argument->dpi;
        }
        if (in_array($operator, ['min', 'max', 'clamp'], true)) {
            return new self(LengthScale::choose($operator, $values));
        }
        if (count($values) !== 2) {
            return null;
        }
        $result = $values[0]->stepped($operator, $values[1]);

        return $result === null ? null : new self($result);
    }
}
