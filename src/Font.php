<?php

declare(strict_types=1);

namespace PocketArc\Galley;

enum Font: string
{
    case Courier = 'Courier';
    case TimesRoman = 'Times-Roman';
    case Helvetica = 'Helvetica';
    case CourierBold = 'Courier-Bold';
    case TimesBold = 'Times-Bold';
    case HelveticaBold = 'Helvetica-Bold';

    public function isBold(): bool
    {
        return $this === $this->withBold(true);
    }

    public function withBold(bool $bold): self
    {
        return match ($this) {
            self::Courier, self::CourierBold => $bold ? self::CourierBold : self::Courier,
            self::TimesRoman, self::TimesBold => $bold ? self::TimesBold : self::TimesRoman,
            self::Helvetica, self::HelveticaBold => $bold ? self::HelveticaBold : self::Helvetica,
        };
    }

    // Adobe specifies x-height and cap height in thousandths of an em.
    public function xHeight(): int
    {
        return match ($this) {
            self::Courier => 426,
            self::TimesRoman => 450,
            self::Helvetica => 523,
            self::CourierBold => 439,
            self::TimesBold => 461,
            self::HelveticaBold => 532,
        };
    }

    public function capHeight(): int
    {
        return match ($this) {
            self::Courier, self::CourierBold => 562,
            self::TimesRoman => 662,
            self::TimesBold => 676,
            self::Helvetica, self::HelveticaBold => 718,
        };
    }
}
