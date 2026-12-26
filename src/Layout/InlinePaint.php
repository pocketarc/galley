<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final readonly class InlinePaint
{
    public function __construct(
        public string $kind,
        private string $color,
        private int $size,
        private int $rise = 0,
        private ?int $offset = null,
        private ?int $thickness = null,
        private string $style = 'solid',
    ) {}

    public function matches(?self $other): bool
    {
        return $other === $this || ($other !== null && $this->kind === $other->kind && $this->color === $other->color
            && $this->size === $other->size && $this->rise === $other->rise && $this->style === $other->style
            && $this->offset === $other->offset && $this->thickness === $other->thickness);
    }

    public function inBlock(int $size): self
    {
        return new self($this->kind, $this->color, $size, 0, $this->offset, $this->thickness, $this->style);
    }

    public function shapes(int|float $left, int|float $width, int|float $baseline): array
    {
        // All 12 built-in font faces specify an underline thickness of 50 units per 1,000-unit em.
        $height = $this->kind === 'background' ? $this->size : ($this->thickness ?? $this->size / 20);
        $offset = $this->offset ?? match ($this->kind) {
            'background' => -0.75 * $this->size,
            'overline' => -0.75 * $this->size - $height,
            'line-through' => -0.275 * $this->size - $height / 2,
            default => $this->size / 10,
        };

        $top = $baseline - $this->rise + $offset;
        if ($this->style !== 'double') {
            $bounds = new Rectangle($this->color, $left, $top, $width, $height);

            return [$this->style === 'solid' ? $bounds : new PatternedLine($bounds, $this->style)];
        }

        $top -= match ($this->kind) {
            'overline' => 2 * $height,
            'line-through' => $height,
            default => 0,
        };

        return [
            new Rectangle($this->color, $left, $top, $width, $height),
            new Rectangle($this->color, $left, $top + 2 * $height, $width, $height),
        ];
    }
}
