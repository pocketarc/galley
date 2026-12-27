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
        // Font-relative lengths use the declaring element's font size. Percentages resolve against the descendant's font size when its line is drawn.
        $this->fixed = $length->pixels($font, $root, null, $viewport);
    }

    public function pixels(int $basis): int
    {
        return $this->length->withPercentages($this->fixed, $basis, 1);
    }
}
