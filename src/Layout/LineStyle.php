<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Font;

final readonly class LineStyle
{
    public function __construct(
        public string $color,
        public Font $font,
        public array $colorChanges = [],
        public array $languageChanges = [],
        public array $fontChanges = [],
        public array $decorationChanges = [],
    ) {}
}
