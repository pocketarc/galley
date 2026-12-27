<?php

declare(strict_types=1);

namespace PocketArc\Galley;

use InvalidArgumentException;

final readonly class Paper
{
    public const float POINTS_PER_PX = 72 / 96;
    public const int MIN_DIMENSION_PX = 4;
    public const int MAX_DIMENSION_PX = 19200;

    public float $widthPt;
    public float $heightPt;
    public int $displayWidthPx;
    public int $displayHeightPx;
    public ?int $marginPx;
    public int $marginTopPx;
    public int $marginRightPx;
    public int $marginBottomPx;
    public int $marginLeftPx;
    public int $widthInsideMarginsPx;
    public int $heightInsideMarginsPx;
    public int $printableLeftPx;
    public int $printableTopPx;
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
        public int $paddingTopPx = 0,
        public int $paddingRightPx = 0,
        public int $paddingBottomPx = 0,
        public int $paddingLeftPx = 0,
        public int $borderTopPx = 0,
        public int $borderRightPx = 0,
        public int $borderBottomPx = 0,
        public int $borderLeftPx = 0,
        public PageOrientation $orientation = PageOrientation::Upright,
        ?float $widthPt = null,
        ?float $heightPt = null,
    ) {
        if (min($widthPx, $heightPx) < self::MIN_DIMENSION_PX || max($widthPx, $heightPx) > self::MAX_DIMENSION_PX) {
            throw new InvalidArgumentException('The sheet width and height, including margins, must each be between 4 and 19,200 pixels.');
        }

        $this->widthPt = self::points($widthPx, $widthPt);
        $this->heightPt = self::points($heightPx, $heightPt);
        $this->displayWidthPx = $orientation === PageOrientation::Upright ? $widthPx : $heightPx;
        $this->displayHeightPx = $orientation === PageOrientation::Upright ? $heightPx : $widthPx;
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
        $this->widthInsideMarginsPx = $widthPx - $this->marginLeftPx - $this->marginRightPx;
        $this->heightInsideMarginsPx = $heightPx - $this->marginTopPx - $this->marginBottomPx;
        $width = $this->widthInsideMarginsPx - $paddingLeftPx - $paddingRightPx;
        $height = $this->heightInsideMarginsPx - $paddingTopPx - $paddingBottomPx;
        if (min($paddingTopPx, $paddingRightPx, $paddingBottomPx, $paddingLeftPx) < 0 || $width <= 0 || $height <= 0) {
            throw new InvalidArgumentException('Use zero or positive values for page padding and leave room for content.');
        }
        if (min($borderTopPx, $borderRightPx, $borderBottomPx, $borderLeftPx) < 0
            || $width <= $borderLeftPx + $borderRightPx || $height <= $borderTopPx + $borderBottomPx) {
            throw new InvalidArgumentException(
                'Set each page border width to zero or a positive value. Leave room for content inside the padding.',
            );
        }

        $this->printableLeftPx = $this->marginLeftPx + $borderLeftPx + $paddingLeftPx;
        $this->printableTopPx = $this->marginTopPx + $borderTopPx + $paddingTopPx;
        $this->printableWidthPx = $width - $borderLeftPx - $borderRightPx;
        $this->printableHeightPx = $height - $borderTopPx - $borderBottomPx;
    }

    private static function points(int $pixels, ?float $points): float
    {
        if ($points === null) {
            return $pixels * self::POINTS_PER_PX;
        }
        $upper = ($pixels + 0.5) * self::POINTS_PER_PX;
        if (!is_finite($points) || $points < self::MIN_DIMENSION_PX * self::POINTS_PER_PX
            || $points > self::MAX_DIMENSION_PX * self::POINTS_PER_PX
            || $points < ($pixels - 0.5) * self::POINTS_PER_PX || $points >= $upper) {
            throw new InvalidArgumentException('The sheet size in points must round to the supplied CSS pixel size and stay between 3 and 14,400 points.');
        }

        return round(min($points, $upper - 0.000001), 6);
    }

    public function hasBorder(): bool
    {
        return $this->borderTopPx + $this->borderRightPx + $this->borderBottomPx + $this->borderLeftPx > 0;
    }
}
