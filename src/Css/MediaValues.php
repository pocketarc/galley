<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;

final class MediaValues
{
    private ?ExactViewport $viewport = null;

    public bool $usesViewport { get => $this->viewport !== null; }

    public function __construct(public readonly Paper $paper, public readonly Font $font) {}

    public function viewportLength(LengthScale $scale, string $unit): ?Length
    {
        if ($this->viewport === null) {
            // Rounding the paper dimensions before subtracting the input margins, borders and padding can change
            // which media queries match.
            $paper = $this->paper;
            $width = $paper->exactWidthPx->plus(new LengthScale($paper->widthPx - $paper->printableWidthPx), -1)
                ?? throw new InvalidArgumentException(Length::PIXEL_ERROR);
            $height = $paper->exactHeightPx->plus(new LengthScale($paper->heightPx - $paper->printableHeightPx), -1)
                ?? throw new InvalidArgumentException(Length::PIXEL_ERROR);
            $this->viewport = new ExactViewport($width, $height);
        }
        $pixels = $this->viewport->pixels($scale, $unit);

        return $pixels === null ? null : Length::product($pixels, 'px', false);
    }
}
