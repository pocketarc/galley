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

    public function insert(array $pairs, int &$depth): string
    {
        $opening = $this === self::Open || $this === self::NoOpen;
        if (!$opening && $depth === 0) {
            return '';
        }
        $level = $opening ? $depth++ : --$depth;
        if ($pairs === [] || $this === self::NoOpen || $this === self::NoClose) {
            return '';
        }

        return $pairs[min($level, count($pairs) - 1)][$opening ? 0 : 1];
    }
}
