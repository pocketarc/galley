<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final readonly class Ellipsis
{
    public function __construct(
        public string $text,
        public int $offset,
        public int $prefixWidth,
        public int $advance,
        public int $width,
        public InlineBox $font,
        public int $wordSpacingPx,
        public int $letterSpacingPx,
        public string $color,
        public array $decorations,
    ) {}
}
