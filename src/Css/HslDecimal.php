<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final class HslDecimal
{
    public const int SCALE = 30 * 100;

    private array $digits = [];

    private function __construct(array $digits)
    {
        // Defer carries so intermediate base-1000 digits can be negative
        // during subtraction and multiplication.
        $carry = 0;
        $last = max(array_keys($digits));
        for ($i = min(array_keys($digits)); $i <= $last || $carry !== 0; ++$i) {
            $value = ($digits[$i] ?? 0) + $carry;
            $carry = intdiv($value, 1000);
            if ($value % 1000 !== 0) {
                $this->digits[$i] = $value % 1000;
            }
        }
    }

    public static function degrees(string $hue): float
    {
        return self::angle($hue)->toFloat();
    }

    public static function amplitude(array $channels): float
    {
        [, $amplitude] = self::lightnessAndAmplitude($channels);

        return $amplitude->toFloat();
    }

    private static function lightnessAndAmplitude(array $channels): array
    {
        $saturation = self::parse($channels[1]);
        // Converting lightness to a float before subtracting it from 100 can
        // round the difference to zero.
        $extraPlaces = 3 * max(0, 1 + (array_key_last($saturation->digits) ?? -1));
        $lightness = self::parse($channels[2], extraPlaces: $extraPlaces);
        $distance = $lightness->lessThan(50) ? $lightness : $lightness->minus(100)->times(-1);

        return [$lightness, $saturation->times($distance)];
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

    public static function roundsUp(array $channels, int $offset, int $lower): bool
    {
        $angle = self::angle($channels[0])->minus(-$offset);
        if (!$angle->lessThan(360)) {
            $angle = $angle->minus(360);
        }
        $factor = match (true) {
            $angle->lessThan(60) => new self([-30]),
            $angle->lessThan(120) => $angle->minus(90),
            $angle->lessThan(240) => new self([30]),
            $angle->lessThan(300) => $angle->minus(270)->times(-1),
            default => new self([-30]),
        };

        [$lightness, $amplitude] = self::lightnessAndAmplitude($channels);
        $channel = $lightness->times(self::SCALE)->minus($amplitude->times($factor));

        return !$channel->times(255)->lessThan((2 * $lower + 1) * 50 * self::SCALE);
    }

    private static function angle(string $value): self
    {
        if (str_ends_with($value, 'turn')) {
            $angle = self::parse(substr($value, 0, -4), 1)->times(360);
        } elseif (str_ends_with($value, 'grad')) {
            $angle = self::parse(substr($value, 0, -4), 400)->times(new self([-1 => 900]));
        } elseif (str_ends_with($value, 'rad')) {
            // Leave range reduction to sin() and cos(). With a rounded value of 2π,
            // the error grows with each full turn.
            $radians = floatval($value);
            $angle = self::parse(sprintf('%.17h', rad2deg(atan2(sin($radians), cos($radians)))));
        } else {
            $angle = self::parse(str_ends_with($value, 'deg') ? substr($value, 0, -3) : $value, 360);
        }

        return $angle->lessThan(0) ? $angle->minus(-360) : $angle;
    }

    private static function parse(string $value, ?int $period = null, int $extraPlaces = 0): self
    {
        if ($value === 'none') {
            return new self([0]);
        }
        $number = rtrim(ltrim($value, '+-'), '%');
        [$mantissa, $exponent] = array_pad(explode('e', $number), 2, '0');
        [$whole, $fraction] = array_pad(explode('.', $mantissa), 2, '');
        $digits = ltrim($whole.$fraction, '0');
        if ($digits === '') {
            return new self([0]);
        }
        $point = strlen($digits) - strlen($fraction) + floatval($exponent);
        $point = intval(max(-324, min(309, $point)));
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
        $limit = max(0, $point) + 36 + $extraPlaces;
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

    private function lessThan(int $value): bool
    {
        $digits = $value === 0 ? $this->digits : $this->minus($value)->digits;

        return $digits !== [] && $digits[array_key_last($digits)] < 0;
    }
}
