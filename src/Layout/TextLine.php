<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Dom\Element;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Css\Length;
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
        public ?StructureGroup $group = null,
        public array $tabAdjustments = [],
        public array $wordSpacingChanges = [],
        private array $letterSpacingChanges = [],
        public ?Element $stringSource = null,
        private ?string $stringText = null,
        private bool $firstInBlock = true,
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
            $this->sizeChanges, $this->blockFontSizePx, $this->riseChanges, $this->group, $this->tabAdjustments,
            $this->wordSpacingChanges, $this->letterSpacingChanges, $this->stringSource, $this->stringText,
            $this->firstInBlock);
    }

    public function letterSpacingChanges(): array
    {
        $changes = $this->letterSpacingChanges;
        $last = strlen($this->text) - 1;
        if ($last > 0 && !isset($this->tabAdjustments[$last])
            && ($changes === [] ? $this->letterSpacingPx : $changes[array_key_last($changes)]) != 0) {
            $changes[$last] ??= 0;
        }

        return $changes;
    }

    public function textRightPx(): float
    {
        return $this->measure();
    }

    public function verticalTextEdgePx(bool $bottom): int|float
    {
        $size = $this->fontSizePx;
        $rise = 0;
        $sizes = $this->sizeChanges;
        $rises = $this->riseChanges;
        $at = 0;
        $edge = $bottom ? PHP_INT_MIN : PHP_INT_MAX;
        do {
            if (key($sizes) === $at) {
                $size = $sizes[$at];
                next($sizes);
            }
            if (key($rises) === $at) {
                $rise = $rises[$at];
                next($rises);
            }
            $top = $this->baselinePx - $rise - LineBreaker::normalBaseline($size);
            $edge = $bottom ? max($edge, $top + Length::normalLineHeight($size)) : min($edge, $top);
            $at = min(key($sizes) ?? PHP_INT_MAX, key($rises) ?? PHP_INT_MAX);
        } while ($at < strlen($this->text));

        return $edge;
    }

    public function stringValue(int $start = 0, ?int $length = null): string
    {
        $text = $this->stringText ?? $this->original ?? $this->text;
        if ($length !== null || $start !== 0) {
            $text = substr($text, $start, $length);
        }

        return $this->stringText === null ? $text : str_replace(InlineText::NO_BREAK_SPACE, "\u{00a0}", $text);
    }

    public function firstLetter(?string $defaultLanguage, bool $named = false): string
    {
        // If the first line is empty, a later line can hold the bookmark destination but cannot supply the initial.
        if (!$this->firstInBlock) {
            return '';
        }
        $text = $this->original ?? $this->text;
        $start = strspn($text, ' ');
        if (!preg_match('/[\p{P} ]*+[\p{L}\p{N}\p{S}]/Au', $text, $match, 0, $start)) {
            return '';
        }
        $end = $start + strlen($match[0]);
        if (strtolower(substr($text, $end - 1, 2)) === 'ij') {
            $base = $this->language->tag ?? $defaultLanguage;
            $language = $base;
            foreach ($this->languageChanges as $offset => $change) {
                if ($offset >= $end) {
                    break;
                }
                $language = $change->tag ?? $base;
            }
            $next = array_key_exists($end, $this->languageChanges)
                ? ($this->languageChanges[$end]->tag ?? $base) : $language;
            if (Language::isDutch($language) && Language::isDutch($next)) {
                ++$end;
            }
        }
        // CSS includes opening punctuation and dashes in the initial only when they precede the first letter.
        preg_match('/[^\P{P}(\[{\-]*+/Au', $text, $suffix, 0, $end);

        $length = $end - $start + strlen($suffix[0]);

        return $named ? $this->stringValue($start, $length) : substr($text, $start, $length);
    }

    public function decorations(): array
    {
        if ($this->decorationChanges === []) {
            return [];
        }

        $blockSize = $this->blockFontSizePx ?? $this->fontSizePx;
        $backgrounds = new InlinePaint($this->baselinePx, $blockSize);
        $lines = new InlinePaint($this->baselinePx, $blockSize);
        $this->measure($backgrounds, $lines);

        return $backgrounds->shapes() + $lines->shapes();
    }

    private function measure(?InlinePaint $backgrounds = null, ?InlinePaint $lines = null): float
    {
        $font = $this->font;
        $size = $this->fontSizePx;
        $word = $this->wordSpacingPx;
        $letter = $this->letterSpacingPx;
        $letterChanges = $this->letterSpacingChanges();
        $advance = $spacing = $i = 0;
        $x = $this->leftPx;
        // At a line wrap, the space must survive copying without affecting layout.
        foreach ($this->decorationChanges + [strlen($this->text) => null] as $at => $style) {
            for (; $i < $at; ++$i) {
                $font = $this->fontChanges[$i] ?? $font;
                $size = $this->sizeChanges[$i] ?? $size;
                $advance += $size * GlyphWidths::advance($font, $this->text[$i]);
                $letter = $letterChanges[$i] ?? $letter;
                $word = $this->wordSpacingChanges[$i] ?? $word;
                $spacing += $letter;
                if ($this->text[$i] === ' ') {
                    $spacing += $word + ($this->tabAdjustments[$i] ?? 0);
                }
            }
            $x = $this->leftPx + $advance / 1000 + $spacing;
            // A highlight ending at a tab extends to the tab stop.
            $gap = $at === strlen($this->text) || isset($this->tabAdjustments[$at - 1]) ? 0 : $letter;
            $backgrounds?->change($style?->background, $x, $gap);
            $lines?->change($style?->active, $x, $gap);
        }

        return $x;
    }
}
