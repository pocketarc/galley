<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final readonly class Ellipsis
{
    public const string GLYPH = "\x85";

    public function __construct(
        public int $offset,
        public int $prefixWidth,
        public int $advance,
        public int $width,
        public InlineBox $font,
        public string $color,
        public array $decorations,
    ) {}
}
