<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final readonly class PatternedLine
{
    public function __construct(public Rectangle $bounds, public string $style) {}
}
