<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;
use PocketArc\Galley\Css\Color;

final readonly class BorderSide
{
    private function __construct(
        public Rectangle $bounds,
        public array $corners,
        public ?PatternedLine $pattern = null,
        public bool $vertical = false,
    ) {}

    public function clipped(Clip $clip): ?self
    {
        $bounds = $this->bounds->clipped($clip);

        // The renderer uses the original length and position to place each dot or dash.
        return $bounds === null ? null : new self($bounds, $this->corners, $this->pattern, $this->vertical);
    }

    public static function shapes(
        array $colors, array $widths, int|float $x, int|float $y, int|float $width, int|float $height, array $styles = [],
    ): Generator {
        foreach ($styles as $index => $style) {
            if (($style !== 'dotted' && $style !== 'dashed') || $widths[$index] === 0 || $colors[$index] === Color::TRANSPARENT) {
                continue;
            }
            // Paint each side separately to keep adjoining colors and patterns on their own sides of the
            // corner diagonal.
            $side = array_fill(0, 4, Color::TRANSPARENT);
            $side[$index] = $colors[$index];
            $colors[$index] = Color::TRANSPARENT;
            foreach (self::frame($side, $widths, $x, $y, $width, $height) as $shape) {
                $bounds = $shape instanceof self ? $shape->bounds : $shape;
                yield new self($bounds, $shape->corners ?? [], new PatternedLine($bounds, $style), $index % 2 === 1);
            }
        }

        $solid = $colors;
        foreach ($styles as $index => $style) {
            if ($style === 'double' && $widths[$index] > 0) {
                $solid[$index] = Color::TRANSPARENT;
            }
        }
        foreach (self::frame($solid, $widths, $x, $y, $width, $height) as $shape) {
            yield $shape;
        }
        if ($solid === $colors) {
            return;
        }

        // Both lines must meet the adjacent border along the same diagonal, even when that border is solid.
        $thirds = array_map(static fn (int $width) => $width / 3, $widths);
        [$top, $right, $bottom, $left] = $thirds;
        foreach ([0, 2] as $inset) {
            foreach (self::frame($colors, $thirds, $x + $inset * $left, $y + $inset * $top,
                $width - $inset * ($left + $right), $height - $inset * ($top + $bottom)) as $shape) {
                yield $shape;
            }
        }
    }

    private static function frame(
        array $colors, array $widths, int|float $x, int|float $y, int|float $width, int|float $height,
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
