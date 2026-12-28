<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use LogicException;

final readonly class ExactViewport
{
    public function __construct(private LengthScale $width, private LengthScale $height) {}

    public function pixels(LengthScale $scale, string $unit): ?LengthScale
    {
        $basis = match ($unit) {
            'vw' => $this->width,
            'vh' => $this->height,
            'vmin' => LengthScale::choose('min', [$this->width, $this->height]),
            'vmax' => LengthScale::choose('max', [$this->width, $this->height]),
            default => throw new LogicException($unit),
        };
        // Dividing by 100 first can overflow the denominator of a tiny length.
        // Multiplying first can overflow the numerator of a precise sheet dimension.
        return $scale->multiply(1, 100)?->multiply($basis->numerator, $basis->denominator)
            ?? $scale->multiply($basis->numerator, $basis->denominator)?->multiply(1, 100);
    }
}
