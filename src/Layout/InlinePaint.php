<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Css\DecorationLine;

final class InlinePaint
{
    private ?DecorationLine $previous = null;
    private array $starts = [];
    private array $paintOrder = [];

    public function __construct(
        private readonly int|float $baselinePx,
        private readonly int $blockFontSizePx,
        private readonly float $letterSpacingPx,
    ) {}

    public function change(?DecorationLine $active, int|float $x): void
    {
        // Extend decorations across a gap only if both characters share them.
        $previous = $this->previous;
        $this->previous = $active;
        $depth = $active->depth ?? 0;
        while ($previous !== $active) {
            if ($active !== null && $active->depth > ($previous->depth ?? 0)) {
                $active = $active->parent;
                continue;
            }
            [$start, $index] = array_pop($this->starts);
            $width = $x - $start - $this->letterSpacingPx;
            if ($width > 0) {
                $this->paintOrder[$index] = [$previous->kind, $this->strokes($previous, $start, $width)];
            }
            $previous = $previous->parent;
        }
        // A parent must paint before its children even when it ends after them.
        while (count($this->starts) < $depth) {
            $this->starts[] = [$x, count($this->paintOrder)];
            $this->paintOrder[] = null;
        }
    }

    private function strokes(DecorationLine $line, int|float $left, int|float $width): array
    {
        // Use the containing block's font size for block decorations even when the line starts with text of a different size.
        $size = $line->inlineSizePx ?? $this->blockFontSizePx;
        $height = $line->kind === 'background' ? $size : ($line->thicknessPx ?? $size / 20);
        $offset = $line->offsetPx ?? match ($line->kind) {
            'background' => -0.75 * $size,
            'overline' => -0.75 * $size - $height,
            'line-through' => -0.275 * $size - $height / 2,
            default => $size / 10,
        };

        $top = $this->baselinePx - $line->risePx + $offset;
        if ($line->style !== 'double') {
            $bounds = new Rectangle($line->color, $left, $top, $width, $height);

            return [$line->style === 'solid' ? $bounds : new PatternedLine($bounds, $line->style)];
        }

        $top -= match ($line->kind) {
            'overline' => 2 * $height,
            'line-through' => $height,
            default => 0,
        };

        return [
            new Rectangle($line->color, $left, $top, $width, $height),
            new Rectangle($line->color, $left, $top + 2 * $height, $width, $height),
        ];
    }

    public function shapes(): array
    {
        $lines = $lastByKind = [];
        foreach ($this->paintOrder as $entry) {
            if ($entry === null) {
                continue;
            }
            [$kind, $strokes] = $entry;
            $last = $lastByKind[$kind] ?? null;
            if ($last !== null && $last[0]->color === $strokes[0]->color && $last == $strokes) {
                continue;
            }
            $lastByKind[$kind] = $strokes;
            foreach ($strokes as $stroke) {
                $lines[$kind][] = $stroke;
            }
        }

        return $lines;
    }
}
