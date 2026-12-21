<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;

final class Declarations
{
    private const array COLORS = [
        'black' => '000000', 'white' => 'ffffff', 'red' => 'ff0000',
        'green' => '008000', 'blue' => '0000ff', 'yellow' => 'ffff00',
    ];

    public static function parse(string $css, bool $page = false): array
    {
        $declarations = [];
        foreach (explode(';', $css) as $declaration) {
            $declaration = trim($declaration);
            if ($declaration === '') {
                continue;
            }
            if (!preg_match('/\A([a-z-]+)\s*:\s*([^!]+?)(?:\s*!\s*(important))?\z/i', $declaration, $parts)) {
                throw new InvalidArgumentException("Unsupported CSS declaration: {$declaration}.");
            }

            $name = strtolower($parts[1]);
            $value = strtolower(trim($parts[2]));
            $properties = $page ? self::page($name, $value) : self::element($name, $value);
            if ($properties === []) {
                throw new InvalidArgumentException("Unsupported CSS declaration: {$declaration}.");
            }
            foreach ($properties as $property => $parsed) {
                $declarations[] = [$property, $parsed, isset($parts[3])];
            }
        }

        return $declarations;
    }

    private static function page(string $name, string $value): array
    {
        if ($name === 'margin') {
            $margin = self::pixels($value);

            return $margin === null ? [] : ['margin' => $margin];
        }
        if ($name !== 'size') {
            return [];
        }

        $sides = preg_split('/\s+/', $value);
        $width = self::pixels($sides[0]);
        $height = self::pixels($sides[1] ?? $sides[0]);

        return count($sides) <= 2 && $width > 0 && $height > 0 ? ['size' => [$width, $height]] : [];
    }

    private static function element(string $name, string $value): array
    {
        if (in_array($name, ['break-before', 'break-after', 'break-inside'], true)) {
            $break = $value === 'avoid-page' ? PageBreak::Avoid : PageBreak::tryFrom($value);

            return $break === null || ($name === 'break-inside' && $break === PageBreak::Forced)
                ? [] : [$name => $break];
        }
        if ($name === 'print-color-adjust' && $value === 'exact') {
            return [$name => $value];
        }
        if ($name === 'background' || $name === 'background-color') {
            $color = self::color($value);

            return $color === null ? [] : ['background-color' => $color];
        }
        if ($name === 'border') {
            $parts = preg_split('/\s+|(?=#)/', $value, flags: PREG_SPLIT_NO_EMPTY);
            if (count($parts) !== 3 || !in_array('solid', $parts, true)) {
                return [];
            }
            $width = $color = null;
            foreach ($parts as $part) {
                $width ??= self::pixels($part);
                $color ??= self::color($part);
            }

            return $width === null || $color === null ? [] : ['border' => [$width, $color]];
        }
        if ($name === 'margin' || $name === 'padding') {
            $sides = preg_split('/\s+/', $value);
            $horizontal = self::pixels($sides[1] ?? $sides[0]);
            if (count($sides) > 2 || self::pixels($sides[0]) !== 0 || $horizontal === null) {
                return [];
            }

            return [$name.'-left' => $horizontal, $name.'-right' => $horizontal];
        }
        if (($name === 'width' || $name === 'height') && $value === 'auto') {
            return [$name => null];
        }
        $dimensions = ['width', 'height', 'min-height', 'margin-left', 'margin-right', 'padding-left', 'padding-right'];
        $pixels = self::pixels($value);

        return in_array($name, $dimensions, true) && $pixels !== null ? [$name => $pixels] : [];
    }

    private static function color(string $value): ?string
    {
        return preg_match('/\A#([0-9a-f]{6})\z/', $value, $hex) ? $hex[1] : self::COLORS[$value] ?? null;
    }

    private static function pixels(string $value): ?int
    {
        if ($value === '0') {
            return 0;
        }
        if (!preg_match('/\A(\d+)px\z/', $value, $number)) {
            return null;
        }

        $pixels = intval($number[1]);

        return $pixels <= 19200 ? $pixels : null;
    }
}
