<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Css\FirstLetter;
use PocketArc\Galley\Font;
use PocketArc\Galley\GlyphWidths;
use PocketArc\Galley\Html\Bookmark;
use PocketArc\Galley\Html\Language;
use PocketArc\Galley\Html\TextRole;
use PocketArc\Galley\Html\TextRun;
use PocketArc\Galley\WinAnsi;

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
        public int $belowBaselinePx = 0,
        public array $tabAdjustments = [],
        public array $stringBlocks = [],
        public array $markers = [],
        public ?int $structure = null,
        public ?Clip $clip = null,
        public int $hyphenLength = 0,
        public array $spacingChanges = [],
    ) {}

    public function at(
        int|float $left,
        int|float $baseline,
        float $extraWordSpacing = 0,
        float $extraLetterSpacing = 0,
        array $markers = [],
        ?Clip $clip = null,
    ): self {
        return new self($this->text, $left, $baseline, $this->fontSizePx, $this->paragraph,
            $this->spaceAfter, $this->color, $this->wordSpacingPx + $extraWordSpacing,
            $this->letterSpacingPx + $extraLetterSpacing, $this->original,
            $this->role, $this->bookmark, $this->language, $this->font, $this->baselineOffsetPx,
            $this->colorChanges, $this->languageChanges, $this->fontChanges, $this->decorationChanges,
            $this->sizeChanges, $this->riseChanges, $this->belowBaselinePx, $this->tabAdjustments, $this->stringBlocks, $markers,
            $this->structure, $clip, $this->hyphenLength, $this->spacingChanges);
    }

    public function sourceText(): string
    {
        $source = $this->original === null ? $this->text : str_replace(TextRun::CONTINUATION, '', $this->original);

        return WinAnsi::decode($this->hyphenLength === 0 ? $source : substr($source, 0, -$this->hyphenLength));
    }

    public function firstLetter(string $defaultLanguage): string
    {
        return FirstLetter::from($this->sourceText(), $this->language->tag ?? $defaultLanguage,
            $this->languageChanges, glyphOffsets: true);
    }

    public function decorations(): array
    {
        if ($this->decorationChanges === []) {
            return [];
        }

        $font = $this->font;
        $size = $this->fontSizePx;
        $advance = $spaces = $i = 0;
        $tabs = 0;
        $wordDelta = $letterDelta = $adjustment = 0;
        $starts = $layers = [];
        // At a line wrap, the space must survive copying without affecting layout.
        foreach ($this->decorationChanges + [strlen($this->text) => []] as $at => $active) {
            for (; $i < $at; ++$i) {
                $font = $this->fontChanges[$i] ?? $font;
                $size = $this->sizeChanges[$i] ?? $size;
                $advance += $size * GlyphWidths::advance($font, $this->text[$i]);
                [$wordDelta, $letterDelta] = $this->spacingChanges[$i] ?? [$wordDelta, $letterDelta];
                $adjustment += $letterDelta;
                if ($this->text[$i] === ' ') {
                    $adjustment += $wordDelta;
                    ++$spaces;
                }
                $tabs += $this->tabAdjustments[$i] ?? 0;
            }
            $x = $this->leftPx + $advance / 1000 + $tabs + $adjustment
                + $spaces * $this->wordSpacingPx + $at * $this->letterSpacingPx;
            foreach ($starts as $depth => [$start, $decoration]) {
                if ($decoration->matches($active[$depth] ?? null)) {
                    continue;
                }
                $continues = ($active[$depth]->kind ?? null) === $decoration->kind;
                $width = $x - $start - ($continues ? 0 : $this->letterSpacingPx + $letterDelta);
                if ($width > 0) {
                    foreach ($decoration->shapes($start, $width, $this->baselinePx) as $shape) {
                        $layers[$depth][] = [$decoration->kind, $shape];
                    }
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
            foreach ($layer as [$kind, $shape]) {
                $lines[$kind][] = $shape;
            }
        }

        return $lines;
    }
}
