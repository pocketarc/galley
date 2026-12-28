<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class InheritedLineLength
{
    public function __construct(public Length|LengthCalculation $length, public ComputedFont $font) {}
}
