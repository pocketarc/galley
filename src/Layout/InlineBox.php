<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use InvalidArgumentException;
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
        private string $alignment = 'baseline',
        private string|int $shift = 0,
        public ?AlignedSubtree $subtree = null,
    ) {
        $normalHeight = Length::normalLineHeight($sizePx);
        $normalBaseline = intdiv(7 * $sizePx + 4, 8);
        // To balance the space above and below the text, round the baseline to the nearest pixel,
        // with ties toward +Y (down the page).
        $baseline = intdiv(2 * $normalBaseline + $lineHeightPx - $normalHeight + 1, 2);
        $above = $baseline + $rise;
        $below = $lineHeightPx - $above;
        $this->above = max($above, $parent->above ?? $above);
        $this->below = max($below, $parent->below ?? $below);
    }

    public static function forChild(
        ComputedFont $font, ComputedFont $parentFont, ?self $parent, string $alignment, string|int $shift,
    ): self {
        if ($alignment === 'inherit') {
            $alignment = $parent->alignment ?? 'baseline';
        }
        if ($shift === 'inherit') {
            $shift = $parent->shift ?? 0;
        }
        if ($shift === 'top' || $shift === 'center' || $shift === 'bottom') {
            return new self($font->face, $font->sizePx, $font->lineHeightPx, alignment: $alignment,
                shift: $shift, subtree: new AlignedSubtree($shift, $parent));
        }
        $offset = is_int($shift) ? $shift : match ($shift) {
            'super' => intdiv($parentFont->sizePx + 1, 3),
            'sub' => -intdiv($parentFont->sizePx + 2, 5),
            default => throw new InvalidArgumentException($shift),
        };
        $rise = ($parent->rise ?? 0) + $offset;
        if ($alignment !== 'baseline' && $alignment !== 'alphabetic') {
            $difference = self::metric($parentFont, $alignment) - self::metric($font, $alignment);
            $rise += intdiv($difference + ($difference < 0 ? -1000 : 1000), 2000);
        }

        return new self($font->face, $font->sizePx, $font->lineHeightPx, $parent, $rise, $alignment, $shift,
            $parent?->subtree);
    }

    private static function metric(ComputedFont $font, string $alignment): int
    {
        // When halving the x-height or calculating the center of the minus sign, retain the half unit until
        // comparing the two baselines.
        return $font->sizePx * match ($alignment) {
            'middle' => $font->face->xHeight(),
            'mathematical' => $font->face->twiceMathAxis(),
            'hanging' => 1200,
            // The built-in fonts have no ideographic baseline table. For inline backgrounds, use a
            // three-quarter ascent and a one-quarter descent.
            'text-top' => 1500,
            'central' => 500,
            'text-bottom', 'ideographic' => -500,
            default => throw new InvalidArgumentException($alignment),
        };
    }
}
