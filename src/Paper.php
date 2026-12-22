<?php

declare(strict_types=1);

namespace PocketArc\Galley;

use InvalidArgumentException;

final readonly class Paper
{
    public const int MIN_DIMENSION_PX = 4;
    public const int MAX_DIMENSION_PX = 19200;

    public ?int $marginPx;
    public int $marginTopPx;
    public int $marginRightPx;
    public int $marginBottomPx;
    public int $marginLeftPx;
    public int $printableWidthPx;
    public int $printableHeightPx;

    public function __construct(
        public int $widthPx = 816,
        public int $heightPx = 1056,
        int $marginPx = 48,
        ?int $marginTopPx = null,
        ?int $marginRightPx = null,
        ?int $marginBottomPx = null,
        ?int $marginLeftPx = null,
    ) {
        if (min($widthPx, $heightPx) < self::MIN_DIMENSION_PX || max($widthPx, $heightPx) > self::MAX_DIMENSION_PX) {
            throw new InvalidArgumentException('The sheet width and height, including margins, must each be between 4 and 19,200 pixels.');
        }

        $this->marginTopPx = $marginTopPx ?? $marginPx;
        $this->marginRightPx = $marginRightPx ?? $marginPx;
        $this->marginBottomPx = $marginBottomPx ?? $marginPx;
        $this->marginLeftPx = $marginLeftPx ?? $marginPx;
        $margins = [$this->marginTopPx, $this->marginRightPx, $this->marginBottomPx, $this->marginLeftPx];
        if ($marginPx < 0 || min($margins) < 0 || $widthPx <= $this->marginLeftPx + $this->marginRightPx
            || $heightPx <= $this->marginTopPx + $this->marginBottomPx) {
            throw new InvalidArgumentException('The page margins leave no room for content. Reduce the margins or increase the page size.');
        }

        $this->marginPx = min($margins) === max($margins) ? $this->marginTopPx : null;
        $this->printableWidthPx = $widthPx - $this->marginLeftPx - $this->marginRightPx;
        $this->printableHeightPx = $heightPx - $this->marginTopPx - $this->marginBottomPx;
    }
}
