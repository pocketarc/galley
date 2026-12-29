<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

enum TextAlign: string
{
    case Left = 'left';
    case Center = 'center';
    case Right = 'right';
    case Justify = 'justify';
    case Auto = 'auto';

    public static function position(string $value): ?self
    {
        return match (strtolower($value)) {
            'left', 'start' => self::Left,
            'right', 'end' => self::Right,
            'center' => self::Center,
            default => null,
        };
    }

    public function lastLine(self $last): self
    {
        if ($last !== self::Auto) {
            return $last;
        }

        return $this === self::Justify ? self::Left : $this;
    }

    public function offset(int|float $space): int|float
    {
        return match ($this) {
            self::Left, self::Justify, self::Auto => 0,
            self::Center => $space / 2,
            self::Right => $space,
        };
    }
}
