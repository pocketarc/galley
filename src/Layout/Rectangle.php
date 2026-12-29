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
}
