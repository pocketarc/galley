<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class DecorationLine
{
    // Depth gives a line's position in the full stack. Layer gives its paint order among lines of the same type.
    public int $depth;

    public function __construct(
        public string $kind,
        public string $color,
        public ?int $offsetPx,
        public ?int $thicknessPx,
        public ?int $inlineSizePx,
        public int $risePx,
        public ?self $parent,
        public int $layer,
    ) {
        $this->depth = ($parent->depth ?? 0) + 1;
    }
}
