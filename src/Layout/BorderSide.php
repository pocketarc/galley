<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;
use PocketArc\Galley\Css\Color;

final readonly class BorderSide
{
    private function __construct(public Rectangle $bounds, public array $corners) {}

    public static function shapes(
        array $colors, array $widths, int|float $x, int $y, int $width, int $height,
    ): Generator {
        [$top, $right, $bottom, $left] = $widths;
        [$topColor, $rightColor, $bottomColor, $leftColor] = $colors;
        $innerTop = $y + $top;
        $innerBottom = $y + $height - $bottom;
        $start = $leftColor === Color::TRANSPARENT ? $left : 0;
        $end = $rightColor === Color::TRANSPARENT ? $right : 0;
        $bands = [[$topColor, $y, $innerTop], [$bottomColor, $y + $height, $innerBottom]];
        foreach ($bands as [$color, $outer, $inner]) {
            if ($outer === $inner || $color === Color::TRANSPARENT) {
                continue;
            }
            $bounds = new Rectangle($color, $x, min($outer, $inner), $width, abs($inner - $outer));
            if ($start === 0 && $end === 0) {
                yield $bounds;
            } else {
                yield new self($bounds, [
                    [$x, $outer], [$x + $start, $inner], [$x + $width - $end, $inner], [$x + $width, $outer],
                ]);
            }
        }

        $sides = [[$leftColor, $x, $x + $left], [$rightColor, $x + $width, $x + $width - $right]];
        foreach ($sides as [$color, $outer, $inner]) {
            if ($outer === $inner || $color === Color::TRANSPARENT) {
                continue;
            }
            // Without overlap, antialiasing can leave gaps along the diagonal joins.
            $outerTop = $color === $topColor ? $innerTop : $y;
            $outerBottom = $color === $bottomColor ? $innerBottom : $y + $height;
            if ($outerBottom <= $outerTop) {
                continue;
            }
            $bounds = new Rectangle($color, min($outer, $inner), $outerTop, abs($inner - $outer), $outerBottom - $outerTop);
            if ($outerTop === $innerTop && $outerBottom === $innerBottom) {
                yield $bounds;
            } else {
                yield new self($bounds, [
                    [$outer, $outerTop], [$inner, $innerTop], [$inner, $innerBottom], [$outer, $outerBottom],
                ]);
            }
        }
    }
}
