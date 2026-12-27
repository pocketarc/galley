<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

enum SpaceMode
{
    case Collapse;
    case Preserve;
    case Hang;
    case BreakAfter;

    public static function convert(string $text, string $collapse): string
    {
        return match ($collapse) {
            'preserve-spaces' => strtr($text, "\t\n", '  '),
            'discard' => str_replace([' ', "\t", "\n", "\r", "\f"], '', $text),
            default => $text,
        };
    }

    public static function forText(string $collapse, bool $noWrap): self
    {
        return match ($collapse) {
            'preserve', 'preserve-spaces' => $noWrap ? self::Preserve : self::Hang,
            'break-spaces' => $noWrap ? self::Preserve : self::BreakAfter,
            default => self::Collapse,
        };
    }
}
