<?php

declare(strict_types=1);

namespace PocketArc\Galley;

final class GlyphWidths
{
    public const int COURIER = 600;
    public const array TIMES_ROMAN_WINANSI = [
        32 => 250, 333, 408, 500, 500, 833, 778, 180, 333, 333, 500, 564, 250, 333, 250, 278,
        48 => 500, 500, 500, 500, 500, 500, 500, 500, 500, 500, 278, 278, 564, 564, 564, 444,
        64 => 921, 722, 667, 667, 722, 611, 556, 722, 722, 333, 389, 722, 611, 889, 722, 722,
        80 => 556, 722, 667, 556, 611, 722, 722, 944, 722, 722, 611, 333, 278, 333, 469, 500,
        96 => 333, 444, 500, 444, 500, 444, 333, 500, 500, 278, 278, 500, 278, 778, 500, 500,
        112 => 500, 500, 333, 389, 278, 500, 500, 722, 500, 500, 444, 480, 200, 480, 541,
    ];

    public static function advance(Font $font, string $glyph): int
    {
        return match ($font) {
            Font::Courier => self::COURIER,
            Font::TimesRoman => self::TIMES_ROMAN_WINANSI[ord($glyph)],
        };
    }
}
