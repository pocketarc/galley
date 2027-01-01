<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final readonly class HorizontalRule
{
    public function __construct(public ?StructureGroup $group, public array $shapes) {}
}
