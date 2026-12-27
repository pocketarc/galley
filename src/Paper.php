<?php

declare(strict_types=1);

namespace PocketArc\Galley;

use InvalidArgumentException;
use PocketArc\Galley\Css\LengthScale;

final readonly class Paper
{
    public const float POINTS_PER_PX = 72 / 96;
    public const int MIN_DIMENSION_PX = 4;
    public const int MAX_DIMENSION_PX = 19200;

    private const string INVALID_DIMENSION = 'An exact sheet dimension must be between 4 and 19,200 pixels and must round to its layout size.';

    public LengthScale $exactWidthPx;
    public LengthScale $exactHeightPx;
    public float $widthPt;
    public float $heightPt;
    public bool $automaticBleed;
    public float $bleedPt;
    public float $mediaExtensionPt;
    public float $mediaWidthPt;
    public float $mediaHeightPt;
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
        ?LengthScale $exactWidthPx = null,
        ?LengthScale $exactHeightPx = null,
        ?float $bleedPt = null,
        public PageMarks $marks = PageMarks::None,
    ) {
        if (min($widthPx, $heightPx) < self::MIN_DIMENSION_PX || max($widthPx, $heightPx) > self::MAX_DIMENSION_PX) {
            throw new InvalidArgumentException('The sheet width and height, including margins, must each be between 4 and 19,200 pixels.');
        }

        [$this->exactWidthPx, $this->widthPt] = self::dimension($widthPx, $widthPt, $exactWidthPx);
        [$this->exactHeightPx, $this->heightPt] = self::dimension($heightPx, $heightPt, $exactHeightPx);
        $this->automaticBleed = $bleedPt === null;
        $this->bleedPt = round($bleedPt ?? $marks->automaticBleedPt(), 6);
        $this->mediaExtensionPt = round(max(0.0, $this->bleedPt) + $marks->stripPt(), 6);
        $extra = 2 * $this->mediaExtensionPt;
        $this->mediaWidthPt = round($this->widthPt + $extra, 6);
        $this->mediaHeightPt = round($this->heightPt + $extra, 6);
        if (!is_finite($this->bleedPt) || min($this->widthPt, $this->heightPt) + 2 * $this->bleedPt <= 0
            || max($this->mediaWidthPt, $this->mediaHeightPt) > self::MAX_DIMENSION_PX * self::POINTS_PER_PX) {
            throw new InvalidArgumentException('Bleed must leave a visible page area. Each sheet dimension, including bleed and printer\'s marks, must be 14,400 points or less.');
        }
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

    private static function dimension(int $pixels, ?float $points, ?LengthScale $exact): array
    {
        $upper = ($pixels + 0.5) * self::POINTS_PER_PX;
        if ($exact !== null) {
            if ($points !== null) {
                throw new InvalidArgumentException('Each sheet dimension must use points or an exact pixel fraction, never both.');
            }
            if ($exact->sign !== 1 || $exact->numerator <= 0 || $exact->denominator <= 0
                || $exact->compare(new LengthScale(self::MIN_DIMENSION_PX)) < 0
                || $exact->compare(new LengthScale(self::MAX_DIMENSION_PX)) > 0
                || $exact->compare(new LengthScale(2 * $pixels - 1, 2)) < 0
                || $exact->compare(new LengthScale(2 * $pixels + 1, 2)) >= 0) {
                throw new InvalidArgumentException(self::INVALID_DIMENSION);
            }
            // Exact width queries depend on the original fractions. Converting A4 to PDF points and back changes the result.
            $points = $exact->numerator / $exact->denominator * self::POINTS_PER_PX;
        } elseif ($points === null) {
            return [new LengthScale($pixels), $pixels * self::POINTS_PER_PX];
        } elseif (!is_finite($points) || $points < self::MIN_DIMENSION_PX * self::POINTS_PER_PX
            || $points > self::MAX_DIMENSION_PX * self::POINTS_PER_PX
            || $points < ($pixels - 0.5) * self::POINTS_PER_PX || $points >= $upper) {
            throw new InvalidArgumentException('The sheet size in points must round to the supplied CSS pixel size and stay between 3 and 14,400 points.');
        }

        $points = round(min($points, $upper - 0.000001), 6);
        $exact ??= (new LengthScale(4, 3))->by(sprintf('%.6F', $points), negative: false, divide: false)
            ?? throw new InvalidArgumentException(self::INVALID_DIMENSION);

        return [$exact, $points];
    }

    public function hasBorder(): bool
    {
        return $this->borderTopPx + $this->borderRightPx + $this->borderBottomPx + $this->borderLeftPx > 0;
    }
}
