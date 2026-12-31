<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use PocketArc\Galley\Css\ComputedFont;
use PocketArc\Galley\Css\ListSymbol;
use PocketArc\Galley\Css\TextTransform;
use PocketArc\Galley\Layout\StructureGroup;

final readonly class ListMarker
{
    public TextRun|ListSymbol $content;
    public bool $spaceAfter;

    public function __construct(
        string|ListSymbol $content,
        public string $color,
        public ComputedFont $font,
        TextTransform $transform,
        public bool $inside,
        public StructureGroup $group,
    ) {
        $this->spaceAfter = is_string($content) && str_ends_with($content, ' ');
        $this->content = $content instanceof ListSymbol ? $content
            : new TextRun($this->spaceAfter ? substr($content, 0, -1) : $content, $transform, $color);
    }
}
