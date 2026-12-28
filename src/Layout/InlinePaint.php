<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final readonly class InlinePaint
{
    // Use -100 for all 12 built-in faces because each specifies `UnderlinePosition` as -100
    // in its 1,000-unit em metrics.
    private const int UNDERLINE_POSITION = -100;

    public function __construct(
        public string $kind,
        private string $color,
        private int $size,
        private int|float $rise = 0,
        private ?int $offset = null,
        private ?int $thickness = null,
        private string $style = 'solid',
        private ?AlignedSubtree $subtree = null,
        public string $position = 'auto',
    ) {}

    public function onLine(array $shifts): self
    {
        if ($this->subtree === null || $this->position === 'under') {
            return $this;
        }

        return new self($this->kind, $this->color, $this->size, $this->rise + $shifts[spl_object_id($this->subtree)],
            $this->offset, $this->thickness, $this->style, position: $this->position);
    }

    public function matches(?self $other): bool
    {
        // Measure adjacent underlines independently because a decorating box can cover different text heights
        // even when its neighbor has the same CSS.
        return $other === $this || ($other !== null && $this->position !== 'under' && $this->position === $other->position
            && $this->kind === $other->kind && $this->color === $other->color
            && $this->size === $other->size && $this->rise === $other->rise && $this->style === $other->style
            && $this->offset === $other->offset && $this->thickness === $other->thickness);
    }

    public function inBlock(int $size): self
    {
        return new self($this->kind, $this->color, $size, 0, $this->offset, $this->thickness, $this->style,
            position: $this->position);
    }

    public function shapes(int|float $left, int|float $width, int|float $baseline, int|float|null $edge = null): array
    {
        // All 12 built-in font faces specify an underline thickness of 50 units per 1,000-unit em.
        $stroke = $this->kind === 'background' ? $this->size : ($this->thickness ?? $this->size / 20);
        $height = $this->style === 'double' || $this->style === 'wavy' ? 3 * $stroke : $stroke;
        $offset = match ($this->kind) {
            'background' => -0.75 * $this->size,
            'overline' => -0.75 * $this->size - $height,
            'line-through' => -0.275 * $this->size - $height / 2,
            default => match ($this->position) {
                'under' => ($edge ?? $this->size / 4 - $this->rise) + ($this->offset ?? 0),
                'from-font' => -self::UNDERLINE_POSITION * $this->size / 1000 + ($this->offset ?? 0),
                default => $this->offset ?? $this->size / 10,
            },
        };

        $top = $this->position === 'under' ? $baseline + $offset : $baseline - $this->rise + $offset;
        if ($this->style !== 'double') {
            $bounds = new Rectangle($this->color, $left, $top, $width, $height);

            return [$this->style === 'solid' ? $bounds : new PatternedLine($bounds, $this->style)];
        }

        return [
            new Rectangle($this->color, $left, $top, $width, $stroke),
            new Rectangle($this->color, $left, $top + 2 * $stroke, $width, $stroke),
        ];
    }
}
