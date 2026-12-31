<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final readonly class LineSpacing
{
    public function __construct(
        public float $wordPx,
        public float $letterPx,
        public array $tabAdjustments = [],
        public array $wordChanges = [],
        public array $letterChanges = [],
    ) {}
}
