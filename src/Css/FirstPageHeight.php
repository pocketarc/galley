<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Html\BlockHeight;

final readonly class FirstPageHeight
{
    public function __construct(
        public int $height,
        public bool $checkBorders = false,
        private ?self $parent = null,
        private array $values = [],
        private array $viewportLengths = [],
    ) {}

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
        if (!$this->checkBorders || $this->height === $other->height) {
            return $this->height;
        }
        if ($this->values === []) {
            return $page->heightWithBordersFrom($replacement);
        }

        $basis = $this->parent?->height;
        $otherBasis = $other->parent?->height;
        $heights = BlockHeight::resolvedHeights($this->values, $basis);
        $otherHeights = BlockHeight::resolvedHeights($other->values, $otherBasis);
        $properties = [BlockHeight::heightProperty($heights), BlockHeight::heightProperty($otherHeights)];
        $projected = $this->parent?->heightWithBordersFrom($other->parent, $page, $replacement);
        foreach (array_unique($properties) as $name) {
            if (isset($this->viewportLengths[$name])) {
                $heights[$name] = $page->withBordersFrom($this->viewportLengths[$name], $heights[$name], $replacement);
            } elseif (($this->values[$name] ?? null) instanceof Length && $projected != $basis) {
                if ($basis > 0) {
                    $heights[$name] = $heights[$name] * $projected / $basis;
                } elseif ($otherBasis > 0) {
                    $heights[$name] = $otherHeights[$name] * $projected / $otherBasis;
                }
            }
        }

        $height = $heights[BlockHeight::heightProperty($heights)];
        foreach (['top', 'bottom'] as $side) {
            $padding = 'padding-'.$side;
            $inset = $this->values[$padding] ?? 0;
            if (isset($this->viewportLengths[$padding])) {
                $inset = $page->withBordersFrom($this->viewportLengths[$padding], $inset, $replacement);
            }
            $height -= $inset + ($other->values['border-'.$side.'-width'] ?? 0);
        }

        return max(0, $height);
    }
}
