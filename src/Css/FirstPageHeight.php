<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Html\BlockHeight;
use WeakMap;

final readonly class FirstPageHeight
{
    private const int PROJECTION_LIMIT = 8;

    private ?WeakMap $projections;
    private int $projectionAxes;

    public function __construct(
        public int $height,
        public bool $checkBorders = false,
        private ?self $parent = null,
        private array $values = [],
        private array $viewportLengths = [],
    ) {
        $this->projections = $checkBorders ? new WeakMap() : null;
        $axes = $parent->projectionAxes ?? 0;
        foreach ($viewportLengths as $length) {
            $axes |= $length->viewportAxes();
        }
        $this->projectionAxes = $checkBorders && $values === [] ? Length::VIEWPORT_HEIGHT : $axes;
    }

    public static function forBlock(array $values, ?self $parent, array $viewportLengths, bool $viewportBorder): self
    {
        $height = new BlockHeight($values, $parent?->height)->height ?? 0;
        if (!$viewportBorder && $viewportLengths === [] && !$parent?->checkBorders) {
            return new self($height);
        }

        return new self($height, true, $parent, $values, $viewportLengths);
    }

    public function rowDependsOnBorders(self $other, PageGeometry $page, PageGeometry $replacement): bool
    {
        if ($this->height > 0 || $other->height === 0) {
            return false;
        }

        return self::pixels($this->heightWithBordersFrom($other, $page, $replacement)) > 0
            || self::pixels($other->heightWithBordersFrom($this, $replacement, $page)) <= 0;
    }

    private static function pixels(int|float|LengthScale|null $length): int|float|null
    {
        return $length instanceof LengthScale ? $length->sign * $length->numerator / $length->denominator : $length;
    }

    private static function scale(int|float|LengthScale $length, int $pixels, int $basis): int|float|LengthScale
    {
        if ($pixels === $basis) {
            return $length;
        }
        if (is_float($length)) {
            return $length * $pixels / $basis;
        }
        $value = is_int($length) ? new LengthScale($length) : $length;

        return $value->multiply($pixels, $basis) ?? self::pixels($length) * $pixels / $basis;
    }

    private static function subtract(int|float|LengthScale $height, int|LengthScale $inset): int|float|LengthScale
    {
        if ($inset === 0) {
            return $height;
        }
        if (is_int($height) && is_int($inset)) {
            return max(0, $height - $inset);
        }
        if (!is_float($height)) {
            $value = is_int($height) ? new LengthScale($height) : $height;
            $content = $value->plus(is_int($inset) ? new LengthScale($inset) : $inset, -1);
            if ($content !== null) {
                return $content->sign < 0 ? 0 : $content;
            }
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
        $otherBasis = $other->parent?->height;
        $heights = BlockHeight::resolvedHeights($this->values, $basis);
        $otherHeights = BlockHeight::resolvedHeights($other->values, $otherBasis);
        $binding = BlockHeight::bindingHeights($heights) + BlockHeight::bindingHeights($otherHeights);
        $before = $heights[BlockHeight::heightProperty($heights)];
        $projected = $this->parent?->heightWithBordersFrom(
            $other->parent, $page, $replacement, $this->parent->projectionAxes === $this->projectionAxes ? $key : null,
        );
        foreach ($heights as $name => $pixels) {
            if (isset($this->viewportLengths[$name])) {
                $heights[$name] = $page->withBordersFrom($this->viewportLengths[$name], $pixels, $replacement);
            } elseif (($this->values[$name] ?? null) instanceof Length && $projected !== $basis) {
                if ($basis > 0) {
                    $heights[$name] = self::scale($projected, $pixels, $basis);
                } elseif ($otherBasis > 0) {
                    $heights[$name] = self::scale($projected, $otherHeights[$name], $otherBasis);
                }
            }
        }

        $sizes = array_map(self::pixels(...), $heights);
        $property = BlockHeight::heightProperty($sizes);
        $height = $heights[$property];
        if (!isset($binding[$property])) {
            $limits = array_intersect_key($sizes, $binding);
            $size = PageGeometry::limitProjection($before, $sizes[$property], $limits);
            if ($size !== $sizes[$property]) {
                $height = $size === $before ? $before : $heights[array_search($size, $limits, true)];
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
