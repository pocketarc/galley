<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;

final readonly class InheritedLength extends LengthCalculation
{
    private LengthCalculation $length;

    public function __construct(Length|LengthCalculation $length, private ComputedFont $font)
    {
        $this->length = $length instanceof Length ? LengthSum::single($length) : $length;
        parent::__construct($this->length->hasPercentage);
    }

    public function calculationUnit(): ?string
    {
        return $this->length->calculationUnit();
    }

    public function containsPercentage(): bool
    {
        return $this->length->containsPercentage();
    }

    public function usesPageFont(): bool
    {
        return false;
    }

    public function usesViewport(): bool
    {
        return $this->length->usesViewport();
    }

    public function fractions(
        int $size, Font $face, int $lineHeight, ?ComputedFont $root, Paper|ExactViewport|null $viewport,
        bool $coefficient = false,
    ): ComputedFraction {
        return $this->length->fractions(
            $this->font->sizePx, $this->font->face, $this->font->lineHeightPx, $root, $viewport, $coefficient,
        );
    }
}
