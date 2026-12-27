<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use LogicException;

final class SrgbGamut
{
    private const float JND = 0.02;
    private const float EPSILON = 0.0001;

    public static function contrastColor(string $hex): string
    {
        $linear = array_map(static fn (string $byte): float => self::linear(hexdec($byte) / 255), str_split($hex, 2));
        [$red, $green, $blue] = $linear;
        $luminance = 0.2126 * $red + 0.7152 * $green + 0.0722 * $blue;
        if (($luminance + 0.05) / 0.05 < 4.5) {
            return 'ffffff';
        }
        if (1.05 / ($luminance + 0.05) < 4.5) {
            return Color::BLACK;
        }

        // Use Oklab lightness difference as the tie-breaker because both candidates can meet the 4.5:1 threshold.
        return self::toOklab($linear)[0] > 0.5 ? Color::BLACK : 'ffffff';
    }

    public static function map(array $rgb, callable $clip): ?string
    {
        // When clipping alone suffices, reuse the original channel strings
        // to distinguish exact ties from values just below them.
        if (self::contains($rgb)) {
            return $clip();
        }
        $linear = array_map(self::linear(...), $rgb);
        $finite = static fn (float $value): bool => is_finite($value);
        if (array_all($linear, $finite)) {
            $lab = self::toOklab($linear);
        } elseif (array_all($rgb, $finite)) {
            $lab = self::scaledOklab($rgb);
        } else {
            return null;
        }

        return self::mapOutsideGamut($linear, $lab, $clip);
    }

    public static function predefined(string $space, array $values): string
    {
        $rgb = self::toLinearSrgb($space, $values);
        $hex = self::mapLinear($rgb, self::bytes(...));
        if ($hex !== null) {
            return $hex;
        }

        // When conversion overflows, scale all three channels together to preserve the sign of Oklab lightness
        // because any nonzero lightness at this scale is outside the printable range.
        $scaled = self::toLinearSrgb($space, $values, max(array_map(abs(...), $values)));

        return self::toOklab($scaled)[0] > 0 ? 'ffffff' : Color::BLACK;
    }

    private static function toLinearSrgb(string $space, array $values, float $scale = 1): array
    {
        $channels = array_map(static fn (float $value): float => match ($space) {
            'display-p3' => self::linear($value, $scale),
            'a98-rgb' => self::signedPower($value / $scale, 563 / 256),
            'prophoto-rgb' => abs($value) <= 1 / 32
                ? $value / 16 * $scale ** -1.8 : self::signedPower($value / $scale, 1.8),
            // Use the BT.1886 display transfer function for Rec. 2020 to match CSS Color 4. Keep negative
            // channels signed until gamut mapping.
            'rec2020' => self::signedPower($value / $scale, 2.4),
            default => $value / $scale,
        }, $values);
        [$r, $g, $b] = $channels;
        // Matrix rounding can leave neutral colors with unequal RGB channels, giving them a strong HSL hue
        // near white.
        if (!str_starts_with($space, 'xyz') && $r === $g && $g === $b) {
            return $channels;
        }

        return match ($space) {
            'display-p3', 'display-p3-linear' => self::linearP3ToSrgb($channels),
            'xyz', 'xyz-d65' => self::fromXyz($channels),
            'xyz-d50' => self::fromD50($channels),
            'a98-rgb' => self::fromXyz([
                573536 / 994567 * $r + 263643 / 1420810 * $g + 187206 / 994567 * $b,
                591459 / 1989134 * $r + 6239551 / 9945670 * $g + 374412 / 4972835 * $b,
                53769 / 1989134 * $r + 351524 / 4972835 * $g + 4929758 / 4972835 * $b,
            ]),
            'prophoto-rgb' => self::fromD50([
                0.7977666449006423 * $r + 0.13518129740053308 * $g + 0.0313477341283922 * $b,
                0.2880748288194013 * $r + 0.711835234241873 * $g + 0.00008993693872564 * $b,
                0.8251046025104602 * $b,
            ]),
            'rec2020' => self::fromXyz([
                63426534 / 99577255 * $r + 20160776 / 139408157 * $g + 47086771 / 278816314 * $b,
                26158966 / 99577255 * $r + 472592308 / 697040785 * $g + 8267143 / 139408157 * $b,
                19567812 / 697040785 * $g + 295819943 / 278816314 * $b,
            ]),
            default => throw new LogicException($space),
        };
    }

    private static function signedPower(float $value, float $power): float
    {
        return ($value < 0 ? -1 : 1) * abs($value) ** $power;
    }

    // Combine the CSS Color 4 matrices for linear Display P3 to XYZ and XYZ to linear sRGB so neutral grays
    // remain equal across channels.
    private static function linearP3ToSrgb(array $rgb): array
    {
        [$red, $green, $blue] = $rgb;

        return [
            $red + 676809 / 3008840 * ($red - $green),
            $green + 5617931 / 133579120 * ($green - $red),
            $blue + 1323971 / 67420360 * ($blue - $red) + 1514763 / 19262960 * ($blue - $green),
        ];
    }

    public static function lab(array $values, bool $oklab): ?string
    {
        if ($values[0] <= 0) {
            return Color::BLACK;
        }
        if ($values[0] >= ($oklab ? 1 : 100)) {
            return 'ffffff';
        }
        $linear = $oklab ? self::fromOklab($values) : self::fromLab($values);

        // Gamut mapping must use the original Oklab coordinates to preserve hue and lightness
        // during RGB conversion and round-tripping.
        return self::mapLinear($linear, self::bytes(...), $oklab ? $values : null);
    }

    public static function mixCoordinates(string $space, array $rgb): array
    {
        if ($space === 'srgb') {
            return $rgb;
        }
        if ($space === 'hsl' || $space === 'hwb') {
            return SrgbHue::coordinates($space, $rgb);
        }
        if ($space === 'display-p3' && $rgb[0] === $rgb[1] && $rgb[1] === $rgb[2]) {
            return array_fill(0, 3, $rgb[0] / 255);
        }
        $linear = array_map(static fn (float $byte) => self::linear($byte / 255), $rgb);
        if ($space === 'srgb-linear') {
            return $linear;
        }
        if (in_array($space, Color::PREDEFINED, true)) {
            return self::toRgbSpace($space, $linear);
        }
        $ok = str_starts_with($space, 'ok');
        $lab = $ok ? self::toOklab($linear) : self::toLab($linear);
        if (str_ends_with($space, 'lab')) {
            return $lab;
        }
        [$lightness, $a, $b] = $lab;
        $chroma = hypot($a, $b);
        if ($chroma <= ($ok ? 0.000004 : 0.0015)) {
            return [$lightness, 0, null];
        }

        return [$lightness, $chroma, fmod(rad2deg(atan2($b, $a)) + 360, 360)];
    }

    public static function mixChannels(string $space, array $coordinates, ?array $channels = null): ?array
    {
        if ($space === 'hsl' || $space === 'hwb') {
            $values = [$coordinates[2] ?? 0, $coordinates[0], $coordinates[1]];
            $rgb = $space === 'hsl' ? SrgbHue::hsl($values, $channels) : SrgbHue::hwb($values, clip: false);
            $coordinates = array_map(static fn (float $value) => 255 * $value, $rgb);
            $space = 'srgb';
        }
        if ($space === 'display-p3' && $coordinates[0] === $coordinates[1] && $coordinates[1] === $coordinates[2]) {
            $coordinates = array_fill(0, 3, 255 * $coordinates[0]);
            $space = 'srgb';
        }
        if ($space === 'srgb') {
            return array_all($coordinates, static fn (float $value) => is_finite($value)) ? $coordinates : null;
        }
        if (str_ends_with($space, 'lch')) {
            $coordinates = self::polarToLab($coordinates[0], $coordinates[1], $coordinates[2] ?? 0);
        }
        $linear = match ($space) {
            'srgb-linear' => $coordinates,
            'oklab', 'oklch' => self::fromOklab($coordinates),
            'lab', 'lch' => self::fromLab($coordinates),
            default => self::toLinearSrgb($space, $coordinates),
        };

        // Preserve out-of-gamut channels in nested mixes until final paint.
        return array_all($linear, static fn (float $value) => is_finite($value))
            ? array_map(static fn (float $channel) => 255 * self::encoded($channel), $linear) : null;
    }

    public static function mixPaint(array $rgb): string
    {
        $encoded = array_map(static fn (float $byte) => $byte / 255, $rgb);

        return self::map($encoded, static fn () => self::bytes(self::clip($encoded))) ?? throw new LogicException();
    }

    private static function toRgbSpace(string $space, array $linear): array
    {
        [$x, $y, $z] = self::toXyz($linear);
        if ($space === 'xyz' || $space === 'xyz-d65') {
            return [$x, $y, $z];
        }
        if ($space === 'xyz-d50') {
            return self::toD50([$x, $y, $z]);
        }
        if ($space === 'prophoto-rgb') {
            [$x, $y, $z] = self::toD50([$x, $y, $z]);
        }
        $channels = match ($space) {
            'display-p3', 'display-p3-linear' => [
                446124 / 178915 * $x - 333277 / 357830 * $y - 72051 / 178915 * $z,
                -14852 / 17905 * $x + 63121 / 35810 * $y + 423 / 17905 * $z,
                11844 / 330415 * $x - 50337 / 660830 * $y + 316169 / 330415 * $z,
            ],
            'a98-rgb' => [
                1829569 / 896150 * $x - 506331 / 896150 * $y - 308931 / 896150 * $z,
                $linear[1],
                16779 / 1248040 * $x - 147721 / 1248040 * $y + 1266979 / 1248040 * $z,
            ],
            'prophoto-rgb' => [
                1.3457868816471583 * $x - 0.25557208737979464 * $y - 0.05110186497554526 * $z,
                -0.5446307051249019 * $x + 1.5082477428451468 * $y + 0.02052744743642139 * $z,
                1.2119675456389452 * $z,
            ],
            'rec2020' => [
                30757411 / 17917100 * $x - 6372589 / 17917100 * $y - 4539589 / 17917100 * $z,
                -19765991 / 29648200 * $x + 47925759 / 29648200 * $y + 467509 / 29648200 * $z,
                792561 / 44930125 * $x - 1921689 / 44930125 * $y + 42328811 / 44930125 * $z,
            ],
            default => throw new LogicException($space),
        };

        return array_map(static fn (float $v) => match ($space) {
            'display-p3' => self::encoded($v),
            'display-p3-linear' => $v,
            'a98-rgb' => self::signedPower($v, 256 / 563),
            'prophoto-rgb' => abs($v) < 1 / 512 ? 16 * $v : self::signedPower($v, 1 / 1.8),
            'rec2020' => self::signedPower($v, 1 / 2.4),
        }, $channels);
    }

    private static function toXyz(array $linear): array
    {
        [$r, $g, $b] = $linear;

        return [
            506752 / 1228815 * $r + 87881 / 245763 * $g + 12673 / 70218 * $b,
            87098 / 409605 * $r + 175762 / 245763 * $g + 12673 / 175545 * $b,
            7918 / 409605 * $r + 87881 / 737289 * $g + 1001167 / 1053270 * $b,
        ];
    }

    private static function toD50(array $xyz): array
    {
        [$x, $y, $z] = $xyz;

        return [
            1.0479297925449969 * $x + 0.022946870601609652 * $y - 0.05019226628920524 * $z,
            0.02962780877005599 * $x + 0.9904344267538799 * $y - 0.017073799063418826 * $z,
            -0.009243040646204504 * $x + 0.015055191490298152 * $y + 0.7518742814281371 * $z,
        ];
    }

    private static function toLab(array $linear): array
    {
        // Adapt sRGB's D65 white point to D50 before converting XYZ to Lab.
        [$x, $y, $z] = self::toD50(self::toXyz($linear));
        $d50 = [$x * (0.3585 / 0.3457), $y, $z * (0.3585 / 0.2958)];
        [$fx, $fy, $fz] = array_map(static fn (float $v) =>
            $v > 216 / 24389 ? self::cubeRoot($v) : (24389 / 27 * $v + 16) / 116, $d50);

        return [116 * $fy - 16, 500 * ($fx - $fy), 200 * ($fy - $fz)];
    }

    public static function polarToLab(float $lightness, float $chroma, float $hue): array
    {
        // Quarter-turn hues must use exact axis coordinates.
        return match ($hue) {
            0.0, 360.0 => [$lightness, $chroma, 0],
            90.0 => [$lightness, 0, $chroma],
            180.0 => [$lightness, -$chroma, 0],
            270.0 => [$lightness, 0, -$chroma],
            default => [$lightness, $chroma * cos(deg2rad($hue)), $chroma * sin(deg2rad($hue))],
        };
    }

    private static function fromLab(array $lab): array
    {
        [$lightness, $a, $b] = $lab;
        $y = $lightness / 116;
        $inverse = static fn (float $v): float => $v > 8 / 116
            ? ($v + 16 / 116) ** 3 : $v * 116 * 27 / 24389;
        if ($a == 0 && $b == 0) {
            return array_fill(0, 3, $inverse($y));
        }
        $x = $inverse($y + $a / 500) * (0.3457 / 0.3585);
        $z = $inverse($y - $b / 200) * (0.2958 / 0.3585);

        return self::fromD50([$x, $inverse($y), $z]);
    }

    private static function fromD50(array $xyz): array
    {
        [$x, $y, $z] = $xyz;

        // Lab, ProPhoto RGB and XYZ D50 share a D50 white point. Use the Bradford transform to adapt the D50
        // white point to D65 for sRGB.
        return self::fromXyz([
            0.955473421488075 * $x - 0.02309845494876471 * $y + 0.06325924320057072 * $z,
            -0.0283697093338637 * $x + 1.0099953980813041 * $y + 0.021041441191917323 * $z,
            0.012314014864481998 * $x - 0.020507649298898964 * $y + 1.330365926242124 * $z,
        ]);
    }

    private static function fromXyz(array $xyz): array
    {
        [$x, $y, $z] = $xyz;

        return [
            12831 / 3959 * $x - 329 / 214 * $y - 1974 / 3959 * $z,
            -851781 / 878810 * $x + 1648619 / 878810 * $y + 36519 / 878810 * $z,
            705 / 12673 * $x - 2585 / 12673 * $y + 705 / 667 * $z,
        ];
    }

    public static function mapLinear(array $linear, callable $toBytes, ?array $oklab = null): ?string
    {
        if (!array_all($linear, static fn (float $value): bool => is_finite($value))) {
            return null;
        }
        $clip = static fn () => $toBytes(array_map(self::encoded(...), self::clip($linear)));

        return self::contains($linear) ? $clip() : self::mapOutsideGamut($linear, $oklab ?? self::toOklab($linear), $clip);
    }

    private static function mapOutsideGamut(array $linear, array $lab, callable $clip): ?string
    {
        [$lightness, $a, $b] = $lab;
        if ($lightness >= 1) {
            return 'ffffff';
        }
        if ($lightness <= 0) {
            return '000000';
        }
        $clipped = self::clip($linear);
        if (self::difference($lab, self::toOklab($clipped)) < self::JND) {
            return $clip();
        }

        // Chroma reduction must preserve lightness and hue (CSS Color 4 §14.2.2).
        $chroma = hypot($a, $b);
        $low = 0;
        $high = $chroma;
        $lowInGamut = true;
        while ($high - $low > self::EPSILON) {
            $middle = ($low + $high) / 2;
            $scale = $middle / $chroma;
            $candidate = [$lightness, $a * $scale, $b * $scale];
            $linear = self::fromOklab($candidate);
            if ($lowInGamut && self::contains($linear)) {
                $low = $middle;
                continue;
            }
            $clipped = self::clip($linear);
            $difference = self::difference($candidate, self::toOklab($clipped));
            if ($difference >= self::JND) {
                $high = $middle;
            } elseif (self::JND - $difference < self::EPSILON) {
                break;
            } else {
                $lowInGamut = false;
                $low = $middle;
            }
        }

        return self::bytes(array_map(self::encoded(...), $clipped));
    }

    private static function bytes(array $encoded): string
    {
        $bytes = array_map(static fn (float $value) => round($value * 255), $encoded);

        return sprintf('%02x%02x%02x', ...$bytes);
    }

    private static function contains(array $rgb): bool
    {
        return array_all($rgb, static fn (float $value): bool => $value >= 0 && $value <= 1);
    }

    private static function clip(array $rgb): array
    {
        return array_map(static fn (float $channel): float => min(1, max(0, $channel)), $rgb);
    }

    private static function difference(array $first, array $second): float
    {
        return sqrt(($first[0] - $second[0]) ** 2 + ($first[1] - $second[1]) ** 2 + ($first[2] - $second[2]) ** 2);
    }

    private static function scaledOklab(array $rgb): array
    {
        $scale = max(array_map(abs(...), $rgb));
        $linear = array_map(static fn (float $value): float => self::linear($value, $scale), $rgb);

        // Oklab's cube roots reduce the exponent on the shared scale
        // factor from 2.4 to 2.4 / 3.
        $restore = $scale ** (2.4 / 3);

        return array_map(static fn (float $value): float => $value * $restore, self::toOklab($linear));
    }

    private static function linear(float $channel, float $scale = 1): float
    {
        if (abs($channel) <= 0.04045) {
            return $channel / 12.92 * $scale ** -2.4;
        }

        return ($channel < 0 ? -1 : 1) * ((abs($channel) + 0.055) / 1.055 / $scale) ** 2.4;
    }

    private static function encoded(float $channel): float
    {
        // Applying the sRGB transfer formula to 1 can produce a value slightly below 1, and mixing it with
        // black can round a channel to 127 instead of 128.
        if (abs($channel) === 1.0) {
            return $channel;
        }
        if (abs($channel) <= 0.0031308) {
            return $channel * 12.92;
        }

        return ($channel < 0 ? -1 : 1) * (1.055 * abs($channel) ** (1 / 2.4) - 0.055);
    }

    private static function cubeRoot(float $number): float
    {
        return ($number < 0 ? -1 : 1) * abs($number) ** (1 / 3);
    }

    // Oklab conversion matrices from https://bottosson.github.io/posts/oklab/
    private static function toOklab(array $linear): array
    {
        [$red, $green, $blue] = $linear;
        $l = self::cubeRoot(0.4122214708 * $red + 0.5363325363 * $green + 0.0514459929 * $blue);
        $m = self::cubeRoot(0.2119034982 * $red + 0.6806995451 * $green + 0.1073969566 * $blue);
        $s = self::cubeRoot(0.0883024619 * $red + 0.2817188376 * $green + 0.6299787005 * $blue);

        return [
            0.2104542553 * $l + 0.7936177850 * $m - 0.0040720468 * $s,
            1.9779984951 * $l - 2.4285922050 * $m + 0.4505937099 * $s,
            0.0259040371 * $l + 0.7827717662 * $m - 0.8086757660 * $s,
        ];
    }

    private static function fromOklab(array $lab): array
    {
        [$lightness, $a, $b] = $lab;
        if ($a == 0 && $b == 0) {
            return array_fill(0, 3, $lightness ** 3);
        }
        $l = ($lightness + 0.3963377774 * $a + 0.2158037573 * $b) ** 3;
        $m = ($lightness - 0.1055613458 * $a - 0.0638541728 * $b) ** 3;
        $s = ($lightness - 0.0894841775 * $a - 1.2914855480 * $b) ** 3;

        return [
            4.0767416621 * $l - 3.3077115913 * $m + 0.2309699292 * $s,
            -1.2684380046 * $l + 2.6097574011 * $m - 0.3413193965 * $s,
            -0.0041960863 * $l - 0.7034186147 * $m + 1.7076147010 * $s,
        ];
    }
}
