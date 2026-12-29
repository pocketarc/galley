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
        public array $linkChanges = [],
        public ?Ellipsis $ellipsis = null,
        private ?Leader $leader = null,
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
            $this->structure, $clip, $this->hyphenLength, $this->spacingChanges, $this->linkChanges, $this->ellipsis,
            $this->leader);
    }

    public function sourceText(): string
    {
        return WinAnsi::decode($this->sourceBytes());
    }

    public function sourceBytes(): string
    {
        $source = $this->original === null ? $this->text : str_replace(TextRun::CONTINUATION, '', $this->original);

        return $this->hyphenLength === 0 ? $source : substr($source, 0, -$this->hyphenLength);
    }

    public function firstLetter(string $defaultLanguage): string
    {
        return FirstLetter::from($this->sourceText(), $this->language->tag ?? $defaultLanguage,
            $this->languageChanges, glyphOffsets: true);
    }

    private function positions(array $changes): iterable
    {
        $font = $this->font;
        $size = $this->fontSizePx;
        $advance = $spaces = $i = 0;
        $tabs = 0;
        $wordDelta = $letterDelta = $adjustment = 0;
        // At a line wrap, the space must survive copying without affecting layout.
        foreach ($changes as $at => $active) {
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
            yield $at => [$active, $x, $this->letterSpacingPx + $letterDelta];
        }
    }

    public function leaderPositions(): array
    {
        if ($this->leader === null) {
            return [];
        }

        $positions = [];
        foreach ($this->positions($this->leader->stops) as [$at, $x]) {
            $positions[$at] = $x;
        }

        return $positions;
    }

    public function linkRanges(): iterable
    {
        $offset = 0;
        $start = $this->leftPx;
        $link = null;
        foreach ($this->positions($this->linkChanges + [strlen($this->text) => null]) as $at => [$next, $x, $gap]) {
            if ($at > $offset) {
                yield $offset => [$link, $start, $x - $gap, $at];
            }
            $offset = $at;
            $link = $next;
            $start = $x;
        }
    }

    private function decorationPositions(): iterable
    {
        $ellipsis = $this->ellipsis;
        if ($ellipsis === null) {
            yield from $this->positions($this->decorationChanges + [strlen($this->text) => []]);
            return;
        }

        // Block decorations cover the ellipsis.
        // Inline backgrounds and decorations end at the last visible character.
        $changes = [];
        foreach ($this->decorationChanges as $at => $active) {
            if ($at >= $ellipsis->offset) {
                break;
            }
            $changes[$at] = $active;
        }
        yield from $this->positions($changes);
        yield [$ellipsis->decorations, $this->leftPx + $ellipsis->prefixWidth / 1000, 0];
        yield [[], $this->leftPx + ($ellipsis->advance + $ellipsis->width) / 1000, 0];
    }

    private function underlineEdges(): array
    {
        $end = $this->ellipsis->offset ?? strlen($this->text);
        $size = $this->fontSizePx;
        $rise = 0;
        $edges = $active = [];
        for ($i = 0; $i < $end; ++$i) {
            if (!isset($this->decorationChanges[$i]) && !isset($this->sizeChanges[$i]) && !isset($this->riseChanges[$i])) {
                continue;
            }
            $size = $this->sizeChanges[$i] ?? $size;
            $rise = $this->riseChanges[$i] ?? $rise;
            $active = $this->decorationChanges[$i] ?? $active;
            $bottom = $size / 4 - $rise;
            foreach ($active as $paint) {
                if ($paint->position === 'under') {
                    $id = spl_object_id($paint);
                    $edges[$id] = max($edges[$id] ?? $bottom, $bottom);
                }
            }
        }
        // The empty marker has no height, so it must not affect the underline position.
        if ($this->ellipsis !== null && $this->ellipsis->text !== '') {
            $bottom = $this->ellipsis->font->sizePx / 4;
            foreach ($this->ellipsis->decorations as $paint) {
                $id = spl_object_id($paint);
                $edges[$id] = max($edges[$id] ?? $bottom, $bottom);
            }
        }

        return $edges;
    }

    public function decorations(): array
    {
        if ($this->decorationChanges === []) {
            return [];
        }

        $starts = $layers = [];
        foreach ($this->decorationPositions() as [$active, $x, $gap]) {
            foreach ($starts as $depth => [$start, $decoration]) {
                if ($decoration->matches($active[$depth] ?? null)) {
                    continue;
                }
                $continues = ($active[$depth]->kind ?? null) === $decoration->kind;
                $width = $x - $start - ($continues ? 0 : $gap);
                if ($width > 0) {
                    $edge = null;
                    if ($decoration->position === 'under') {
                        $edges ??= $this->underlineEdges();
                        $edge = $edges[spl_object_id($decoration)] ?? null;
                    }
                    foreach ($decoration->shapes($start, $width, $this->baselinePx, $edge) as $shape) {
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
