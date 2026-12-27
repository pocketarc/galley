<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Font;

final class FontWeight
{
    public static function parse(string $value): string|LengthScale|null
    {
        if (in_array($value, ['normal', 'bold', 'bolder', 'lighter'], true)) {
            return $value;
        }
        if (str_contains($value, '(')) {
            $result = CalculationParser::parse($value, false);
            if (!$result instanceof LengthScale) {
                return null;
            }

            // The CSS font weight range applies to the final result, and individual terms may exceed it.
            $weight = LengthScale::choose('clamp', [new LengthScale(1), $result, new LengthScale(1000)]);

            return $weight->denominator === 1 ? sprintf('%d', $weight->numerator) : $weight;
        }
        if (!preg_match('/\A\+?('.LengthScale::NUMBER.')\z/', $value, $parts)) {
            return null;
        }

        // Literal weights outside 1 through 1000 remain invalid, including fractions just above 1000.
        $number = LengthScale::decimal($parts[1]);
        if ($number === null) {
            return null;
        }
        [$whole, $fraction] = $number;
        $whole = ltrim($whole, '0');
        if ($whole === '' || (strlen($whole) > 3 && ($whole !== '1000' || $fraction !== ''))) {
            return null;
        }

        return $fraction === '' ? $whole : $whole.'.'.$fraction;
    }

    public static function resolve(string|LengthScale|null $value, string|LengthScale $parent): string|LengthScale
    {
        if ($value === null) {
            return $parent;
        }

        // Relative weights depend on the parent's computed numeric weight because 700 and 900 map to the same bold face.
        $weight = self::integerPart($parent);

        return match ($value) {
            'normal' => '400',
            'bold' => '700',
            'bolder' => match (true) {
                $weight < 350 => '400',
                $weight < 550 => '700',
                $weight < 900 => '900',
                default => $parent,
            },
            'lighter' => match (true) {
                $weight < 100 => $parent,
                $weight < 550 => '100',
                $weight < 750 => '400',
                default => '700',
            },
            default => $value,
        };
    }

    public static function face(Font $family, string|LengthScale $weight): Font
    {
        // Fractional weights must remain exact because rounding can change face selection and line breaks.
        if ($weight instanceof LengthScale) {
            return $family->withBold($weight->compare(new LengthScale(500)) > 0);
        }
        $whole = self::integerPart($weight);

        return $family->withBold($whole > 500 || ($whole === 500 && $weight !== '500'));
    }

    private static function integerPart(string|LengthScale $weight): int
    {
        if ($weight instanceof LengthScale) {
            return intdiv($weight->numerator, $weight->denominator);
        }

        return intval(substr($weight, 0, strspn($weight, '0123456789')));
    }
}
