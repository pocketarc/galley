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
    private readonly int|Length|null $minimumWidth;
    private readonly int|Length|null $maximumWidth;
    private readonly int $insets;
    private readonly int $includedWidth;
    private ?int $measuredAt = null;
    private ?string $error = null;

    public function __construct(Block $block, private readonly ?self $parent)
    {
        $this->width = $block->width;
        $this->minimumWidth = $block->minimumWidth;
        $this->maximumWidth = $block->maximumWidth;
        $edges = $block->paddingLeft + $block->paddingRight + 2 * $block->borderWidth;
        $this->insets = $block->marginLeft + $block->marginRight + $edges;
        $this->includedWidth = $block->borderBox ? $edges : 0;
    }

    public function needsMeasurement(): bool
    {
        return $this->width !== null || $this->minimumWidth !== null || $this->maximumWidth !== null || $this->insets > 0;
    }

    public function defer(array &$pending): void
    {
        // For empty children, only width constraints depend on the next row's choice of sheet.
        $parent = $this->parent === null ? 0 : spl_object_id($this->parent);
        $minimum = self::key($this->minimumWidth);
        $maximum = self::key($this->maximumWidth);
        $width = self::key($this->width);
        $pending[$minimum][$maximum][$width][$parent.':'.$this->insets.':'.$this->includedWidth] = $this;
    }

    private static function key(int|Length|null $size): int|string
    {
        return $size instanceof Length ? $size->key() : $size ?? '';
    }

    private function contentWidth(int|Length $size, int $basis): int
    {
        $pixels = $size instanceof Length ? $size->resolve(percentOf: $basis) : $size;

        return max(0, $pixels - $this->includedWidth);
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
            $this->content = $this->width === null ? max(0, $available) : $this->contentWidth($this->width, $width);
            if ($this->maximumWidth !== null) {
                $this->content = min($this->content, $this->contentWidth($this->maximumWidth, $width));
            }
            if ($this->minimumWidth !== null) {
                $this->content = max($this->content, $this->contentWidth($this->minimumWidth, $width));
            }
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
