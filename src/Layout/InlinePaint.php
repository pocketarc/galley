<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Css\DecorationLine;

final class InlinePaint
{
    private ?DecorationLine $previous = null;
    private array $starts = [];
    private array $layers = [];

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
        while ($previous !== $active) {
            if ($active !== null && $active->depth > ($previous->depth ?? 0)) {
                $this->starts[$active->depth] = $x;
                $active = $active->parent;
                continue;
            }
            $start = $this->starts[$previous->depth];
            $width = $x - $start - $this->letterSpacingPx;
            if ($width > 0) {
                $this->layers[$previous->layer][] = [$previous->kind, $this->rectangle($previous, $start, $width)];
            }
            $previous = $previous->parent;
        }
    }

    private function rectangle(DecorationLine $line, int|float $left, int|float $width): Rectangle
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

        return new Rectangle($line->color, $left, $this->baselinePx - $line->risePx + $offset, $width, $height);
    }

    public function rectangles(): array
    {
        // Paint the parent line first even when it ends after its child.
        ksort($this->layers);
        $lines = [];
        foreach ($this->layers as $layer) {
            foreach ($layer as [$kind, $rectangle]) {
                $lines[$kind][] = $rectangle;
            }
        }

        return $lines;
    }
}
