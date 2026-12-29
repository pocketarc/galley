<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final readonly class LineStyle
{
    public function __construct(
        public string $color,
        public InlineBox $font,
        public int $above,
        public int $below,
        public array $colorChanges = [],
        public array $languageChanges = [],
        public array $fontChanges = [],
        public array $decorationChanges = [],
        public array $sizeChanges = [],
        public array $riseChanges = [],
    ) {}

    public static function plain(string $color, InlineBox $base): self
    {
        return new self($color, $base, $base->above, $base->below);
    }
}
