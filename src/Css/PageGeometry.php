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

        return self::borderDifference($this->widthChange, $a->borderLeftPx + $a->borderRightPx,
            $other->widthChange, $b->borderLeftPx + $b->borderRightPx);
    }

    private function blockDifference(self $other): int
    {
        $a = $this->paper;
        $b = $other->paper;

        return self::borderDifference($this->heightChange, $a->borderTopPx + $a->borderBottomPx,
            $other->heightChange, $b->borderTopPx + $b->borderBottomPx);
    }

    private static function borderDifference(Closure $resize, int $width, Closure $otherResize, int $otherWidth): int
    {
        if ($width === $otherWidth) {
            return 0;
        }
        $change = $resize($otherWidth);

        return $change < 0 && $otherResize($width) === 0 ? 0 : $change;
    }

    public function heightWithBordersFrom(self $other): int
    {
        return max(0, $this->paper->printableHeightPx + $this->blockDifference($other));
    }

    public function projectionKey(self $other, int $axes): string
    {
        $key = [];
        if ($axes & Length::VIEWPORT_WIDTH) {
            $key[] = $this->paper->printableWidthPx;
            $key[] = $other->paper->printableWidthPx;
            $key[] = $this->inlineDifference($other);
        }
        if ($axes & Length::VIEWPORT_HEIGHT) {
            $key[] = $this->paper->printableHeightPx;
            $key[] = $other->paper->printableHeightPx;
            $key[] = $this->blockDifference($other);
        }

        return implode(':', $key);
    }

    public function withBordersFrom(Length $length, int|LengthScale $pixels, self $other): int|float|LengthScale
    {
        $before = $this->basis($length);
        $after = $other->basis($length);
        $axes = $length->viewportAxes();
        $dx = $axes & Length::VIEWPORT_WIDTH ? $this->inlineDifference($other) : 0;
        $dy = $axes & Length::VIEWPORT_HEIGHT ? $this->blockDifference($other) : 0;
        if ($dx === 0 && $dy === 0) {
            return $pixels;
        }
        $binding = [];
        if ($before === $this->paper->printableWidthPx || $after === $other->paper->printableWidthPx) {
            $binding[] = $this->paper->printableWidthPx + $dx;
        }
        if ($before === $this->paper->printableHeightPx || $after === $other->paper->printableHeightPx) {
            $binding[] = $this->paper->printableHeightPx + $dy;
        }
        $projected = self::limitProjection($before, $this->basis($length, $dx, $dy), $binding);
        if ($pixels instanceof LengthScale) {
            return $pixels->multiply($projected, $before)
                ?? $pixels->numerator / $pixels->denominator * $projected / $before;
        }

        $numerator = $pixels * $projected;

        return $numerator % $before === 0 ? intdiv($numerator, $before) : new LengthScale($numerator, $before);
    }

    public static function limitProjection(int|float $before, int|float $projected, array $binding): int|float
    {
        // A value that binds on neither sheet can only reduce the size change caused by swapping borders.
        $binding[] = $before;

        return max(min($binding), min($projected, max($binding)));
    }

    private function basis(Length $length, int $dx = 0, int $dy = 0): int
    {
        return $length->viewportBasis(
            max(0, $this->paper->printableWidthPx + $dx),
            max(0, $this->paper->printableHeightPx + $dy),
        );
    }
}
