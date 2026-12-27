<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final class ColorDecimal
{
    private const int SCALE = 30 * 100;
    private const int PLACES = 36;

    private array $digits = [];

    private function __construct(array $digits)
    {
        // Defer carries so intermediate base-1000 digits can be negative
        // during subtraction and multiplication.
        // A negative exponent can put digits millions of places apart.
        // Only a carry can put a nonzero digit in the gap.
        ksort($digits);
        foreach ($digits as $i => $value) {
            do {
                $value += $this->digits[$i] ?? 0;
                $this->digits[$i] = $value % 1000;
                $value = intdiv($value, 1000);
                ++$i;
            } while ($value !== 0);
        }
        $this->digits = array_filter($this->digits);
    }

    public static function number(string $value): float
    {
        if (!str_contains($value, 'e')) {
            return floatval($value);
        }

        // floatval() can cap a long exponent before accounting for zeros
        // in the mantissa. If the combined decimal shift falls outside these
        // bounds, every nonzero value rounds to zero or overflows.
        [$digits, $point, $exponent] = self::parts($value);
        if ($digits === '') {
            return 0;
        }
        $point = intval(max(-324, min(310, $point + floatval($exponent))));
        $number = floatval('0.'.$digits.'e'.$point);

        return str_starts_with($value, '-') ? -$number : $number;
    }

    public static function degrees(string $hue): float
    {
        return self::angle($hue)->toFloat();
    }

    private static function fraction(string|ColorCalculation $channel, ?int $places = null): array
    {
        if ($channel instanceof ColorCalculation) {
            $value = $channel->value;

            return [new self([$value->sign * $value->numerator]), new self([$value->denominator])];
        }

        return [self::parse($channel, places: $places), new self([1])];
    }

    public static function normalizedAmplitude(array $channels): float
    {
        [, $amplitude, $denominator] = self::lightnessAndAmplitude($channels);
        $normalized = $amplitude->times(self::parse('0.0001'));
        $value = $normalized->toFloat();
        if (!is_finite($value)) {
            $scale = new self([-1 - array_key_last($denominator->digits) => 1]);

            return $normalized->times($scale)->toFloat() / $denominator->times($scale)->toFloat();
        }

        return $value / $denominator->toFloat();
    }

    private static function lightnessAndAmplitude(array $channels): array
    {
        // Keep a common denominator so saturation preserves the exact distance from white.
        [$saturation, $saturationUnit] = self::fraction($channels[1], self::PLACES);
        $extraPlaces = 3 * max(0, 1 + (array_key_last($saturation->digits) ?? -1));
        [$lightness, $lightnessUnit] = self::fraction($channels[2], self::PLACES + $extraPlaces);
        $distance = $lightness->lessThan($lightnessUnit->times(50))
            ? $lightness : $lightnessUnit->times(100)->minus($lightness);

        return [$lightness->times($saturationUnit), $saturation->times($distance), $saturationUnit->times($lightnessUnit)];
    }

    private function toFloat(): float
    {
        if ($this->digits === []) {
            return 0;
        }
        // Before borrowing, adjacent base-1000 digits with opposite signs can
        // cancel out in floating-point arithmetic even when the product is nonzero.
        $sign = $this->lessThan(0) ? -1 : 1;
        $borrow = 0;
        $sum = 0.0;
        $last = array_key_last($this->digits);
        for ($i = array_key_first($this->digits); $i <= $last; ++$i) {
            $digit = $sign * ($this->digits[$i] ?? 0) - $borrow;
            $borrow = $digit < 0 ? 1 : 0;
            $sum += ($digit + 1000 * $borrow) * 1000 ** $i;
        }

        return $sign * $sum;
    }

    public static function linearRoundsUp(string|ColorCalculation $channel, int $lower): bool
    {
        // Keep the fraction intact when comparing a linear channel with a midpoint. Multiply both sides by the
        // denominator before raising both sides to a power.
        [$linear, $unit] = self::fraction($channel);
        if (ColorCalculation::isPercentage($channel)) {
            $unit = $unit->times(100);
        }
        // The thresholds invert the sRGB transfer function at byte midpoints.
        // Raising both sides to the fifth power removes the 12/5 exponent.
        $midpoint = 2 * $lower + 1;
        if ($midpoint / 510 <= 0.04045) {
            return !$linear->times(510 * 1292)->lessThan($unit->times($midpoint * 100));
        }
        $left = $linear->power(5)->times((new self([510 * 1055]))->power(12));
        $right = (new self([$midpoint * 1000 + 510 * 55]))->power(12)->times($unit->power(5));

        return !$left->lessThan($right);
    }

    private function power(int $exponent): self
    {
        $value = $this;
        for ($i = 1; $i < $exponent; ++$i) {
            $value = $value->times($this);
        }

        return $value;
    }

    public static function hslRoundsUp(array $channels, int $offset, int $lower): bool
    {
        [$factor, $unit] = self::hueFactor($channels[0], $offset);
        [$lightness, $amplitude, $denominator] = self::lightnessAndAmplitude($channels);
        $scale = $unit->times(self::SCALE);
        $channel = $lightness->times($scale)->minus($amplitude->times($factor));

        return !$channel->times(255)->lessThan($scale->times($denominator)->times((2 * $lower + 1) * 50));
    }

    public static function hwbRoundsUp(array $channels, int $offset, int $lower): bool
    {
        [$white, $whiteUnit] = self::fraction($channels[1]);
        [$black, $blackUnit] = self::fraction($channels[2]);
        $denominator = $whiteUnit->times($blackUnit);
        $white = $white->times($blackUnit);
        $total = $white->minus($black->times($whiteUnit)->times(-1));
        $full = $denominator->times(100);
        if (!$total->lessThan($full)) {
            return !$white->times(510)->lessThan($total->times(2 * $lower + 1));
        }

        // Dividing the hue weight by 60 can force rounding before the byte comparison.
        [$factor, $unit] = self::hueFactor($channels[0], $offset, places: null);
        $weight = $unit->times(30)->minus($factor);
        $scale = $unit->times(60);
        $channel = $white->times($scale)->minus($total->minus($full)->times($weight));

        return !$channel->times(255)->lessThan($scale->times($denominator)->times((2 * $lower + 1) * 50));
    }

    private static function hueFactor(string|LengthScale $hue, int $offset, ?int $places = self::PLACES): array
    {
        // Keep the denominator through the byte comparison. Decimal rounding can move a fractional hue across
        // a color midpoint.
        if ($hue instanceof LengthScale) {
            $unit = new self([$hue->denominator]);
            $angle = new self([$hue->sign * $hue->numerator]);
        } else {
            $unit = new self([1]);
            $angle = self::angle($hue, $places);
        }
        $angle = $angle->minus($unit->times(-$offset));
        if ($angle->lessThan(0)) {
            $angle = $angle->minus($unit->times(-360));
        } elseif (!$angle->lessThan($unit->times(360))) {
            $angle = $angle->minus($unit->times(360));
        }

        $factor = match (true) {
            $angle->lessThan($unit->times(60)) => $unit->times(-30),
            $angle->lessThan($unit->times(120)) => $angle->minus($unit->times(90)),
            $angle->lessThan($unit->times(240)) => $unit->times(30),
            $angle->lessThan($unit->times(300)) => $unit->times(270)->minus($angle),
            default => $unit->times(-30),
        };

        return [$factor, $unit];
    }

    private static function angle(string $value, ?int $places = self::PLACES): self
    {
        if (str_ends_with($value, 'turn')) {
            $angle = self::parse(substr($value, 0, -4), 1, $places)->times(360);
        } elseif (str_ends_with($value, 'grad')) {
            $angle = self::parse(substr($value, 0, -4), 400, $places)->times(new self([-1 => 900]));
        } elseif (str_ends_with($value, 'rad')) {
            // Leave range reduction to sin() and cos(). With a rounded value of 2π,
            // the error grows with each full turn.
            $radians = self::number(substr($value, 0, -3));
            $angle = self::parse(sprintf('%.17h', rad2deg(atan2(sin($radians), cos($radians)))));
        } else {
            $angle = self::parse(str_ends_with($value, 'deg') ? substr($value, 0, -3) : $value, 360, $places);
        }

        return $angle->lessThan(0) ? $angle->minus(-360) : $angle;
    }

    private static function parts(string $value): array
    {
        $number = rtrim(ltrim($value, '+-'), '%');
        [$mantissa, $exponent] = array_pad(explode('e', $number), 2, '0');
        [$whole, $fraction] = array_pad(explode('.', $mantissa), 2, '');
        $digits = ltrim($whole.$fraction, '0');
        $point = strlen($digits) - strlen($fraction);

        return [rtrim($digits, '0'), $point, $exponent];
    }

    private static function parse(string $value, ?int $period = null, ?int $places = self::PLACES): self
    {
        if ($value === 'none') {
            return new self([0]);
        }
        [$digits, $point, $exponent] = self::parts($value);
        if ($digits === '') {
            return new self([0]);
        }
        $point = $places === null
            ? $point + intval($exponent)
            : intval(max(-324, min(309, $point + floatval($exponent))));
        if ($period !== null && $point > 0) {
            $whole = 0;
            for ($i = 0; $i < $point; ++$i) {
                $whole = ($whole * 10 + intval($digits[$i] ?? '0')) % $period;
            }
            $digits = $whole.substr($digits, $point);
            $point = strlen(strval($whole));
        }

        // Keep a nonzero tail beyond 36 decimal places so that
        // 50.000...01 - 50 stays positive.
        $limit = $places === null ? strlen($digits) : max(0, $point) + $places;
        if (strlen($digits) > $limit) {
            $tail = strspn($digits, '0', $limit) + $limit < strlen($digits);
            $digits = substr($digits, 0, $limit).($tail ? '1' : '');
        }
        $padding = (3 - $point % 3) % 3;
        $position = intdiv($point + $padding, 3) - 1;
        $sign = str_starts_with($value, '-') ? -1 : 1;
        $parts = [];
        foreach (str_split(str_repeat('0', $padding).$digits, 3) as $group) {
            $parts[$position--] = $sign * intval(str_pad($group, 3, '0'));
        }

        return new self($parts);
    }

    private function minus(self|int $other): self
    {
        $digits = $this->digits;
        foreach (is_int($other) ? [$other] : $other->digits as $i => $digit) {
            $digits[$i] = ($digits[$i] ?? 0) - $digit;
        }

        return new self($digits ?: [0]);
    }

    private function times(self|int $other): self
    {
        $digits = [];
        foreach (is_int($other) ? [$other] : $other->digits as $i => $a) {
            foreach ($this->digits as $j => $b) {
                $digits[$i + $j] = ($digits[$i + $j] ?? 0) + $a * $b;
            }
        }

        return new self($digits ?: [0]);
    }

    private function lessThan(self|int $value): bool
    {
        $digits = $value === 0 ? $this->digits : $this->minus($value)->digits;

        return $digits !== [] && $digits[array_key_last($digits)] < 0;
    }
}
