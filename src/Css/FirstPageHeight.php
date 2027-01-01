<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
use PocketArc\Galley\Html\BlockHeight;
use WeakMap;

final readonly class FirstPageHeight
{
    private const int PROJECTION_LIMIT = 8;

    private ?WeakMap $projections;
    private int $projectionAxes;

    public function __construct(
        public int|LengthScale $height,
        public bool $checkBorders = false,
        private ?self $parent = null,
        private array $values = [],
        private array $viewportLengths = [],
        public ?InvalidArgumentException $deferredError = null,
        public array $borderValidators = [],
    ) {
        $this->projections = $checkBorders ? new WeakMap() : null;
        $axes = $parent->projectionAxes ?? 0;
        foreach ($viewportLengths as $length) {
            $axes |= $length->viewportAxes();
        }
        $this->projectionAxes = $checkBorders && $values === [] ? Length::VIEWPORT_HEIGHT : $axes;
    }

    public static function forBlock(
        array $values, ?self $parent, array $viewportLengths, bool $viewportBorder,
        ?InvalidArgumentException $deferredError = null, array $borderValidators = [],
    ): self {
        $heights = self::resolvedHeights($values, $parent, $deferredError);
        $property = BlockHeight::heightProperty(array_map(self::pixels(...), $heights));
        $height = $heights['height'] === null ? 0 : $heights[$property];
        if (($values['box-sizing'] ?? null) === 'border-box') {
            foreach (['top', 'bottom'] as $side) {
                $height = self::remainingHeight($height, $values['padding-'.$side] ?? 0);
                $height = self::remainingHeight($height, $values['border-'.$side.'-width'] ?? 0);
            }
        }
        // Known padding and borders alone can fill the block.
        $deferredError = $height === 0 ? null : ($deferredError ?? $parent?->deferredError);
        $borderValidators = $height === 0 ? [] : $borderValidators + ($parent->borderValidators ?? []);
        if (!$viewportBorder && $viewportLengths === [] && !$parent?->checkBorders) {
            return new self($height, deferredError: $deferredError, borderValidators: $borderValidators);
        }

        return new self($height, true, $parent, $values, $viewportLengths, $deferredError, $borderValidators);
    }

    private static function resolvedHeights(
        array $values, ?self $parent, ?InvalidArgumentException &$deferredError = null,
    ): array {
        if ($parent?->deferredError === null && !array_any($values, static fn ($value) => $value instanceof LengthScale)) {
            try {
                return BlockHeight::resolvedHeights($values, $parent?->height);
            } catch (InvalidArgumentException $error) {
                // Insets can fill the block even when its percentage height resolves to fractional pixels.
                $deferredError ??= $error;
            }
        }
        $heights = ['height' => null, 'min-height' => 0, 'max-height' => null];
        foreach ($heights as $name => $default) {
            $value = $values[$name] ?? $default;
            $heights[$name] = $value instanceof Length ? self::percentageBound($parent->height, $value) : $value;
        }

        return $heights;
    }

    private static function percentageBound(int|LengthScale $height, Length $percentage): int|LengthScale
    {
        if ($height === 0) {
            return 0;
        }
        $scale = $percentage->percentageScale();
        if ($scale->numerator === $scale->denominator) {
            return $height;
        }
        $value = is_int($height) ? new LengthScale($height) : $height;
        $shrinks = $scale->numerator < $scale->denominator;
        while (($product = $value->multiply($scale->numerator, $scale->denominator)) === null) {
            if ($value->denominator === 1 || ($scale->denominator > 1
                && max($value->numerator, $value->denominator) < max($scale->numerator, $scale->denominator))) {
                [$value, $scale] = [$scale, $value];
            }
            if ($value->denominator === 1) {
                // No valid CSS length can exceed the pixel limit.
                return Length::MAX_PIXELS;
            }
            $value = self::roundHeightUp($value);
        }

        return $shrinks && self::pixels($product) >= self::pixels($height) ? $height : $product;
    }

    private static function roundHeightUp(LengthScale $value): LengthScale
    {
        // Rounding must never underestimate the height.
        $whole = intdiv($value->numerator, $value->denominator);
        $remainder = $value->numerator % $value->denominator;
        $denominator = intdiv($value->denominator, 2);

        return new LengthScale($whole * $denominator + intdiv($remainder + 1, 2), $denominator);
    }

    private static function remainingHeight(int|LengthScale $height, int|LengthScale $insets): int|LengthScale
    {
        if ($insets instanceof LengthScale) {
            $value = is_int($height) ? new LengthScale($height) : $height;
            while (($content = $value->plus($insets, -1)) === null) {
                if ($value->denominator === 1) {
                    return max(0, $value->numerator - intdiv($insets->numerator, $insets->denominator));
                }
                $value = self::roundHeightUp($value);
            }
            if ($content->sign < 0 || $content->numerator === 0) {
                return 0;
            }

            return $content->denominator === 1 ? $content->numerator : $content;
        }
        if (is_int($height)) {
            return max(0, $height - $insets);
        }
        if ($insets > intdiv($height->numerator, $height->denominator)) {
            return 0;
        }
        $remaining = $height->numerator - $insets * $height->denominator;

        return $height->denominator === 1 || $remaining === 0
            ? $remaining : new LengthScale($remaining, $height->denominator);
    }

    public function rowDependsOnBorders(self $other, PageGeometry $page, PageGeometry $replacement): bool
    {
        if ($this->height !== 0 || $other->height === 0) {
            return false;
        }

        return self::pixels($this->heightWithBordersFrom($other, $page, $replacement)) > 0
            || self::pixels($other->heightWithBordersFrom($this, $replacement, $page)) <= 0;
    }

    private static function pixels(int|float|LengthScale|null $length): int|float|null
    {
        return $length instanceof LengthScale ? $length->sign * $length->numerator / $length->denominator : $length;
    }

    private static function percentage(int|float|LengthScale $length, Length $percentage): int|float|LengthScale
    {
        if ($length === 0) {
            return 0;
        }
        $scale = $percentage->percentageScale();
        if ($scale->numerator === $scale->denominator) {
            return $length;
        }
        if (is_float($length)) {
            return $length * $scale->numerator / $scale->denominator;
        }
        $value = is_int($length) ? new LengthScale($length) : $length;

        return $value->multiply($scale->numerator, $scale->denominator)
            ?? self::pixels($length) * $scale->numerator / $scale->denominator;
    }

    private static function subtract(int|float|LengthScale $height, int|float|LengthScale $inset): int|float|LengthScale
    {
        if ($inset === 0) {
            return $height;
        }
        if (!is_float($height) && !is_float($inset)) {
            return self::remainingHeight($height, $inset);
        }

        return max(0, self::pixels($height) - self::pixels($inset));
    }

    private function heightWithBordersFrom(
        self $other, PageGeometry $page, PageGeometry $replacement, ?string $key = null,
    ): int|float|LengthScale
    {
        if ($this->projections === null) {
            return $this->height;
        }
        $key ??= $page->projectionKey($replacement, $this->projectionAxes);
        $cached = $this->projections[$other] ?? [];
        if (isset($cached[$key])) {
            return $cached[$key];
        }
        $height = $this->values === []
            ? $page->heightWithBordersFrom($replacement)
            : $this->projectBlockHeight($other, $page, $replacement, $key);
        if (count($cached) >= self::PROJECTION_LIMIT) {
            unset($cached[array_key_first($cached)]);
        }
        $cached[$key] = $height;
        $this->projections[$other] = $cached;

        return $height;
    }

    private function projectBlockHeight(
        self $other, PageGeometry $page, PageGeometry $replacement, string $key,
    ): int|float|LengthScale
    {
        $basis = $this->parent?->height;
        $heights = self::resolvedHeights($this->values, $this->parent);
        $sizes = array_map(self::pixels(...), $heights);
        $otherSizes = array_map(self::pixels(...), self::resolvedHeights($other->values, $other->parent));
        $binding = BlockHeight::bindingHeights($sizes) + BlockHeight::bindingHeights($otherSizes);
        $before = $heights[BlockHeight::heightProperty($sizes)];
        $projected = $this->parent?->heightWithBordersFrom(
            $other->parent, $page, $replacement, $this->parent->projectionAxes === $this->projectionAxes ? $key : null,
        );
        foreach ($heights as $name => $pixels) {
            if (isset($this->viewportLengths[$name])) {
                $heights[$name] = $page->withBordersFrom($this->viewportLengths[$name], $pixels, $replacement);
            } elseif (($this->values[$name] ?? null) instanceof Length && $projected !== $basis) {
                $heights[$name] = self::percentage($projected, $this->values[$name]);
            }
        }

        $sizes = array_map(self::pixels(...), $heights);
        $property = BlockHeight::heightProperty($sizes);
        $height = $heights[$property];
        if (!isset($binding[$property])) {
            $limits = array_intersect_key($sizes, $binding);
            $size = PageGeometry::limitProjection(self::pixels($before), $sizes[$property], $limits);
            if ($size !== $sizes[$property]) {
                $height = $size === self::pixels($before) ? $before : $heights[array_search($size, $limits, true)];
            }
        }
        foreach (['top', 'bottom'] as $side) {
            $padding = 'padding-'.$side;
            $inset = $this->values[$padding] ?? 0;
            if (isset($this->viewportLengths[$padding])) {
                $inset = $page->withBordersFrom($this->viewportLengths[$padding], $inset, $replacement);
            }
            $height = self::subtract($height, $inset);
            $height = self::subtract($height, $other->values['border-'.$side.'-width'] ?? 0);
        }

        return $height;
    }
}
