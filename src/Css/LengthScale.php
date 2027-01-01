<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class LengthScale
{
    public function __construct(
        public int $numerator = 1,
        public int $denominator = 1,
        public int $sign = 1,
    ) {}

    public function by(string $number, bool $negative, bool $divide): ?self
    {
        $pieces = explode('.', $number, 2);
        $fraction = rtrim($pieces[1] ?? '', '0');
        $digits = ltrim($pieces[0].$fraction, '0') ?: '0';
        $limit = strlen(sprintf('%d', PHP_INT_MAX));
        if (strlen($fraction) >= $limit || strlen($digits) > $limit) {
            return null;
        }
        [$value] = sscanf($digits, '%d');
        if (!is_int($value) || sprintf('%d', $value) !== $digits || ($divide && $value === 0)) {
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
        // Cancel common factors before multiplying to avoid intermediate overflow when the reduced fraction fits in an integer.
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

    private static function gcd(int $a, int $b): int
    {
        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        return $a;
    }
}
