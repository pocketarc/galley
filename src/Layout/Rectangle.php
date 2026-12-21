<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final readonly class Rectangle
{
    public function __construct(
        public string $color,
        public int $leftPx,
        public int $topPx,
        public int $widthPx,
        public int $heightPx,
    ) {}
}
