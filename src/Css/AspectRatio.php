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
        [$top, $topPlaces, $topDivisor] = $parts[0];
        [$bottom, $bottomPlaces, $bottomDivisor] = $parts[1] ?? ['1', 0, 1];
        // In aspect-ratio media queries, a zero denominator means infinity, even in 0/0.
        if ($bottom === '') {
            return -1;
        }
        if ($top === '') {
            return 1;
        }

        // The paper's aspect ratio and a nearby decimal limit can round to the same float.
        $left = self::product(self::product($bottom, $paper->widthPx), $topDivisor);
        $right = self::product(self::product($top, $paper->heightPx), $bottomDivisor);

        return (strlen($left) - $bottomPlaces <=> strlen($right) - $topPlaces)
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
            return $value->sign < 0 || $value->numerator === 0 ? ['', 0, 1]
                : [strval($value->numerator), 0, $value->denominator];
        }
        if (!preg_match('/\A[+-]?(?:\d++(?:\.\d++)?|\.\d++)\z/', $number)) {
            return null;
        }
        [$whole, $fraction] = array_pad(explode('.', ltrim($number, '+-'), 2), 2, '');
        $digits = ltrim($whole.$fraction, '0');

        return $digits !== '' && $number[0] === '-' ? null : [$digits, strlen($fraction), 1];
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
