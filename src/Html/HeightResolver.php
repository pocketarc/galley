<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Closure;
use PocketArc\Galley\Css\FirstPageHeight;

final readonly class HeightResolver
{
    public function __construct(public int $axes, private Closure $resolve) {}

    public function __invoke(string $name): FirstPageHeight
    {
        return ($this->resolve)($name);
    }
}
