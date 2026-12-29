<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Font;

final class FontWeight
{
    public static function parse(string $value): ?string
    {
        if (in_array($value, ['normal', 'bold', 'bolder', 'lighter'], true)) {
            return $value;
        }
        if (!preg_match('/\A\+?(\d++(?:\.\d++)?|\.\d++)(?:e([+-]?\d++))?\z/i', $value, $parts)) {
            return null;
        }

        // A weight just above 500 is bold even if converting it to a float rounds it down to 500.
        [$whole, $fraction] = array_pad(explode('.', $parts[1], 2), 2, '');
        $digits = ltrim($whole.$fraction, '0');
        $point = strlen($digits) - strlen($fraction) + intval($parts[2] ?? '0');
        if ($digits === '' || $point < 1 || $point > 4) {
            return null;
        }
        $digits = rtrim($digits, '0');
        if ($point === 4) {
            return $digits === '1' ? '1000' : null;
        }

        return strlen($digits) <= $point ? str_pad($digits, $point, '0')
            : substr($digits, 0, $point).'.'.substr($digits, $point);
    }

    public static function resolve(?string $value, string $parent): string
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

    public static function face(Font $family, string $weight): Font
    {
        $whole = self::integerPart($weight);

        return $family->withBold($whole > 500 || ($whole === 500 && $weight !== '500'));
    }

    private static function integerPart(string $weight): int
    {
        return intval(substr($weight, 0, strspn($weight, '0123456789')));
    }
}
