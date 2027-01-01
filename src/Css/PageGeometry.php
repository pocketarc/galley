<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use Closure;
use PocketArc\Galley\Paper;

final readonly class PageGeometry
{
    public function __construct(
        public Paper $paper,
        private Closure $widthChange,
        private Closure $heightChange,
    ) {}

    private function inlineDifference(self $other): int
    {
        $a = $this->paper;
        $b = $other->paper;

        return $a->printableWidthPx === $b->printableWidthPx ? 0
            : ($this->widthChange)($b->borderLeftPx + $b->borderRightPx);
    }

    private function blockDifference(self $other): int
    {
        $a = $this->paper;
        $b = $other->paper;

        return $a->printableHeightPx === $b->printableHeightPx ? 0
            : ($this->heightChange)($b->borderTopPx + $b->borderBottomPx);
    }

    public function heightWithBordersFrom(self $other): int
    {
        $change = $this->blockDifference($other);
        if ($change < 0) {
            $change = max($change, -$other->blockDifference($this));
        }

        return max(0, $this->paper->printableHeightPx + $change);
    }

    public function withBordersFrom(Length $length, int $pixels, self $other): int|float
    {
        $dx = $this->inlineDifference($other);
        $dy = $this->blockDifference($other);
        if ($dx === 0 && $dy === 0) {
            return $pixels;
        }
        $before = $this->basis($length);
        $after = $other->basis($length);

        $otherX = max(0, $other->inlineDifference($this));
        $otherY = max(0, $other->blockDifference($this));
        if ($before === $after || ($before === $this->basis($length, max(0, $dx), max(0, $dy))
            && $after === $other->basis($length, $otherX, $otherY))) {
            return $pixels;
        }

        return $pixels * $this->basis($length, max($dx, -$otherX), max($dy, -$otherY)) / $before;
    }

    private function basis(Length $length, int $dx = 0, int $dy = 0): int
    {
        return $length->viewportBasis(
            max(0, $this->paper->printableWidthPx + $dx),
            max(0, $this->paper->printableHeightPx + $dy),
        );
    }
}
