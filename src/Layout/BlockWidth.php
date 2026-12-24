<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use InvalidArgumentException;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Html\Block;

final class BlockWidth
{
    public private(set) int $content;
    private readonly int|Length|null $width;
    private readonly int $insets;
    private readonly int $includedWidth;
    private ?int $measuredAt = null;
    private ?string $error = null;

    public function __construct(Block $block, private readonly ?self $parent)
    {
        $this->width = $block->width;
        $edges = $block->paddingLeft + $block->paddingRight + 2 * $block->borderWidth;
        $this->insets = $block->marginLeft + $block->marginRight + $edges;
        $this->includedWidth = $block->borderBox && $this->width !== null ? $edges : 0;
    }

    public function defer(array &$pending): void
    {
        // For empty children, only width constraints depend on the next row's choice of sheet.
        $parent = $this->parent === null ? 0 : spl_object_id($this->parent);
        $width = $this->width instanceof Length ? $this->width->key() : $this->width ?? 'auto';
        $pending[$width][$parent.':'.$this->insets.':'.$this->includedWidth] = $this;
    }

    public function measure(int $printableWidth, LineBreaker $breaker): ?string
    {
        if ($this->measuredAt === $printableWidth) {
            return $this->error;
        }
        $this->error = $this->parent?->measure($printableWidth, $breaker);
        $width = $this->parent->content ?? $printableWidth;
        $available = $width - $this->insets;
        try {
            $specified = $this->width instanceof Length
                ? $this->width->resolve(percentOf: $width)
                : $this->width ?? $available;
            $this->content = max(0, $specified - $this->includedWidth);
        } catch (InvalidArgumentException $error) {
            $this->error ??= $error->getMessage();
            $this->content = 0;
        }
        if ($this->content > $available || !$breaker->fitsCharacter($this->content)) {
            $this->error ??= 'The block must fit within the available width and be wide enough for at least one character.';
        }
        $this->measuredAt = $printableWidth;

        return $this->error;
    }
}
