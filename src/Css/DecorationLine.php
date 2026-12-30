<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class DecorationLine
{
    public int $depth;

    public function __construct(
        public string $kind,
        public string $color,
        public ?int $offsetPx,
        public ?int $thicknessPx,
        public ?int $inlineSizePx,
        public int $risePx,
        public ?self $parent,
        public string $style = 'solid',
    ) {
        $this->depth = ($parent->depth ?? 0) + 1;
    }
}
