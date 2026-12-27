<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;

final class AspectRatio
{
    public static function compare(Paper $paper, string $value, Font $font): ?int
    {
        // A slash separates ratio components only when it is outside a function.
        $parts = [];
        foreach (Tokenizer::splitList($value, '/') as $part) {
            if (count($parts) === 2 || ($component = self::component($part, $font)) === null) {
                return null;
            }
            $parts[] = $component;
        }
        [$top, $topPlaces, $topDivisor, $topExponent] = $parts[0];
        [$bottom, $bottomPlaces, $bottomDivisor, $bottomExponent] = $parts[1] ?? ['1', 0, 1, '0'];
        // In aspect-ratio media queries, a zero denominator means infinity, even in 0/0.
        if ($bottom === '') {
            return -1;
        }
        if ($top === '') {
            return 1;
        }

        // The paper's aspect ratio and a nearby decimal limit can round to the same float.
        $width = $paper->exactWidthPx;
        $height = $paper->exactHeightPx;
        $left = self::product(self::product($bottom, $width->numerator), $height->denominator);
        $right = self::product(self::product($top, $height->numerator), $width->denominator);
        $left = self::product($left, $topDivisor);
        $right = self::product($right, $bottomDivisor);
        $shift = (strlen($left) - $bottomPlaces) - (strlen($right) - $topPlaces);

        return self::compareExponents($bottomExponent, $topExponent, $shift)
            ?: strcmp(rtrim($left, '0'), rtrim($right, '0'));
    }

    private static function component(string $number, Font $font): ?array
    {
        if (str_contains($number, '(')) {
            $value = CalculationParser::media($number, $font);
            if (!$value instanceof LengthScale) {
                return null;
            }
            // Calculated components have nonnegative ranges. Clamp each result after evaluating its full expression.
            return $value->sign < 0 || $value->numerator === 0 ? ['', 0, 1, '0']
                : [strval($value->numerator), 0, $value->denominator, '0'];
        }
        if (!preg_match('/\A[+-]?'.LengthScale::NUMBER.'\z/', $number)) {
            return null;
        }
        [$mantissa, $exponent] = array_pad(explode('e', strtolower(ltrim($number, '+-')), 2), 2, '0');
        [$whole, $fraction] = array_pad(explode('.', $mantissa, 2), 2, '');
        $digits = ltrim($whole.$fraction, '0');

        return $digits !== '' && $number[0] === '-' ? null : [$digits, strlen($fraction), 1, $exponent];
    }

    private static function compareExponents(string $left, string $right, int $shift): int
    {
        if ($left === $right) {
            return $shift <=> 0;
        }

        // Scientific-notation exponents may exceed PHP's integer range even when their difference fits.
        $leftSign = $left[0] === '-' ? -1 : 1;
        $rightSign = $right[0] === '-' ? -1 : 1;
        $left = ltrim($left, '+-0');
        $right = ltrim($right, '+-0');
        $sign = 0;
        for ($i = strlen($left) - 1, $j = strlen($right) - 1; $i >= 0 || $j >= 0; --$i, --$j) {
            if ($i >= 0) {
                $shift += $leftSign * (ord($left[$i]) - ord('0'));
            }
            if ($j >= 0) {
                $shift -= $rightSign * (ord($right[$j]) - ord('0'));
            }
            // The sign comes from the most significant nonzero remainder.
            $sign = ($shift % 10 <=> 0) ?: $sign;
            $shift = intdiv($shift, 10);
        }

        return ($shift <=> 0) ?: $sign;
    }

    private static function product(string $digits, int $factor): string
    {
        if ($factor === 1) {
            return $digits;
        }

        // A large denominator can overflow digit multiplication. Split the multiplier and carry into tens and units first.
        $tens = intdiv($factor, 10);
        $units = $factor % 10;
        $carry = 0;
        for ($i = strlen($digits) - 1; $i >= 0; --$i) {
            $digit = intval($digits[$i]);
            $last = $digit * $units + $carry % 10;
            $digits[$i] = strval($last % 10);
            $carry = $digit * $tens + intdiv($carry, 10) + intdiv($last, 10);
        }

        return $carry > 0 ? $carry.$digits : $digits;
    }
}
