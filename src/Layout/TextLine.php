<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final readonly class TextLine
{
    public function __construct(
        public string $text,
        public int $leftPx,
        public int $baselinePx,
        public int $fontSizePx,
    ) {}
}
