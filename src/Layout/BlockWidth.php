<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use InvalidArgumentException;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\LengthSum;
use PocketArc\Galley\Html\Block;

final class BlockWidth
{
    public private(set) int $content;
    public private(set) int $outerWidth;
    public private(set) int|float $borderOffset;
    public private(set) int|float $contentOffset;
    private readonly int|Length|null $width;
    private readonly int|Length|null $minimumWidth;
    private readonly int|Length|null $maximumWidth;
    private readonly int|Length|null $marginLeft;
    private readonly int|Length|null $marginRight;
    private readonly int|Length $paddingLeft;
    private readonly int|Length $paddingRight;
    private readonly ?LengthSum $percentageIndent;
    private readonly int $borderLeft;
    private readonly int $borderRight;
    private readonly bool $borderBox;
    private ?int $measuredAt = null;
    private ?string $error = null;

    public function __construct(Block $block, private readonly ?self $parent, private readonly int $characterWidth)
    {
        $this->width = $block->width;
        $this->minimumWidth = $block->minimumWidth;
        $this->maximumWidth = $block->maximumWidth;
        $this->marginLeft = $block->marginLeft;
        $this->marginRight = $block->marginRight;
        $this->paddingLeft = $block->paddingLeft;
        $this->paddingRight = $block->paddingRight;
        $indent = $block->alignment->indent?->length;
        $this->percentageIndent = $indent instanceof LengthSum ? $indent : null;
        $this->borderLeft = $block->borderLeft;
        $this->borderRight = $block->borderRight;
        $this->borderBox = $block->borderBox;
    }

    public function needsMeasurement(): bool
    {
        return $this->width !== null || $this->minimumWidth !== null || $this->maximumWidth !== null
            || ($this->marginLeft ?? 0) !== 0 || ($this->marginRight ?? 0) !== 0
            || $this->paddingLeft !== 0 || $this->paddingRight !== 0
            || $this->borderLeft > 0 || $this->borderRight > 0 || $this->percentageIndent !== null
            || $this->characterWidth !== $this->parent?->characterWidth;
    }

    public function defer(array &$pending): void
    {
        // For empty children, only width constraints depend on the next row's choice of sheet.
        $parent = $this->parent === null ? 0 : spl_object_id($this->parent);
        // Font choice can affect minimum width even for empty siblings of the same size.
        $key = $parent.':'.$this->characterWidth.':'.$this->borderLeft.':'.$this->borderRight
            .':'.($this->borderBox ? 'b' : 'c');
        $group = &$pending;
        foreach ([$this->minimumWidth, $this->maximumWidth, $this->width,
            $this->marginLeft, $this->marginRight, $this->paddingLeft, $this->paddingRight] as $size) {
            if ($size instanceof Length) {
                // Each empty sibling's key would otherwise repeat every digit of a long percentage.
                $group = &$group[$size->key()];
                $key .= ':%';
            } else {
                $key .= ':'.$size;
            }
        }
        if ($this->percentageIndent !== null) {
            $key .= ':'.$this->percentageIndent->fixedPx;
            foreach ($this->percentageIndent->terms as [$sign, $term]) {
                $group = &$group[$term->key()];
                $key .= ':'.$sign;
            }
        }
        $group[$key] = $this;
    }

    private static function pixels(int|Length $size, int $basis): int
    {
        return $size instanceof Length ? $size->resolve(percentOf: $basis) : $size;
    }

    private function resolve(int $basis): void
    {
        $left = self::pixels($this->marginLeft ?? 0, $basis);
        $right = self::pixels($this->marginRight ?? 0, $basis);
        $paddingLeft = self::pixels($this->paddingLeft, $basis);
        $edges = $paddingLeft + self::pixels($this->paddingRight, $basis) + $this->borderLeft + $this->borderRight;
        $available = $basis - $left - $right - $edges;
        $included = $this->borderBox ? $edges : 0;

        $width = $this->width === null ? $available + $included : self::pixels($this->width, $basis);
        if ($this->maximumWidth !== null) {
            $width = min($width, self::pixels($this->maximumWidth, $basis));
        }
        if ($this->minimumWidth !== null) {
            $width = max($width, self::pixels($this->minimumWidth, $basis));
        }
        $this->content = max(0, $width - $included);
        if ($this->content > $available || $this->content < $this->characterWidth) {
            $this->error ??= 'The block must fit within the available width and be wide enough for at least one character.';
        }
        $this->percentageIndent?->resolvePercentage($this->content);
        if ($this->marginLeft === null) {
            $free = max(0, $available - $this->content);
            $left = $this->marginRight === null ? $free / 2 : $free;
        }
        $this->borderOffset = ($this->parent->contentOffset ?? 0) + $left;
        $this->contentOffset = $this->borderOffset + $this->borderLeft + $paddingLeft;
        $this->outerWidth = $this->content + $edges;
    }

    public function measure(int $printableWidth): ?string
    {
        if ($this->measuredAt === $printableWidth) {
            return $this->error;
        }
        $this->error = $this->parent?->measure($printableWidth);
        try {
            $this->resolve($this->parent->content ?? $printableWidth);
        } catch (InvalidArgumentException $error) {
            $this->error ??= $error->getMessage();
            $this->content = $this->outerWidth = $this->borderOffset = $this->contentOffset = 0;
        }
        $this->measuredAt = $printableWidth;

        return $this->error;
    }
}
