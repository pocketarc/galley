<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Font;
use PocketArc\Galley\GlyphWidths;
use PocketArc\Galley\Html\Bookmark;
use PocketArc\Galley\Html\Language;
use PocketArc\Galley\Html\TextRole;

final readonly class TextLine
{
    public function __construct(
        public string $text,
        public int|float $leftPx,
        public int|float $baselinePx,
        public int $fontSizePx,
        public int $paragraph = 0,
        public bool $spaceAfter = false,
        public string $color = Color::BLACK,
        public float $wordSpacingPx = 0,
        public float $letterSpacingPx = 0,
        public ?string $original = null,
        public TextRole $role = TextRole::P,
        public ?Bookmark $bookmark = null,
        public ?Language $language = null,
        public Font $font = Font::Courier,
        public int $baselineOffsetPx = 0,
        public array $colorChanges = [],
        public array $languageChanges = [],
        public array $fontChanges = [],
        private array $decorationChanges = [],
        public array $sizeChanges = [],
        private ?int $blockFontSizePx = null,
        public array $riseChanges = [],
    ) {}

    public function at(
        int|float $left,
        int|float $baseline,
        float $extraWordSpacing = 0,
        float $extraLetterSpacing = 0,
    ): self {
        return new self($this->text, $left, $baseline, $this->fontSizePx, $this->paragraph,
            $this->spaceAfter, $this->color, $this->wordSpacingPx + $extraWordSpacing,
            $this->letterSpacingPx + $extraLetterSpacing, $this->original,
            $this->role, $this->bookmark, $this->language, $this->font, $this->baselineOffsetPx,
            $this->colorChanges, $this->languageChanges, $this->fontChanges, $this->decorationChanges,
            $this->sizeChanges, $this->blockFontSizePx, $this->riseChanges);
    }

    public function textTopPx(): int|float
    {
        $size = $this->fontSizePx;
        $rise = 0;
        $sizes = $this->sizeChanges;
        $rises = $this->riseChanges;
        $at = 0;
        $top = PHP_INT_MAX;
        do {
            if (key($sizes) === $at) {
                $size = $sizes[$at];
                next($sizes);
            }
            if (key($rises) === $at) {
                $rise = $rises[$at];
                next($rises);
            }
            $top = min($top, $this->baselinePx - $rise - LineBreaker::normalBaseline($size));
            $at = min(key($sizes) ?? PHP_INT_MAX, key($rises) ?? PHP_INT_MAX);
        } while ($at < strlen($this->text));

        return $top;
    }

    public function decorations(): array
    {
        if ($this->decorationChanges === []) {
            return [];
        }

        $font = $this->font;
        $size = $this->fontSizePx;
        $advance = $spaces = $i = 0;
        $blockSize = $this->blockFontSizePx ?? $this->fontSizePx;
        $backgrounds = new InlinePaint($this->baselinePx, $blockSize, $this->letterSpacingPx);
        $lines = new InlinePaint($this->baselinePx, $blockSize, $this->letterSpacingPx);
        // At a line wrap, the space must survive copying without affecting layout.
        foreach ($this->decorationChanges + [strlen($this->text) => null] as $at => $style) {
            for (; $i < $at; ++$i) {
                $font = $this->fontChanges[$i] ?? $font;
                $size = $this->sizeChanges[$i] ?? $size;
                $advance += $size * GlyphWidths::advance($font, $this->text[$i]);
                if ($this->text[$i] === ' ') {
                    ++$spaces;
                }
            }
            $x = $this->leftPx + $advance / 1000
                + $spaces * $this->wordSpacingPx + $at * $this->letterSpacingPx;
            $backgrounds->change($style?->background, $x);
            $lines->change($style?->active, $x);
        }

        return $backgrounds->rectangles() + $lines->rectangles();
    }
}
