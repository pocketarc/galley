<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

interface ComputedLength
{
    public function keys(): iterable;

    public function pixels(?int $basis, int $denominator = 1): int;
}
