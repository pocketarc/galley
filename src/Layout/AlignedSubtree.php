<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final readonly class AlignedSubtree
{
    public function __construct(public string $edge, public ?InlineBox $parent) {}
}
