<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

enum TextAlign: string
{
    case Left = 'left';
    case Center = 'center';
    case Right = 'right';

    public static function parse(string $value): ?self
    {
        return match (strtolower($value)) {
            'left', 'start' => self::Left,
            'right', 'end' => self::Right,
            'center' => self::Center,
            default => null,
        };
    }

    public function offset(int|float $space): int|float
    {
        return match ($this) {
            self::Left => 0,
            self::Center => $space / 2,
            self::Right => $space,
        };
    }
}
