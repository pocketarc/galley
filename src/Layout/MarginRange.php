<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Closure;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\LengthScale;

final readonly class MarginRange
{
    public function __construct(
        public int|float $minimum,
        public int|float $maximum,
        private ?LengthScale $step = null,
        private int $offset = 0,
        private int $factor = 1,
    ) {}

    public function remaining(int $available, int $sides = 1): self
    {
        return new self(($available - $this->maximum) / $sides, ($available - $this->minimum) / $sides,
            $this->step, $available + $this->offset, -$sides);
    }

    public function allows(int $width): bool
    {
        return $width >= 0 && $this->contains(new LengthScale($width));
    }

    private function contains(LengthScale $width): bool
    {
        $value = $width->numerator / $width->denominator;
        if ($width->sign < 0 || round($value - $this->minimum, 9) < 0 || round($value - $this->maximum, 9) > 0) {
            return false;
        }
        if ($this->step === null) {
            return true;
        }
        // Rounding the box width can make a fractional indent appear to span whole pixels.
        $content = $width->multiply(abs($this->factor), 1, $this->factor < 0)
            ?->plus(new LengthScale(abs($this->offset)), $this->offset < 0 ? -1 : 1);
        $multiple = $content?->multiply($this->step->denominator, $this->step->numerator);

        return $multiple !== null && $multiple->sign > 0 && $multiple->denominator === 1;
    }

    public static function intersect(array $ranges, ?Closure $canShare = null): bool
    {
        $lower = max(array_column($ranges, 'minimum'));
        $upper = min(array_column($ranges, 'maximum'));
        if (round($lower - $upper, 9) > 0) {
            return false;
        }
        $source = null;
        $largest = 0;
        foreach ($ranges as $range) {
            if ($range->step !== null) {
                $spacing = $range->step->numerator / $range->step->denominator / abs($range->factor);
                if ($spacing > $largest) {
                    $source = $range;
                    $largest = $spacing;
                }
            }
        }
        if ($source === null) {
            return true;
        }

        $a = $source->factor * $lower + $source->offset;
        $b = $source->factor * $upper + $source->offset;
        $step = $source->step;
        $width = $step->numerator / $step->denominator;
        $low = 0;
        $high = Length::MAX_PIXELS + 1;
        while ($low < $high) {
            $i = intdiv($low + $high, 2);
            if ($i * $width < min($a, $b) - 1e-9) {
                $low = $i + 1;
            } else {
                $high = $i;
            }
        }
        for ($i = $low; $i <= Length::MAX_PIXELS && $i * $width <= max($a, $b) + 1e-9; ++$i) {
            $point = $step->multiply($i, 1)
                ?->plus(new LengthScale(abs($source->offset)), $source->offset < 0 ? 1 : -1)
                ?->multiply(1, abs($source->factor), $source->factor < 0);
            if ($point !== null && array_all($ranges, static fn (self $range) => $range->contains($point))
                && ($canShare === null || $canShare($point))) {
                return true;
            }
        }

        return false;
    }
}
