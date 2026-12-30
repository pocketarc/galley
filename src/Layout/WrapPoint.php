<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Html\SpaceMode;
use PocketArc\Galley\Html\WrapMode;

final readonly class WrapPoint
{
    public function __construct(
        public int $end,
        public int $width,
        public InlineBox $font,
        public WrapMode $mode,
        public SpaceMode $spaces,
        public bool $skipSpace,
        public int $hangingLength,
        public int $finalSpacing,
    ) {}
}
