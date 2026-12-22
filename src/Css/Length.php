<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final class Length
{
    private const int MAX_PIXELS = 19200;
    private const int PIXELS_PER_INCH = 96;

    // At 96 px per inch, only multiples of 3 whole pixels convert to a
    // finite decimal in inches. Three pixels equal 0.03125 inches.
    private const int MAX_FRACTION_DIGITS = 5;

    public static function pixels(string $value): ?int
    {
        if ($value === '0') {
            return 0;
        }
        if (!preg_match('/\A(\d+|\d*\.\d+)(in|px)\z/', $value, $parts)) {
            return null;
        }

        $unit = $parts[2] === 'in' ? self::PIXELS_PER_INCH : 1;
        $number = explode('.', $parts[1]);
        $whole = intval($number[0]);
        $fraction = rtrim($number[1] ?? '', '0');
        if ($whole > self::MAX_PIXELS || strlen($fraction) > self::MAX_FRACTION_DIGITS) {
            return null;
        }

        $scale = 10 ** strlen($fraction);
        $numerator = intval($fraction) * $unit;
        if ($numerator % $scale !== 0) {
            return null;
        }

        $pixels = $whole * $unit + intdiv($numerator, $scale);

        return $pixels <= self::MAX_PIXELS ? $pixels : null;
    }
}
