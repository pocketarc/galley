<?php

declare(strict_types=1);

namespace PocketArc\Galley;

enum PageOrientation: string
{
    case Upright = 'upright';
    case RotateLeft = 'rotate-left';
    case RotateRight = 'rotate-right';

    public function clockwiseDegrees(): int
    {
        return match ($this) {
            self::Upright => 0,
            self::RotateLeft => 270,
            self::RotateRight => 90,
        };
    }
}
