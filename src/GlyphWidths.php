<?php

declare(strict_types=1);

namespace PocketArc\Galley;

final class GlyphWidths
{
    public const int COURIER = 600;
    // WinAnsi maps 39 to quotesingle and 96 to grave. Adobe Standard Encoding maps both codes to curved single quotes.
    private const array HELVETICA_WINANSI = [
        32 => 278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
        48 => 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
        64 => 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
        80 => 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
        96 => 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556,
        112 => 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584,
    ];
    public const array TIMES_ROMAN_WINANSI = [
        32 => 250, 333, 408, 500, 500, 833, 778, 180, 333, 333, 500, 564, 250, 333, 250, 278,
        48 => 500, 500, 500, 500, 500, 500, 500, 500, 500, 500, 278, 278, 564, 564, 564, 444,
        64 => 921, 722, 667, 667, 722, 611, 556, 722, 722, 333, 389, 722, 611, 889, 722, 722,
        80 => 556, 722, 667, 556, 611, 722, 722, 944, 722, 722, 611, 333, 278, 333, 469, 500,
        96 => 333, 444, 500, 444, 500, 444, 333, 500, 500, 278, 278, 500, 278, 778, 500, 500,
        112 => 500, 500, 333, 389, 278, 500, 500, 722, 500, 500, 444, 480, 200, 480, 541,
    ];

    public static function minimum(Font $font): int
    {
        return match ($font) {
            Font::Courier => self::COURIER,
            Font::Helvetica => min(self::HELVETICA_WINANSI),
            Font::TimesRoman => min(self::TIMES_ROMAN_WINANSI),
        };
    }

    public static function advance(Font $font, string $glyph): int
    {
        return match ($font) {
            Font::Courier => self::COURIER,
            Font::Helvetica => self::HELVETICA_WINANSI[ord($glyph)],
            Font::TimesRoman => self::TIMES_ROMAN_WINANSI[ord($glyph)],
        };
    }
}
