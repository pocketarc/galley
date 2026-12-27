<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Paper;

final readonly class ComputedLength
{
    private int $fixed;

    public function __construct(
        private LengthSum $length,
        ComputedFont $font,
        ComputedFont $root,
        ?Paper $viewport,
    ) {
        // Resolve font and viewport lengths against the declaring element.
        // Resolve percentages against the box dimensions or the decorated text's font size.
        $this->fixed = $length->pixels($font, $root, null, $viewport);
    }

    public function keys(): iterable
    {
        yield $this->fixed;
        yield from $this->length->percentageKeys();
    }

    public function pixels(int $basis): int
    {
        return $this->length->withPercentages($this->fixed, $basis, 1);
    }
}
