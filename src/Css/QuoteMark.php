<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

enum QuoteMark: string
{
    case Open = 'open-quote';
    case Close = 'close-quote';
    case NoOpen = 'no-open-quote';
    case NoClose = 'no-close-quote';

    public const array DEFAULT_PAIRS = [['"', '"'], ["'", "'"]];

    public function advance(int &$depth): ?int
    {
        if ($this === self::Open || $this === self::NoOpen) {
            return $depth++;
        }

        // An unmatched closing quotation mark must leave quotation depth at zero.
        return $depth === 0 ? null : --$depth;
    }

    public function insert(array $pairs, int &$depth): string
    {
        $level = $this->advance($depth);
        if ($level === null || $pairs === [] || $this === self::NoOpen || $this === self::NoClose) {
            return '';
        }

        return $pairs[min($level, count($pairs) - 1)][$this === self::Open ? 0 : 1];
    }
}
