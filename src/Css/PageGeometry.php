<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Paper;

final readonly class PageGeometry
{
    public function __construct(
        public Paper $paper,
        private int $widthLostToBorders,
        private int $heightLostToBorders,
    ) {}

    private function inlineDifference(self $other): int
    {
        $a = $this->paper;
        $b = $other->paper;

        if ($a->printableWidthPx === $b->printableWidthPx
            || $a->borderLeftPx + $a->borderRightPx === $b->borderLeftPx + $b->borderRightPx) {
            return 0;
        }

        return $this->widthLostToBorders - $other->widthLostToBorders;
    }

    public function blockDifference(self $other): int
    {
        $a = $this->paper;
        $b = $other->paper;

        if ($a->printableHeightPx === $b->printableHeightPx
            || $a->borderTopPx + $a->borderBottomPx === $b->borderTopPx + $b->borderBottomPx) {
            return 0;
        }

        return $this->heightLostToBorders - $other->heightLostToBorders;
    }

    public function bordersAffect(Length $length, self $other): bool
    {
        $dx = $this->inlineDifference($other);
        $dy = $this->blockDifference($other);
        if ($dx === 0 && $dy === 0) {
            return false;
        }
        $before = $this->basis($length);
        $after = $other->basis($length);

        return $before !== $after
            && ($before !== $this->basis($length, $dx, $dy) || $after !== $other->basis($length, -$dx, -$dy));
    }

    private function basis(Length $length, int $dx = 0, int $dy = 0): int
    {
        return $length->viewportBasis(
            $this->paper->printableWidthPx + max(0, $dx),
            $this->paper->printableHeightPx + max(0, $dy),
        );
    }
}
