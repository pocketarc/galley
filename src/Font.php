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
    case CourierOblique = 'Courier-Oblique';
    case TimesItalic = 'Times-Italic';
    case HelveticaOblique = 'Helvetica-Oblique';
    case CourierBoldOblique = 'Courier-BoldOblique';
    case TimesBoldItalic = 'Times-BoldItalic';
    case HelveticaBoldOblique = 'Helvetica-BoldOblique';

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
            self::CourierOblique, self::CourierBoldOblique => $bold ? self::CourierBoldOblique : self::CourierOblique,
            self::TimesItalic, self::TimesBoldItalic => $bold ? self::TimesBoldItalic : self::TimesItalic,
            self::HelveticaOblique, self::HelveticaBoldOblique => $bold ? self::HelveticaBoldOblique : self::HelveticaOblique,
        };
    }

    public function isSlanted(): bool
    {
        return $this === $this->withSlant(true);
    }

    public function withSlant(bool $slanted): self
    {
        return match ($this) {
            self::Courier, self::CourierOblique => $slanted ? self::CourierOblique : self::Courier,
            self::TimesRoman, self::TimesItalic => $slanted ? self::TimesItalic : self::TimesRoman,
            self::Helvetica, self::HelveticaOblique => $slanted ? self::HelveticaOblique : self::Helvetica,
            self::CourierBold, self::CourierBoldOblique => $slanted ? self::CourierBoldOblique : self::CourierBold,
            self::TimesBold, self::TimesBoldItalic => $slanted ? self::TimesBoldItalic : self::TimesBold,
            self::HelveticaBold, self::HelveticaBoldOblique => $slanted ? self::HelveticaBoldOblique : self::HelveticaBold,
        };
    }

    // Adobe specifies x-height and cap height in thousandths of an em.
    public function xHeight(): int
    {
        return match ($this) {
            self::Courier, self::CourierOblique => 426,
            self::TimesRoman => 450,
            self::TimesItalic => 441,
            self::Helvetica, self::HelveticaOblique => 523,
            self::CourierBold, self::CourierBoldOblique => 439,
            self::TimesBold => 461,
            self::TimesBoldItalic => 462,
            self::HelveticaBold, self::HelveticaBoldOblique => 532,
        };
    }

    // The mathematical baseline is the center of the minus sign. Each value is the sum of the lower and upper
    // bounds in Adobe's font metrics.
    public function twiceMathAxis(): int
    {
        return match ($this) {
            self::Courier, self::CourierOblique => 515,
            self::CourierBold, self::CourierBoldOblique => 516,
            self::Helvetica, self::HelveticaOblique => 505,
            self::HelveticaBold, self::HelveticaBoldOblique,
            self::TimesRoman, self::TimesItalic, self::TimesBold, self::TimesBoldItalic => 506,
        };
    }

    public function capHeight(): int
    {
        return match ($this) {
            self::Courier, self::CourierBold, self::CourierOblique, self::CourierBoldOblique => 562,
            self::TimesRoman => 662,
            self::TimesBold => 676,
            self::TimesItalic => 653,
            self::TimesBoldItalic => 669,
            self::Helvetica, self::HelveticaBold, self::HelveticaOblique, self::HelveticaBoldOblique => 718,
        };
    }
}
