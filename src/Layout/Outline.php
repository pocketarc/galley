<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final readonly class Outline
{
    public function __construct(
        public int|float $leftPx,
        public int|float $topPx,
        public int|float $widthPx,
        public int|float $heightPx,
        public string $color,
        public int $thicknessPx,
        public int $offsetPx,
        public string $style,
        public ?Clip $clip = null,
    ) {}
}
