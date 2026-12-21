<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

enum PageBreak: string
{
    case Auto = 'auto';
    case Avoid = 'avoid';
    case Forced = 'page';

    public function combine(self $other): self
    {
        return match (true) {
            $this === self::Forced || $other === self::Forced => self::Forced,
            $this === self::Avoid || $other === self::Avoid => self::Avoid,
            default => self::Auto,
        };
    }
}
