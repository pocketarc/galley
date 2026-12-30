<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final readonly class StructureGroup
{
    public function __construct(
        public int $id,
        public string $role,
        public ?self $parent,
    ) {}
}
