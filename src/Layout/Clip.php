<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final readonly class Clip
{
    public function __construct(
        public int|float $left,
        public int|float $top,
        public int|float $right,
        public int|float $bottom,
    ) {}
}
