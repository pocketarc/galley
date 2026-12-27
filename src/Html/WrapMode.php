<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use PocketArc\Galley\WinAnsi;

enum WrapMode
{
    case AllowSplits;
    case KeepWords;
    case BreakAll;
    case BreakAllStrict;
    case NoWrap;

    // CSS Text treats Unicode line-break classes AL, AI, and NU as letters for word breaking.
    private const string LETTERS = WinAnsi::UPPER.WinAnsi::LOWER.WinAnsi::OTHER_LOWER.'0123456789#&*<=>@^_`~'
        ."\x95\x86\x87\x88\x98\x99\xa6\xa7\xa8\xa9\xaa\xac\xae\xaf"
        ."\xb2\xb3\xb6\xb7\xb8\xb9\xba\xbc\xbd\xbe\xd7\xf7";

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
