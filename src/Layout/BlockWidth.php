<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use InvalidArgumentException;
use PocketArc\Galley\Css\ComputedLength;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\OverflowMarker;
use PocketArc\Galley\Html\Block;

final class BlockWidth
{
    public readonly bool $allowsTextOverflow;
    public readonly ?string $overflowMarker;
    public private(set) int $content;
    public private(set) int $outerWidth;
    public private(set) int|float $borderOffset;
    public private(set) int|float $contentOffset;
    private readonly int|Length|ComputedLength|null $width;
    private readonly int|Length|ComputedLength|null $minimumWidth;
    private readonly int|Length|ComputedLength|null $maximumWidth;
    private readonly int|Length|ComputedLength|null $marginLeft;
    private readonly int|Length|ComputedLength|null $marginRight;
    private readonly int|Length|ComputedLength $paddingLeft;
    private readonly int|Length|ComputedLength $paddingRight;
    private readonly int $borderLeft;
    private readonly int $borderRight;
    private readonly bool $borderBox;
    private ?int $measuredAt = null;
    private ?string $error = null;

    public function __construct(Block $block, private readonly ?self $parent, private readonly LineBreaker $breaker)
    {
        $this->overflowMarker = $block->clipX && $block->textOverflow instanceof OverflowMarker
            ? $block->textOverflow->text : null;
        $this->allowsTextOverflow = $block->scrollContainer || $this->overflowMarker !== null
            || ($parent->allowsTextOverflow ?? false);
        $this->width = $block->width;
        $this->minimumWidth = $block->minimumWidth;
        $this->maximumWidth = $block->maximumWidth;
        $this->marginLeft = $block->marginLeft;
        $this->marginRight = $block->marginRight;
        $this->paddingLeft = $block->paddingLeft;
        $this->paddingRight = $block->paddingRight;
        $this->borderLeft = $block->borderLeft;
        $this->borderRight = $block->borderRight;
        $this->borderBox = $block->borderBox;
    }

    public function needsMeasurement(): bool
    {
        return $this->width !== null || $this->minimumWidth !== null || $this->maximumWidth !== null
            || ($this->marginLeft ?? 0) !== 0 || ($this->marginRight ?? 0) !== 0
            || $this->paddingLeft !== 0 || $this->paddingRight !== 0
            || $this->borderLeft > 0 || $this->borderRight > 0
            || $this->breaker !== $this->parent?->breaker;
    }

    public function defer(array &$pending): void
    {
        // For empty children, only width constraints depend on the next row's choice of sheet.
        $parent = $this->parent === null ? 0 : spl_object_id($this->parent);
        // Font choice can affect minimum width even for empty siblings of the same size.
        $key = $parent.':'.spl_object_id($this->breaker).':'.$this->borderLeft.':'.$this->borderRight
            .':'.($this->borderBox ? 'b' : 'c').($this->allowsTextOverflow ? 's' : '');
        $group = &$pending;
        foreach ([$this->minimumWidth, $this->maximumWidth, $this->width,
            $this->marginLeft, $this->marginRight, $this->paddingLeft, $this->paddingRight] as $size) {
            if ($size instanceof ComputedLength) {
                // Use one width check for empty siblings only when their fixed lengths and signed percentages match.
                foreach ($size->keys() as $part) {
                    $group = &$group[$part];
                }
                $group = &$group['calc'];
                $key .= ':calc';
            } elseif ($size instanceof Length) {
                // Each empty sibling's key would otherwise repeat every digit of a long percentage.
                $group = &$group[$size->key()];
                $key .= ':%';
            } else {
                $key .= ':'.$size;
            }
        }
        $group[$key] = $this;
    }

    private static function pixels(int|Length|ComputedLength $size, int $basis): int
    {
        return match (true) {
            $size instanceof ComputedLength => $size->pixels($basis),
            $size instanceof Length => $size->resolve(percentOf: $basis),
            default => $size,
        };
    }

    public function verticalMargin(Length|ComputedLength $margin, int $printableWidth): int
    {
        return Length::nonnegativeMargin($this->verticalLength($margin, $printableWidth));
    }

    public function childMargin(Length|ComputedLength $margin, int $printableWidth): int
    {
        $this->measure($printableWidth);

        return Length::nonnegativeMargin(self::pixels($margin, $this->content));
    }

    public function verticalLength(Length|ComputedLength $length, int $printableWidth): int
    {
        $error = $this->parent?->measure($printableWidth);
        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        // In horizontal writing, percentage margins on all four sides are calculated from the containing
        // block's content width.
        return self::pixels($length, $this->parent->content ?? $printableWidth);
    }

    public static function contentSize(int $available, int $included, ?int $width, ?int $minimum, ?int $maximum): int
    {
        $width ??= $available + $included;
        if ($maximum !== null) {
            $width = min($width, $maximum);
        }
        if ($minimum !== null) {
            $width = max($width, $minimum);
        }

        return max(0, $width - $included);
    }

    private function resolve(int $basis): void
    {
        $left = Length::nonnegativeMargin(self::pixels($this->marginLeft ?? 0, $basis));
        $right = Length::nonnegativeMargin(self::pixels($this->marginRight ?? 0, $basis));
        $paddingLeft = max(0, self::pixels($this->paddingLeft, $basis));
        $paddingRight = max(0, self::pixels($this->paddingRight, $basis));
        $edges = $paddingLeft + $paddingRight + $this->borderLeft + $this->borderRight;
        $available = $basis - $left - $right - $edges;
        $included = $this->borderBox ? $edges : 0;

        $this->content = self::contentSize($available, $included,
            $this->width === null ? null : self::pixels($this->width, $basis),
            $this->minimumWidth === null ? null : self::pixels($this->minimumWidth, $basis),
            $this->maximumWidth === null ? null : self::pixels($this->maximumWidth, $basis));
        if ($this->content > $available || (!$this->allowsTextOverflow && !$this->breaker->fitsCharacter($this->content))) {
            $this->error ??= 'The block must fit within the available width and be wide enough for at least one character.';
        }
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
