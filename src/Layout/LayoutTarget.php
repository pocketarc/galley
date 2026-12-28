<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final class LayoutTarget
{
    public array $names = [];
    public bool $page = false;
    public bool $initial = false;
    public int $topPx = 0;
    public int $bottomPx = 0;

    public function __construct(public readonly string $key) {}
}
