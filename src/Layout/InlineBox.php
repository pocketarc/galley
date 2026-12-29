<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Css\ComputedFont;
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
        public int $rise = 0,
        private string|int $alignment = 'baseline',
    ) {
        $normalHeight = Length::normalLineHeight($sizePx);
        $normalBaseline = LineBreaker::normalBaseline($sizePx);
        // To balance the space above and below the text, round the baseline to the nearest pixel,
        // with ties toward +Y (down the page).
        $baseline = intdiv(2 * $normalBaseline + $lineHeightPx - $normalHeight + 1, 2);
        $above = $baseline + $rise;
        $below = $lineHeightPx - $above;
        $this->above = max($above, $parent->above ?? $above);
        $this->below = max($below, $parent->below ?? $below);
    }

    public static function forChild(ComputedFont $font, int $parentSize, ?self $parent, string|int $alignment): self
    {
        if ($alignment === 'inherit') {
            $alignment = $parent->alignment ?? 'baseline';
        }
        $shift = match ($alignment) {
            'baseline' => 0,
            'super' => intdiv($parentSize + 1, 3),
            'sub' => -intdiv($parentSize + 2, 5),
            default => $alignment,
        };

        return new self($font->face, $font->sizePx, $font->lineHeightPx, $parent, ($parent->rise ?? 0) + $shift, $alignment);
    }
}
