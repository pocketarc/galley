<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final class PatternedLine
{
    public string $color { get => $this->bounds->color; }

    public function __construct(public readonly Rectangle $bounds, public readonly string $style) {}
}
