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

        if ($a->printableWidthPx === $b->printableWidthPx) {
            return 0;
        }

        return self::borderDifference($this->widthChange, $a->borderLeftPx + $a->borderRightPx,
            $other->widthChange, $b->borderLeftPx + $b->borderRightPx);
    }

    private function blockDifference(self $other): int
    {
        $a = $this->paper;
        $b = $other->paper;

        if ($a->printableHeightPx === $b->printableHeightPx) {
            return 0;
        }

        return self::borderDifference($this->heightChange, $a->borderTopPx + $a->borderBottomPx,
            $other->heightChange, $b->borderTopPx + $b->borderBottomPx);
    }

    private static function borderDifference(Closure $resize, int $width, Closure $otherResize, int $otherWidth): int
    {
        $change = $resize($otherWidth);

        return $change < 0 ? max($change, -$otherResize($width)) : $change;
    }

    public function heightWithBordersFrom(self $other): int
    {
        return max(0, $this->paper->printableHeightPx + $this->blockDifference($other));
    }

    public function withBordersFrom(Length $length, int $pixels, self $other): int|float
    {
        $before = $this->basis($length);
        $after = $other->basis($length);
        $dx = $before === $this->paper->printableWidthPx || $after === $other->paper->printableWidthPx
            ? $this->inlineDifference($other) : 0;
        $dy = $before === $this->paper->printableHeightPx || $after === $other->paper->printableHeightPx
            ? $this->blockDifference($other) : 0;
        if ($dx === 0 && $dy === 0) {
            return $pixels;
        }

        return $pixels * $this->basis($length, $dx, $dy) / $before;
    }

    private function basis(Length $length, int $dx = 0, int $dy = 0): int
    {
        return $length->viewportBasis(
            max(0, $this->paper->printableWidthPx + $dx),
            max(0, $this->paper->printableHeightPx + $dy),
        );
    }
}
