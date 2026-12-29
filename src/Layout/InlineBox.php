<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Font;

final readonly class InlineBox
{
    public int $above;
    public int $below;

    public function __construct(
        public Font $face,
        public int $sizePx,
        int $lineHeightPx,
        ?self $parent = null,
    ) {
        $normalHeight = Length::normalLineHeight($sizePx);
        $normalBaseline = LineBreaker::normalBaseline($sizePx);
        // To balance the space above and below the text, round the baseline to the nearest pixel,
        // with ties toward +Y (down the page).
        $baseline = intdiv(2 * $normalBaseline + $lineHeightPx - $normalHeight + 1, 2);
        $this->above = max($baseline, $parent->above ?? $baseline);
        $this->below = max($lineHeightPx - $baseline, $parent->below ?? $lineHeightPx - $baseline);
    }
}
