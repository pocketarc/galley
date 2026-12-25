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
    private const array HELVETICA_BOLD_WINANSI = [
        32 => 278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278,
        48 => 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611,
        64 => 975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778,
        80 => 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556,
        96 => 333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611,
        112 => 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584,
    ];
    public const array TIMES_ROMAN_WINANSI = [
        32 => 250, 333, 408, 500, 500, 833, 778, 180, 333, 333, 500, 564, 250, 333, 250, 278,
        48 => 500, 500, 500, 500, 500, 500, 500, 500, 500, 500, 278, 278, 564, 564, 564, 444,
        64 => 921, 722, 667, 667, 722, 611, 556, 722, 722, 333, 389, 722, 611, 889, 722, 722,
        80 => 556, 722, 667, 556, 611, 722, 722, 944, 722, 722, 611, 333, 278, 333, 469, 500,
        96 => 333, 444, 500, 444, 500, 444, 333, 500, 500, 278, 278, 500, 278, 778, 500, 500,
        112 => 500, 500, 333, 389, 278, 500, 500, 722, 500, 500, 444, 480, 200, 480, 541,
    ];
    private const array TIMES_BOLD_WINANSI = [
        32 => 250, 333, 555, 500, 500, 1000, 833, 278, 333, 333, 500, 570, 250, 333, 250, 278,
        48 => 500, 500, 500, 500, 500, 500, 500, 500, 500, 500, 333, 333, 570, 570, 570, 500,
        64 => 930, 722, 667, 722, 722, 667, 611, 778, 778, 389, 500, 778, 667, 944, 722, 778,
        80 => 611, 778, 722, 556, 667, 722, 722, 1000, 722, 722, 667, 333, 278, 333, 581, 500,
        96 => 333, 500, 556, 444, 556, 444, 333, 500, 556, 278, 333, 556, 278, 833, 556, 500,
        112 => 556, 556, 444, 389, 333, 556, 500, 722, 500, 500, 444, 394, 220, 394, 520,
    ];

    public static function minimum(Font $font): int
    {
        return match ($font) {
            Font::Courier, Font::CourierBold => self::COURIER,
            Font::Helvetica => min(self::HELVETICA_WINANSI),
            Font::TimesRoman => min(self::TIMES_ROMAN_WINANSI),
            Font::HelveticaBold => min(self::HELVETICA_BOLD_WINANSI),
            Font::TimesBold => min(self::TIMES_BOLD_WINANSI),
        };
    }

    public static function advance(Font $font, string $glyph): int
    {
        return match ($font) {
            Font::Courier, Font::CourierBold => self::COURIER,
            Font::Helvetica => self::HELVETICA_WINANSI[ord($glyph)],
            Font::TimesRoman => self::TIMES_ROMAN_WINANSI[ord($glyph)],
            Font::HelveticaBold => self::HELVETICA_BOLD_WINANSI[ord($glyph)],
            Font::TimesBold => self::TIMES_BOLD_WINANSI[ord($glyph)],
        };
    }
}
