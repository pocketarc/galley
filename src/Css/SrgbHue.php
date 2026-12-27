<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final class SrgbHue
{
    public const array OFFSETS = [0, 240, 120];

    public static function coordinates(string $space, array $rgb): array
    {
        [$red, $green, $blue] = $rgb;
        $max = max($rgb);
        $min = min($rgb);
        $range = $max - $min;
        $hue = $range == 0 ? 0 : 60 * match ($max) {
            $red => ($green - $blue) / $range,
            $green => ($blue - $red) / $range + 2,
            default => ($red - $green) / $range + 4,
        };
        if ($hue < 0) {
            $hue += 360;
        }

        if ($space === 'hwb') {
            $white = $min / 255 * 100;
            $black = (255 - $max) / 255 * 100;

            return $white + $black >= 99.999 ? [$white, 100 - $white, null] : [$white, $black, $hue];
        }

        $lightness = ($min + $max) / 2;
        $distance = min($lightness, 255 - $lightness);
        $saturation = $distance == 0 ? 0 : $range / (2 * $distance) * 100;
        // Represent negative saturation in colors outside sRGB with a 180° hue rotation and positive
        // saturation.
        if ($saturation < 0) {
            $hue = fmod($hue + 180, 360);
            $saturation = -$saturation;
        }
        $lightness = $lightness / 255 * 100;

        return $saturation <= 0.001 ? [0, $lightness, null] : [$saturation, $lightness, $hue];
    }

    private static function hueFactor(float $hue, int $offset): float
    {
        $k = fmod($offset + $hue, 360);

        return max(-30, min($k - 90, 270 - $k, 30));
    }

    public static function hsl(array $values, ?array $channels = null): array
    {
        [$hue, $saturation, $lightness] = $values;
        // CSS HSL saturation can exceed 100% by enough to make even a tiny
        // difference from 100% lightness visible.
        $amplitude = $saturation > 100 && $channels !== null
            ? ColorDecimal::normalizedAmplitude($channels)
            : ($saturation / 100) * (min($lightness, 100 - $lightness) / 100);
        $rgb = [];
        foreach (self::OFFSETS as $offset) {
            $factor = self::hueFactor($hue, $offset) / 30;
            $rgb[] = $lightness / 100 - $amplitude * $factor;
        }

        return $rgb;
    }

    public static function hwb(array $values, bool $clip = true): array
    {
        [$hue, $white, $black] = $values;
        // The gray ratio and every hue mixture clip to the same endpoint here.
        // Large inputs of opposite signs can cancel to zero in floating point
        // even when their exact sum is nonzero.
        if ($clip && $white >= 100 && $black <= 0) {
            return [1, 1, 1];
        }
        if ($clip && $black >= 100 && $white <= 0) {
            return [0, 0, 0];
        }

        $halfTotal = $white / 2 + $black / 2;
        if ($halfTotal >= 50) {
            $gray = ($white / 2) / $halfTotal;
            if ($clip) {
                $gray = min(1, max(0, $gray));
            }

            return [$gray, $gray, $gray];
        }

        $rgb = [];
        foreach (self::OFFSETS as $offset) {
            $weight = (30 - self::hueFactor($hue, $offset)) / 60;
            $rgb[] = ((1 - $weight) * $white + $weight * (100 - $black)) / 100;
        }

        return $rgb;
    }
}
