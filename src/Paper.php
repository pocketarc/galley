<?php

declare(strict_types=1);

namespace PocketArc\Galley;

use InvalidArgumentException;

final readonly class Paper
{
    public function __construct(
        public int $widthPx = 816,
        public int $heightPx = 1056,
        public int $marginPx = 48,
    ) {
        if ($marginPx < 0 || $widthPx <= 2 * $marginPx || $heightPx <= 2 * $marginPx) {
            throw new InvalidArgumentException('The page must be at least one character wide and one line high.');
        }
    }
}
