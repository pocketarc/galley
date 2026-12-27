<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

enum WrapMode
{
    case AllowSplits;
    case KeepWords;
    case BreakAll;
    case BreakAllStrict;
    case NoWrap;

    // Under CSS Text, ASCII characters in Unicode line break classes AL and NU count as letters for word-break.
    private const string LETTERS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789#&*<=>@^_`~'."\x95";

    public function breaksBetween(string $left, string $right): bool
    {
        return ($this === self::BreakAll || $this === self::BreakAllStrict)
            && str_contains(self::LETTERS, $left) && str_contains(self::LETTERS, $right);
    }

    public function allowsEmergencyBreak(): bool
    {
        return $this === self::AllowSplits || $this === self::BreakAll;
    }
}
