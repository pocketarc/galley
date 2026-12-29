<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

enum FontSizeKeyword: string
{
    case XxSmall = 'xx-small';
    case XSmall = 'x-small';
    case Small = 'small';
    case Medium = 'medium';
    case Large = 'large';
    case XLarge = 'x-large';
    case XxLarge = 'xx-large';
    case XxxLarge = 'xxx-large';
    case Larger = 'larger';
    case Smaller = 'smaller';

    public function pixels(int $parentSize): int
    {
        Length::checkFontSize($parentSize);
        // This scale assumes all three font families default to 16px.
        $size = match ($this) {
            self::XxSmall => 9,
            self::XSmall => 10,
            self::Small => 13,
            self::Medium => Length::INITIAL_FONT_SIZE,
            self::Large => 18,
            self::XLarge => 24,
            self::XxLarge => 32,
            self::XxxLarge => 48,
            self::Larger => intdiv(6 * $parentSize + 2, 5),
            self::Smaller => intdiv(5 * $parentSize + 3, 6),
        };
        Length::checkFontSize($size);

        return $size;
    }
}
