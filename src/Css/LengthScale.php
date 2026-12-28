<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
use LogicException;

final readonly class LengthScale
{
    // The exponent marker must be followed by a digit, with an optional sign before it. The e in em and ex starts a unit.
    public const string NUMBER = '(?:\d++(?:\.\d++)?|\.\d++)(?:[eE][+-]?\d++)?';

    public function __construct(
        public int $numerator = 1,
        public int $denominator = 1,
        public int $sign = 1,
    ) {}

    public static function decimal(string $number): ?array
    {
        // Values on opposite sides of a pixel boundary must remain distinct.
        $end = strcspn($number, 'eE');
        [$whole, $fraction] = array_pad(explode('.', substr($number, 0, $end), 2), 2, '');
        if (!isset($number[$end])) {
            return [$whole, rtrim($fraction, '0')];
        }
        $digits = ltrim($whole.$fraction, '0');
        if ($digits === '') {
            return ['0', ''];
        }

        $exponent = substr($number, $end + 1);
        $magnitude = ltrim($exponent, '+-0');
        $shift = $magnitude === '' ? 0 : filter_var($magnitude, FILTER_VALIDATE_INT);
        // Leading or trailing zeros reduce the effective shift before padding.
        $limit = strlen(sprintf('%d', PHP_INT_MAX));
        if (!is_int($shift) || $shift > $end + $limit) {
            return null;
        }
        $point = strlen($digits) - strlen($fraction) + (str_starts_with($exponent, '-') ? -$shift : $shift);
        // A nonzero value smaller than the reciprocal of the largest integer has no whole-pixel representation.
        if ($point > $limit || $point < 1 - $limit) {
            return null;
        }

        $digits = rtrim($digits, '0');
        if ($point <= 0) {
            return ['0', str_repeat('0', -$point).$digits];
        }

        return [str_pad(substr($digits, 0, $point), $point, '0'), substr($digits, $point)];
    }

    public function by(string $number, bool $negative, bool $divide): ?self
    {
        $pieces = self::decimal($number);
        if ($pieces === null) {
            return null;
        }
        [$whole, $fraction] = $pieces;
        $digits = ltrim($whole.$fraction, '0');
        $value = $digits === '' ? 0 : filter_var($digits, FILTER_VALIDATE_INT);
        if (!is_int($value) || ($divide && $value === 0) || strlen($fraction) >= strlen(sprintf('%d', PHP_INT_MAX))) {
            return null;
        }
        $base = 10 ** strlen($fraction);

        return $divide ? $this->multiply($base, $value, $negative) : $this->multiply($value, $base, $negative);
    }

    public function multiply(int $top, int $bottom, bool $negative = false): ?self
    {
        if ($this->numerator === 0 || $top === 0) {
            return new self(0);
        }
        // Cancel common factors before multiplication to prevent intermediate overflow when the final result fits in an integer.
        $common = self::gcd($top, $bottom);
        $top = intdiv($top, $common);
        $bottom = intdiv($bottom, $common);
        $first = self::gcd($this->numerator, $bottom);
        $second = self::gcd($this->denominator, $top);
        $top = intdiv($top, $second);
        $bottom = intdiv($bottom, $first);
        $numerator = intdiv($this->numerator, $first);
        $denominator = intdiv($this->denominator, $second);
        if ($numerator > intdiv(PHP_INT_MAX, $top) || $denominator > intdiv(PHP_INT_MAX, $bottom)) {
            return null;
        }

        return new self($numerator * $top, $denominator * $bottom, $negative ? -$this->sign : $this->sign);
    }

    public function percentageOf(self $basis): ?self
    {
        // Dividing by 100 first can overflow the denominator for tiny lengths.
        // Multiplying first can overflow the numerator for precise sheet dimensions.
        return $this->multiply(1, 100)?->multiply($basis->numerator, $basis->denominator)
            ?? $this->multiply($basis->numerator, $basis->denominator)?->multiply(1, 100);
    }

    public function plus(self $other, int $sign): ?self
    {
        $common = self::gcd($this->denominator, $other->denominator);
        $left = intdiv($other->denominator, $common);
        $right = intdiv($this->denominator, $common);
        if ($this->denominator > intdiv(PHP_INT_MAX, $left)
            || $this->numerator > intdiv(PHP_INT_MAX, $left)
            || $other->numerator > intdiv(PHP_INT_MAX, $right)) {
            return null;
        }
        $a = $this->numerator * $left;
        $b = $other->numerator * $right;
        if ($this->sign === $other->sign * $sign && $a > PHP_INT_MAX - $b) {
            return null;
        }
        $numerator = $a * $this->sign + $b * $other->sign * $sign;
        $denominator = $this->denominator * $left;
        $factor = self::gcd(abs($numerator), $denominator);

        return new self(intdiv(abs($numerator), $factor), intdiv($denominator, $factor), $numerator < 0 ? -1 : 1);
    }

    public function rounded(): int
    {
        if ($this->denominator === 1) {
            return $this->sign * $this->numerator;
        }
        $integer = $this->stepped('nearest', new self()) ?? throw new InvalidArgumentException(Length::PIXEL_ERROR);

        return $integer->sign * $integer->numerator;
    }

    public function absolute(): self
    {
        return $this->sign < 0 ? new self($this->numerator, $this->denominator) : $this;
    }

    public function stepped(string $operator, self $step): ?self
    {
        if ($step->numerator === 0) {
            return null;
        }
        $ratio = $this->multiply($step->denominator, $step->numerator);
        if ($ratio === null) {
            return null;
        }
        $remainder = $ratio->numerator % $ratio->denominator;
        if ($remainder === 0) {
            return $operator === 'mod' || $operator === 'rem' ? new self(0) : $this;
        }

        $gap = $ratio->denominator - $remainder;
        $opposite = $this->sign !== $step->sign;
        if ($operator === 'mod') {
            return $step->multiply($opposite ? $gap : $remainder, $ratio->denominator);
        }
        if ($operator === 'rem') {
            return $step->multiply($remainder, $ratio->denominator, $opposite);
        }

        // Compare the remainder to the distance to the next multiple. Doubling the remainder could overflow.
        $away = match ($operator) {
            'nearest' => $remainder > $gap || ($remainder === $gap && $this->sign > 0),
            'up' => $this->sign > 0,
            'down' => $this->sign < 0,
            'to-zero' => false,
            default => throw new LogicException($operator),
        };
        $multiple = intdiv($ratio->numerator, $ratio->denominator) + ($away ? 1 : 0);

        return $step->multiply($multiple, 1, $opposite);
    }

    public static function choose(string $operator, array $values): self
    {
        if ($operator === 'clamp') {
            [$lower, $value, $upper] = $values;
            $bounded = $value->compare($upper) > 0 ? $upper : $value;

            return $bounded->compare($lower) < 0 ? $lower : $bounded;
        }
        $chosen = $values[0];
        $direction = $operator === 'min' ? -1 : 1;
        foreach ($values as $value) {
            if ($value->compare($chosen) === $direction) {
                $chosen = $value;
            }
        }

        return $chosen;
    }

    public function compare(self $other): int
    {
        if ($this->sign !== $other->sign) {
            return $this->sign <=> $other->sign;
        }
        // Cross-multiplication could overflow, so compare whole parts first and invert only the remainders.
        $direction = $this->sign;
        [$a, $b] = [$this->numerator, $this->denominator];
        [$c, $d] = [$other->numerator, $other->denominator];
        while (true) {
            $whole = intdiv($a, $b) <=> intdiv($c, $d);
            if ($whole !== 0) {
                return $direction * $whole;
            }
            $left = $a % $b;
            $right = $c % $d;
            if ($left === 0 || $right === 0) {
                return $direction * ($left <=> $right);
            }
            [$a, $b] = [$b, $left];
            [$c, $d] = [$d, $right];
            $direction = -$direction;
        }
    }

    private static function gcd(int $a, int $b): int
    {
        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        return $a;
    }
}
