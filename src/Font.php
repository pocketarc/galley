<?php

declare(strict_types=1);

namespace PocketArc\Galley;

enum Font: string
{
    case Courier = 'Courier';
    case TimesRoman = 'Times-Roman';
    case Helvetica = 'Helvetica';

    // Adobe specifies x-height and cap height in thousandths of an em.
    public function xHeight(): int
    {
        return match ($this) {
            self::Courier => 426,
            self::TimesRoman => 450,
            self::Helvetica => 523,
        };
    }

    public function capHeight(): int
    {
        return match ($this) {
            self::Courier => 562,
            self::TimesRoman => 662,
            self::Helvetica => 718,
        };
    }
}
