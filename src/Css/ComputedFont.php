<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;

final readonly class ComputedFont
{
    public int $lineHeightPx;
    private Length|int|string $inheritedHeight;

    private function __construct(
        private Font $initial,
        public Font $face,
        public string $style,
        public string|LengthScale $weight,
        public int $sizePx,
        Length|LengthCalculation|int|string $height,
        ?self $parent = null,
        ?self $root = null,
        ?Paper $viewport = null,
    ) {
        Length::checkFontSize($sizePx);
        if ($height instanceof LengthCalculation) {
            $height = $height->fontPixels(
                $sizePx, $face, $parent->lineHeightPx ?? Length::normalLineHeight(Length::INITIAL_FONT_SIZE), $root, $viewport,
            );
        }
        $this->lineHeightPx = match (true) {
            $height instanceof Length => $height->resolve(
                $sizePx,
                percentOf: $sizePx,
                paper: $viewport,
                lineHeightPx: $parent->lineHeightPx ?? Length::normalLineHeight(Length::INITIAL_FONT_SIZE),
                font: $face,
                rootFont: $root?->face,
                rootFontSizePx: $root?->sizePx,
                rootLineHeightPx: $root?->lineHeightPx,
            ),
            is_int($height) => $height,
            default => Length::normalLineHeight($sizePx),
        };
        if ($this->lineHeightPx < 1) {
            throw new InvalidArgumentException('Line-height values must be between 1 and 19200 pixels.');
        }
        // A unitless `line-height` value remains a multiplier when inherited. Length and percentage values are inherited as computed pixel values.
        $this->inheritedHeight = $height instanceof Length && !$height->isNumber() ? $this->lineHeightPx : $height;
    }

    public static function root(array $style, Font $initial): self
    {
        [$face, $slant, $weight, $size, $height] = self::resolve($style, $initial);
        $base = Length::INITIAL_FONT_SIZE;
        $sizePx = match (true) {
            $size === null => $base,
            $size instanceof FontSizeKeyword => $size->pixels($base),
            $size instanceof LengthCalculation => $size->fontPixels($base, $initial, Length::normalLineHeight($base), null),
            default => $size->resolve(percentOf: $base, font: $initial),
        };

        return new self($initial, $face, $slant, $weight, $sizePx, $height);
    }

    public function child(array $style, self $root, string $prefix = '', ?Paper $viewport = null): self
    {
        [$face, $slant, $weight, $size, $height] = self::resolve($style, $this->initial, $this, $prefix);
        // In font-size, local font-relative units use the parent's metrics. In line-height, only lh uses the parent's line height.
        $sizePx = match (true) {
            $size === null => $this->sizePx,
            $size instanceof FontSizeKeyword => $size->pixels($this->sizePx),
            $size instanceof LengthCalculation => $size->pixels($this, $root, $this->sizePx, $viewport),
            default => $this->pixels($size, $root, $this->sizePx, $viewport),
        };
        if ($face === $this->face && $slant === $this->style && $weight === $this->weight
            && $sizePx === $this->sizePx && $height === $this->inheritedHeight) {
            return $this;
        }

        return new self($this->initial, $face, $slant, $weight, $sizePx, $height, $this, $root, $viewport);
    }

    private static function resolve(array $style, Font $initial, ?self $parent = null, string $prefix = ''): array
    {
        $values = [];
        foreach (Declarations::FONT_LONGHANDS as $name) {
            $value = $style[$prefix.$name][1] ?? null;
            // At the root, inherit uses the CSS initial value regardless of the
            // caller's font settings.
            if ($value === 'initial' || ($parent === null && $value === 'inherit')) {
                $value = match ($name) {
                    'font-family' => $initial,
                    'font-size' => FontSizeKeyword::Medium,
                    default => 'normal',
                };
            }
            $values[$name] = $value === 'inherit' ? null : $value;
        }
        $slant = $values['font-style'] ?? $parent->style ?? ($initial->isSlanted() ? 'italic' : 'normal');
        $weight = FontWeight::resolve($values['font-weight'], $parent->weight ?? ($initial->isBold() ? '700' : '400'));
        $face = FontWeight::face($values['font-family'] ?? $parent->face ?? $initial, $weight);
        $height = $values['line-height'] ?? $parent->inheritedHeight ?? 'normal';

        return [$face->withSlant($slant !== 'normal'), $slant, $weight, $values['font-size'], $height];
    }

    public function pixels(Length $length, self $root, ?int $percentOf = null, ?Paper $viewport = null): int
    {
        return $length->resolve($this->sizePx, $percentOf, $viewport, $this->lineHeightPx, $this->face,
            rootFont: $root->face, rootFontSizePx: $root->sizePx, rootLineHeightPx: $root->lineHeightPx);
    }
}
