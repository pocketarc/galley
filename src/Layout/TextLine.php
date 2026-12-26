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
            $this->sizeChanges, $this->riseChanges);
    }

    public function decorations(): array
    {
        if ($this->decorationChanges === []) {
            return [];
        }

        $font = $this->font;
        $size = $this->fontSizePx;
        $advance = $spaces = $i = 0;
        $starts = $layers = [];
        // At a line wrap, the space must survive copying without affecting layout.
        foreach ($this->decorationChanges + [strlen($this->text) => []] as $at => $active) {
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
            foreach ($starts as $depth => [$start, $decoration]) {
                if (($active[$depth] ?? null) === $decoration) {
                    continue;
                }
                [$kind, $color, $offset, $thickness, $decorationSize, $rise] = $decoration;
                $continues = ($active[$depth][0] ?? null) === $kind;
                $width = $x - $start - ($continues ? 0 : $this->letterSpacingPx);
                if ($width > 0) {
                    // All 12 built-in font faces specify an underline thickness of 50 units per 1,000-unit em.
                    $thickness ??= $decorationSize / 20;
                    $offset ??= match ($kind) {
                        'overline' => -0.75 * $decorationSize - $thickness,
                        'line-through' => -0.275 * $decorationSize - $thickness / 2,
                        default => $decorationSize / 10,
                    };
                    $top = $this->baselinePx - $rise + $offset;
                    $layers[$depth][] = [$kind, new Rectangle($color, $start, $top, $width, $thickness)];
                }
                unset($starts[$depth]);
            }
            foreach ($active as $depth => $decoration) {
                $starts[$depth] ??= [$x, $decoration];
            }
        }
        // Nested decorations must stay on top even when they end first.
        ksort($layers);
        $lines = [];
        foreach ($layers as $layer) {
            foreach ($layer as [$kind, $rectangle]) {
                $lines[$kind][] = $rectangle;
            }
        }

        return $lines;
    }
}
