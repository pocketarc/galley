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

    public function changedByBorders(self $other, PageGeometry $page, PageGeometry $replacement): bool
    {
        if (!$this->checkBorders || $this->height === $other->height) {
            return false;
        }
        if ($this->values === []) {
            return $page->blockDifference($replacement) !== 0;
        }

        $swapParent = $this->parent?->changedByBorders($other->parent, $page, $replacement);
        $swap = ['border-top-width', 'border-bottom-width'];
        foreach ($this->viewportLengths as $property => $length) {
            if ($page->bordersAffect($length, $replacement)) {
                $swap[] = $property;
            }
        }
        $before = $this->values;
        $after = $other->values;
        foreach ($swap as $property) {
            $before[$property] = $other->values[$property] ?? 0;
            $after[$property] = $this->values[$property] ?? 0;
        }
        $basis = $this->parent?->height;
        $otherBasis = $other->parent?->height;

        return new BlockHeight($before, $swapParent ? $otherBasis : $basis)->height !== $this->height
            || new BlockHeight($after, $swapParent ? $basis : $otherBasis)->height !== $other->height;
    }
}
