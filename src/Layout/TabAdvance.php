<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final readonly class TabAdvance
{
    public function __construct(
        public int $width,
        public int $adjustment,
    ) {}
}
