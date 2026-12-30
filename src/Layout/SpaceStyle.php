<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Html\SpaceMode;

final readonly class SpaceStyle
{
    public function __construct(
        public SpaceMode $mode = SpaceMode::Collapse,
        public Length|int|null $tabSize = null,
    ) {}
}
