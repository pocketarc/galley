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
        public int $belowBaselinePx = 0,
        public array $tabAdjustments = [],
        public array $strings = [],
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
            $this->sizeChanges, $this->riseChanges, $this->belowBaselinePx, $this->tabAdjustments, $this->strings);
    }

    public function firstLetter(string $defaultLanguage): string
    {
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
            if (preg_match('/\Anl(?:-|\z)/i', $language) && preg_match('/\Anl(?:-|\z)/i', $next)) {
                ++$end;
            }
        }
        // CSS counts opening punctuation and dashes only before the first letter.
        preg_match('/[^\P{P}(\[{\-]*+/Au', $text, $suffix, 0, $end);

        return substr($text, $start, $end - $start).$suffix[0];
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
        $starts = $layers = [];
        // At a line wrap, the space must survive copying without affecting layout.
        foreach ($this->decorationChanges + [strlen($this->text) => []] as $at => $active) {
            for (; $i < $at; ++$i) {
                $font = $this->fontChanges[$i] ?? $font;
                $size = $this->sizeChanges[$i] ?? $size;
                $advance += $size * GlyphWidths::advance($font, $this->text[$i]);
                if ($this->text[$i] === ' ') {
                    ++$spaces;
                    $tabs += $this->tabAdjustments[$i] ?? 0;
                }
            }
            $x = $this->leftPx + $advance / 1000 + $tabs
                + $spaces * $this->wordSpacingPx + $at * $this->letterSpacingPx;
            foreach ($starts as $depth => [$start, $decoration]) {
                if ($decoration->matches($active[$depth] ?? null)) {
                    continue;
                }
                $continues = ($active[$depth]->kind ?? null) === $decoration->kind;
                $width = $x - $start - ($continues ? 0 : $this->letterSpacingPx);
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
