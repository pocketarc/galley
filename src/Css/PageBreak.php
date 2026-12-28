<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

enum PageBreak: string
{
    case Auto = 'auto';
    case Avoid = 'avoid';
    case Forced = 'page';
    case Left = 'left';
    case Right = 'right';

    public function forcesPage(): bool
    {
        return $this !== self::Auto && $this !== self::Avoid;
    }

    public function specifiesSide(): bool
    {
        return $this === self::Left || $this === self::Right;
    }

    public function parity(bool $startsLeft): ?int
    {
        return match ($this) {
            self::Left => $startsLeft ? 0 : 1,
            self::Right => $startsLeft ? 1 : 0,
            default => null,
        };
    }

    public function combine(self $other): self
    {
        return match (true) {
            $other->specifiesSide() => $other,
            $this->forcesPage() => $this,
            $other === self::Forced => $other,
            $this === self::Avoid || $other === self::Avoid => self::Avoid,
            default => self::Auto,
        };
    }
}
