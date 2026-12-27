<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;
use PocketArc\Galley\Css\Color;

final readonly class BorderGroup
{
    private function __construct(
        private array $colors,
        private array $widths,
        private array $styles,
        private Clip $bounds,
        public Clip $visible,
        public ?string $alpha,
    ) {}

    public static function layers(
        array $colors, array $widths, int|float $x, int|float $y, int|float $width, int|float $height, array $styles,
    ): Generator {
        $painted = array_diff(array_intersect_key($colors, array_filter($widths)), [Color::TRANSPARENT]);
        $active = array_intersect_key($styles, $painted);
        if (count($painted) < 2 || !array_any($painted, Color::hasTransparency(...))
            || (count(array_unique($painted)) === 1 && array_diff($active, ['solid']) === [])) {
            yield from BorderSide::shapes($colors, $widths, $x, $y, $width, $height, $styles);
            return;
        }

        // Apply shared opacity once so overlapping edges do not become darker. If side opacities differ, use a
        // knockout group so each side blends independently with the background.
        $values = array_unique(array_map(static fn (string $color) => substr($color, 6), $painted));
        $alpha = count($values) === 1 ? $values[array_key_first($values)] : null;
        if ($alpha !== null) {
            foreach ($painted as $index => $color) {
                $colors[$index] = substr($color, 0, 6);
            }
        }
        $bounds = new Clip($x, $y, $x + $width, $y + $height);
        yield new self($colors, $widths, $styles, $bounds, $bounds, $alpha);
    }

    public function clipped(Clip $clip): ?self
    {
        $visible = new Clip(max($clip->left, $this->visible->left), max($clip->top, $this->visible->top),
            min($clip->right, $this->visible->right), min($clip->bottom, $this->visible->bottom));

        return $visible->left >= $visible->right || $visible->top >= $visible->bottom ? null
            : new self($this->colors, $this->widths, $this->styles, $this->bounds, $visible, $this->alpha);
    }

    public function shapes(int $pageHeight): Generator
    {
        $left = $this->bounds->left - $this->visible->left;
        $top = $this->bounds->top + $pageHeight - $this->visible->bottom;
        $clip = new Clip(0, $pageHeight - ($this->visible->bottom - $this->visible->top),
            $this->visible->right - $this->visible->left, $pageHeight);
        foreach (BorderSide::shapes($this->colors, $this->widths, $left, $top, $this->bounds->right - $this->bounds->left,
            $this->bounds->bottom - $this->bounds->top, $this->styles) as $shape) {
            $visible = $shape->clipped($clip);
            if ($visible !== null) {
                yield $visible;
            }
        }
    }
}
