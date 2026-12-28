<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
use LogicException;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;

final class MediaValues
{
    private LengthScale $width;
    private LengthScale $height;

    public bool $usesViewport { get => isset($this->width); }

    public function __construct(public readonly Paper $paper, public readonly Font $font) {}

    public function viewportLength(LengthScale $scale, string $unit): ?Length
    {
        if (!isset($this->width)) {
            // Rounding the paper dimensions before subtracting the input margins, borders and padding can change
            // which media queries match.
            $paper = $this->paper;
            $this->width = $paper->exactWidthPx->plus(new LengthScale($paper->widthPx - $paper->printableWidthPx), -1)
                ?? throw new InvalidArgumentException(Length::PIXEL_ERROR);
            $this->height = $paper->exactHeightPx->plus(new LengthScale($paper->heightPx - $paper->printableHeightPx), -1)
                ?? throw new InvalidArgumentException(Length::PIXEL_ERROR);
        }
        $basis = match ($unit) {
            'vw' => $this->width,
            'vh' => $this->height,
            'vmin' => LengthScale::choose('min', [$this->width, $this->height]),
            'vmax' => LengthScale::choose('max', [$this->width, $this->height]),
            default => throw new LogicException($unit),
        };
        $pixels = $scale->multiply(1, 100)?->multiply($basis->numerator, $basis->denominator)
            ?? $scale->multiply($basis->numerator, $basis->denominator)?->multiply(1, 100);

        return $pixels === null ? null : Length::product($pixels, 'px', false);
    }
}
