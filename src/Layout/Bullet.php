<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Css\ListSymbol;

final readonly class Bullet
{
    public function __construct(public ListSymbol $symbol, public Rectangle $bounds, public ?Clip $clip = null) {}
}
