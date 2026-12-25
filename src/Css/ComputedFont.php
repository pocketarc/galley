<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;

final readonly class ComputedFont
{
    public int $lineHeightPx;
    private Length|int|string $inheritedHeight;

    private function __construct(
        public Font $face,
        public string $weight,
        public int $sizePx,
        Length|int|string $height,
        ?self $parent = null,
        ?self $root = null,
    ) {
        $this->lineHeightPx = match (true) {
            $height instanceof Length => $height->resolve(
                $sizePx,
                percentOf: $sizePx,
                lineHeightPx: $parent->lineHeightPx ?? Length::normalLineHeight(Length::INITIAL_FONT_SIZE),
                font: $face,
                rootFont: $root?->face,
                rootFontSizePx: $root?->sizePx,
                rootLineHeightPx: $root?->lineHeightPx,
            ),
            is_int($height) => $height,
            default => Length::normalLineHeight($sizePx),
        };
        // Children inherit a unitless line height as a multiplier and a length or percentage as the parent's computed pixel value.
        $this->inheritedHeight = $height instanceof Length && !$height->isNumber() ? $this->lineHeightPx : $height;
    }

    public static function root(array $style, Font $initial): self
    {
        [$face, $weight] = self::resolveFace($style, $initial, $initial->isBold() ? '700' : '400');
        $size = $style['font-size'][1] ?? null;
        $sizePx = $size instanceof FontSizeKeyword ? $size->pixels(Length::INITIAL_FONT_SIZE)
            : $size?->resolve(percentOf: Length::INITIAL_FONT_SIZE, font: $initial) ?? Length::INITIAL_FONT_SIZE;

        return new self($face, $weight, $sizePx, $style['line-height'][1] ?? 'normal');
    }

    public function child(array $style, self $root, string $prefix = ''): self
    {
        [$face, $weight] = self::resolveFace($style, $this->face, $this->weight, $prefix);
        // In font-size, local font-relative units use the parent's metrics. In line-height, only lh uses the parent's line height.
        $size = $style[$prefix.'font-size'][1] ?? null;
        $sizePx = match (true) {
            $size === null => $this->sizePx,
            $size instanceof FontSizeKeyword => $size->pixels($this->sizePx),
            default => $this->pixels($size, $root, $this->sizePx),
        };
        $height = $style[$prefix.'line-height'][1] ?? $this->inheritedHeight;
        if ($face === $this->face && $weight === $this->weight && $sizePx === $this->sizePx && $height === $this->inheritedHeight) {
            return $this;
        }

        return new self($face, $weight, $sizePx, $height, $this, $root);
    }

    private static function resolveFace(array $style, Font $parent, string $parentWeight, string $prefix = ''): array
    {
        $weight = FontWeight::resolve($style[$prefix.'font-weight'][1] ?? null, $parentWeight);
        $face = FontWeight::face($style[$prefix.'font-family'][1] ?? $parent, $weight);
        $styleName = $style[$prefix.'font-style'][1] ?? null;
        $slanted = $styleName === null ? $parent->isSlanted() : $styleName !== 'normal';

        return [$face->withSlant($slanted), $weight];
    }

    public function pixels(Length $length, self $root, ?int $percentOf = null, ?Paper $viewport = null): int
    {
        return $length->resolve($this->sizePx, $percentOf, $viewport, $this->lineHeightPx, $this->face,
            rootFont: $root->face, rootFontSizePx: $root->sizePx, rootLineHeightPx: $root->lineHeightPx);
    }
}
