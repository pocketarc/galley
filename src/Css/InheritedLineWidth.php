<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class InheritedLineWidth
{
    public function __construct(public Length|LengthCalculation $length, public ComputedFont $font) {}
}
