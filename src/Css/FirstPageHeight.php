<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Html\BlockHeight;
use WeakMap;

final readonly class FirstPageHeight
{
    private ?WeakMap $projections;

    public function __construct(
        public int $height,
        public bool $checkBorders = false,
        private ?self $parent = null,
        private array $values = [],
        private array $viewportLengths = [],
    ) {
        $this->projections = $checkBorders ? new WeakMap() : null;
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

        return $this->heightWithBordersFrom($other, $page, $replacement) > 0
            || $other->heightWithBordersFrom($this, $replacement, $page) <= 0;
    }

    private function heightWithBordersFrom(self $other, PageGeometry $page, PageGeometry $replacement): int|float
    {
        if ($this->projections === null) {
            return $this->height;
        }
        $cached = $this->projections[$other] ?? null;
        if ($cached !== null && $cached[0] === $page && $cached[1] === $replacement) {
            return $cached[2];
        }
        $height = $this->values === []
            ? $page->heightWithBordersFrom($replacement)
            : $this->projectBlockHeight($other, $page, $replacement);
        $this->projections[$other] = [$page, $replacement, $height];

        return $height;
    }

    private function projectBlockHeight(self $other, PageGeometry $page, PageGeometry $replacement): int|float
    {
        $basis = $this->parent?->height;
        $otherBasis = $other->parent?->height;
        $heights = BlockHeight::resolvedHeights($this->values, $basis);
        $otherHeights = BlockHeight::resolvedHeights($other->values, $otherBasis);
        $binding = BlockHeight::bindingHeights($heights) + BlockHeight::bindingHeights($otherHeights);
        $before = $heights[BlockHeight::heightProperty($heights)];
        $projected = $this->parent?->heightWithBordersFrom($other->parent, $page, $replacement);
        foreach ($heights as $name => $pixels) {
            if (isset($this->viewportLengths[$name])) {
                $heights[$name] = $page->withBordersFrom($this->viewportLengths[$name], $pixels, $replacement);
            } elseif (($this->values[$name] ?? null) instanceof Length && $projected != $basis) {
                if ($basis > 0) {
                    $heights[$name] = $pixels * $projected / $basis;
                } elseif ($otherBasis > 0) {
                    $heights[$name] = $otherHeights[$name] * $projected / $otherBasis;
                }
            }
        }

        $height = $heights[BlockHeight::heightProperty($heights)];
        $height = PageGeometry::limitProjection($before, $height, array_intersect_key($heights, $binding));
        $insets = 0;
        foreach (['top', 'bottom'] as $side) {
            $padding = 'padding-'.$side;
            $inset = $this->values[$padding] ?? 0;
            if (isset($this->viewportLengths[$padding])) {
                $inset = $page->withBordersFrom($this->viewportLengths[$padding], $inset, $replacement);
            }
            $insets += $inset + ($other->values['border-'.$side.'-width'] ?? 0);
        }

        $content = $height - $insets;
        // After subtracting insets, a child's entire positive height can come
        // from rounding errors accumulated across its ancestors.
        if (is_float($content)) {
            $content -= 8 * PHP_FLOAT_EPSILON * $height;
        }

        return max(0, $content);
    }
}
