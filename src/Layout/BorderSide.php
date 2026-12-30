<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;

final readonly class BorderSide
{
    private function __construct(
        public string $color,
        public int|float $outerX,
        public int|float $innerX,
        public int $outerTop,
        public int $innerTop,
        public int $innerBottom,
        public int $outerBottom,
    ) {}

    public static function shapes(
        array $colors, array $widths, int|float $x, int $y, int $width, int $height,
    ): Generator {
        [$top, $right, $bottom, $left] = $widths;
        [$topColor, $rightColor, $bottomColor, $leftColor] = $colors;
        if ($top > 0) {
            yield new Rectangle($topColor, $x, $y, $width, $top);
        }
        if ($bottom > 0) {
            yield new Rectangle($bottomColor, $x, $y + $height - $bottom, $width, $bottom);
        }

        $innerTop = $y + $top;
        $innerBottom = $y + $height - $bottom;
        $sides = [[$leftColor, $x, $x + $left], [$rightColor, $x + $width, $x + $width - $right]];
        foreach ($sides as [$color, $outer, $inner]) {
            if ($outer === $inner) {
                continue;
            }
            // Without overlap, antialiasing can leave gaps along the diagonal joins.
            $outerTop = $color === $topColor ? $innerTop : $y;
            $outerBottom = $color === $bottomColor ? $innerBottom : $y + $height;
            if ($outerTop < $innerTop || $outerBottom > $innerBottom) {
                yield new self($color, $outer, $inner, $outerTop, $innerTop, $innerBottom, $outerBottom);
            } elseif ($innerTop < $innerBottom) {
                yield new Rectangle($color, min($outer, $inner), $innerTop, abs($inner - $outer), $innerBottom - $innerTop);
            }
        }
    }
}
