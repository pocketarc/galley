<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use PocketArc\Galley\Css\ComputedFont;
use PocketArc\Galley\Css\ListSymbol;

final readonly class ListMarker
{
    public function __construct(
        public string|ListSymbol $content,
        public string $color,
        public ComputedFont $font,
        public bool $inside = false,
    ) {}
}
