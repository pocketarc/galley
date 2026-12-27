<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final readonly class Rectangle
{
    public function __construct(
        public string $color,
        public int|float $leftPx,
        public int|float $topPx,
        public int|float $widthPx,
        public int|float $heightPx,
    ) {}

    public function clipped(Clip $clip): ?self
    {
        $left = max($clip->left, $this->leftPx);
        $top = max($clip->top, $this->topPx);
        $right = min($clip->right, $this->leftPx + $this->widthPx);
        $bottom = min($clip->bottom, $this->topPx + $this->heightPx);

        return $left < $right && $top < $bottom
            ? new self($this->color, $left, $top, $right - $left, $bottom - $top)
            : null;
    }
}
