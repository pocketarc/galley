<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;

abstract readonly class LengthCalculation
{
    protected function __construct(public bool $hasPercentage)
    {
    }

    abstract public function calculationUnit(): ?string;

    protected static function commonUnit(array $values): ?string
    {
        $unit = null;
        foreach ($values as $value) {
            $next = $value->calculationUnit();
            if ($next === null || ($unit !== null && $unit !== $next)) {
                return null;
            }
            $unit = $next;
        }

        return $unit;
    }

    abstract public function containsPercentage(): bool;

    abstract public function usesPageFont(): bool;

    abstract public function usesViewport(): bool;

    abstract public function fractions(
        int $size, Font $face, int $lineHeight, ?ComputedFont $root, Paper|ExactViewport|null $viewport,
        bool $coefficient = false,
    ): ComputedFraction;

    public function compute(ComputedFont $font, ComputedFont $root, ?Paper $viewport): ComputedLength
    {
        return $this->fractions($font->sizePx, $font->face, $font->lineHeightPx, $root, $viewport);
    }

    public function fontPixels(int $size, Font $face, int $lineHeight, ?ComputedFont $root, ?Paper $viewport = null): int
    {
        return $this->fractions($size, $face, $lineHeight, $root, $viewport)->pixels($size);
    }

    public function pixels(ComputedFont $font, ComputedFont $root, ?int $percentOf, ?Paper $viewport): int
    {
        return $this->compute($font, $root, $viewport)->pixels($percentOf);
    }
}
