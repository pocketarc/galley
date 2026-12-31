<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final class CounterSum
{
    // The sum of two 30-bit remainders fits in a signed 32-bit integer. A double can represent consecutive integers beyond that range.
    private const int BITS = 30;
    private const int UNIT = 1 << self::BITS;
    private float $units = 0.0;
    private int $remainder = 0;

    public function add(int $amount): void
    {
        $this->units += $amount >> self::BITS;
        $this->addRemainder($amount & (self::UNIT - 1));
    }

    public function subtract(self $other): void
    {
        $this->units -= $other->units;
        $this->addRemainder(-$other->remainder);
    }

    private function addRemainder(int $amount): void
    {
        $sum = $this->remainder + $amount;
        $this->units += $sum >> self::BITS;
        $this->remainder = $sum & (self::UNIT - 1);
    }

    public function isZero(): bool
    {
        return $this->units === 0.0 && $this->remainder === 0;
    }

    public function clamped(): int
    {
        return match ($this->units) {
            -2.0 => -2147483647 - 1 + $this->remainder,
            -1.0 => $this->remainder - self::UNIT,
            0.0 => $this->remainder,
            1.0 => self::UNIT + $this->remainder,
            default => $this->units < 0 ? -2147483647 - 1 : 2147483647,
        };
    }
}
