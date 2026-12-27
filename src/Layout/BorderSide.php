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
        $outer = $inner = [];
        foreach ($styles as $index => $style) {
            if ($widths[$index] === 0 || $colors[$index] === Color::TRANSPARENT) {
                continue;
            }
            if (in_array($style, ['inset', 'outset', 'groove', 'ridge'], true)) {
                $raised = $style === 'outset' || $style === 'ridge';
                $light = $raised === ($index === 0 || $index === 3);
                $color = $colors[$index];
                if ($style === 'inset' || $style === 'outset') {
                    $colors[$index] = self::shade($color, $light);
                } else {
                    $outer[$index] = self::shade($color, $light);
                    $inner[$index] = self::shade($color, !$light);
                    $colors[$index] = Color::TRANSPARENT;
                }
                continue;
            }
            if ($style !== 'dotted' && $style !== 'dashed') {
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
        if ($outer !== []) {
            // Halve every side, including adjacent sides with different styles, so both bands follow the same
            // corner diagonal.
            $clear = array_fill(0, 4, Color::TRANSPARENT);
            foreach ([$outer, $inner] as $inset => $band) {
                foreach (self::frame($band + $clear, $widths, $x, $y, $width, $height, 2, $inset) as $shape) {
                    yield $shape;
                }
            }
        }
        if ($solid !== $colors) {
            // Both lines must meet the adjacent border along the same diagonal, even when that border is solid.
            foreach ([0, 2] as $inset) {
                foreach (self::frame($colors, $widths, $x, $y, $width, $height, 3, $inset) as $shape) {
                    yield $shape;
                }
            }
        }
    }

    private static function shade(string $color, bool $light): string
    {
        // Blend each color channel toward white or black so the two shades remain distinct for both black and
        // white borders.
        $target = $light ? 255 : 0;
        $shade = '';
        foreach (str_split(substr($color, 0, 6), 2) as $channel) {
            $shade .= sprintf('%02x', round((3 * hexdec($channel) + $target) / 4));
        }

        return $shade.substr($color, 6);
    }

    private static function frame(
        array $colors, array $widths, int|float $x, int|float $y, int|float $width, int|float $height,
        int $parts = 1, int $inset = 0,
    ): Generator {
        if ($parts > 1) {
            $widths = array_map(static fn (int $side) => $side / $parts, $widths);
        }
        [$top, $right, $bottom, $left] = $widths;
        $x += $inset * $left;
        $y += $inset * $top;
        $width -= $inset * ($left + $right);
        $height -= $inset * ($top + $bottom);
        [$topColor, $rightColor, $bottomColor, $leftColor] = $colors;
        $innerTop = $y + $top;
        $innerBottom = $y + $height - $bottom;
        $bands = [[$topColor, $y, $innerTop], [$bottomColor, $y + $height, $innerBottom]];
        foreach ($bands as [$color, $outer, $inner]) {
            if ($outer === $inner || $color === Color::TRANSPARENT) {
                continue;
            }
            $bounds = new Rectangle($color, $x, min($outer, $inner), $width, abs($inner - $outer));
            // Clip both sides to the corner diagonal when either side is translucent because overlapping sides
            // remain visible through the translucent side.
            $translucent = Color::hasTransparency($color);
            $start = $leftColor !== $color && ($translucent || Color::hasTransparency($leftColor)) ? $left : 0;
            $end = $rightColor !== $color && ($translucent || Color::hasTransparency($rightColor)) ? $right : 0;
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
