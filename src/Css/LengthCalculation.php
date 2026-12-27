<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;

interface LengthCalculation
{
    public bool $hasPercentage { get; }

    public function containsPercentage(): bool;

    public function usesPageFont(): bool;

    public function usesViewport(): bool;

    public function fractions(int $size, Font $face, int $lineHeight, ?ComputedFont $root, ?Paper $viewport): ComputedFraction;

    public function compute(ComputedFont $font, ComputedFont $root, ?Paper $viewport): ComputedLength;

    public function fontPixels(int $size, Font $face, int $lineHeight, ?ComputedFont $root): int;

    public function pixels(ComputedFont $font, ComputedFont $root, ?int $percentOf, ?Paper $viewport): int;
}
