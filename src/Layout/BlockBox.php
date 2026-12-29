<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Closure;
use Generator;
use InvalidArgumentException;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Css\ListSymbol;
use PocketArc\Galley\Css\PageBreak;
use PocketArc\Galley\Css\TextAlignment;
use PocketArc\Galley\Html\Block;
use PocketArc\Galley\Html\Bookmark;
use PocketArc\Galley\Html\Language;
use PocketArc\Galley\Html\ListMarker;
use PocketArc\Galley\Html\TextRole;
use PocketArc\Galley\Html\WrapMode;
use PocketArc\Galley\Paper;

final class BlockBox
{
    public int $top;
    public ?int $bottom = null;
    public private(set) int $topInset;
    public private(set) int $bottomInset;
    public private(set) ?string $topError = null;
    public private(set) ?string $bottomError = null;
    public bool $variablePadding { get => !is_int($this->block->paddingTop) || !is_int($this->block->paddingBottom); }
    private int $includedHeight { get => $this->block->borderBox ? $this->topInset + $this->bottomInset : 0; }
    public int $minimumHeight {
        get {
            $minimum = max(0, $this->block->minimumHeight - $this->includedHeight);
            if ($this->block->intrinsicHeight === 0) {
                return $minimum;
            }
            // Intrinsic height measures content, so borders and padding are not subtracted.
            return max($minimum, min($this->block->intrinsicHeight, $this->maximumHeight ?? PHP_INT_MAX));
        }
    }
    public ?int $maximumHeight {
        get => $this->block->maximumHeight === null ? null : max(0, $this->block->maximumHeight - $this->includedHeight);
    }
    public int $reservedHeight {
        get => $this->block->minimumHeight > 0 && !$this->block->borderBox
            ? $this->block->minimumHeight + $this->topInset + $this->bottomInset
            : $this->block->minimumHeight;
    }
    public readonly BlockWidth $constraint;
    public readonly ?Language $language;
    public string $color { get => $this->block->color; }
    public array $decorations { get => $this->block->decorations; }
    public TextAlignment $alignment { get => $this->block->alignment; }
    public ?ListMarker $insideMarker { get => $this->block->marker?->inside ? $this->block->marker : null; }
    public WrapMode $wrapping { get => $this->block->wrapping; }
    public readonly TextRole $role;
    public readonly ?Bookmark $bookmark;
    public private(set) int|float $contentLeft;
    public private(set) int $contentWidth;
    private int|float $left;
    private int $width;
    private readonly ?self $closingParent;
    public ?TrailingMargins $trailingMargins = null;

    public function watchTrailingMargins(Closure $breakerFor, Closure $blockPaper): ?TrailingMargins
    {
        if (!$this->block->children instanceof Closure || ($this->closingParent === null && !$this->block->flowRoot
            && $this->block->borderBottom === 0 && $this->block->paddingBottom === 0)) {
            return null;
        }

        return $this->trailingMargins = new TrailingMargins($this->block->children,
            $this->block->height === null ? null : $this->minimumHeight, $this->constraint, $breakerFor, $blockPaper);
    }

    public function __construct(
        private readonly Block $block,
        ?self $parent,
        public readonly LineBreaker $breaker,
        bool $checkParentEdge = false,
    ) {
        $this->closingParent = $checkParentEdge ? $parent : null;
        $this->constraint = new BlockWidth($block, $parent?->constraint, $breaker);
        $this->topInset = $block->borderTop + (is_int($block->paddingTop) ? $block->paddingTop : 0);
        $this->bottomInset = $block->borderBottom + (is_int($block->paddingBottom) ? $block->paddingBottom : 0);
        $this->language = $block->language ?? $parent?->language;
        $this->role = $block->continuesParagraph && $parent !== null ? $parent->role : $block->role;
        $this->bookmark = $block->continuesParagraph ? $parent?->bookmark : $block->bookmark;
    }

    public function reservesSpace(): bool
    {
        return $this->minimumHeight > 0 || $this->topInset > 0 || $this->bottomInset > 0
            || $this->topError !== null || $this->bottomError !== null;
    }

    public function children(): iterable
    {
        // Percentage height requires a definite content height. A minimum height does not stop the parent from
        // growing with its contents.
        $children = $this->block->children;

        return $children instanceof Closure ? $children($this->block->height === null ? null : $this->minimumHeight) : $children;
    }

    public function measurePadding(Paper $paper): void
    {
        if (!is_int($this->block->paddingTop)) {
            $this->topError = null;
            try {
                $padding = $this->constraint->verticalLength($this->block->paddingTop, $paper->printableWidthPx);
                $this->topInset = $this->block->borderTop + max(0, $padding);
            } catch (InvalidArgumentException $error) {
                $this->topError = $error->getMessage();
                $this->topInset = $this->block->borderTop;
            }
        }
        $this->measureBottomPadding($paper);
    }

    public function measureBottomPadding(Paper $paper): void
    {
        if (is_int($this->block->paddingBottom)) {
            return;
        }
        $this->bottomError = null;
        try {
            $padding = $this->constraint->verticalLength($this->block->paddingBottom, $paper->printableWidthPx);
            $this->bottomInset = $this->block->borderBottom + max(0, $padding);
        } catch (InvalidArgumentException $error) {
            $this->bottomError = $error->getMessage();
            $this->bottomInset = $this->block->borderBottom;
        }
    }

    public function bottomMargin(Paper $paper): int
    {
        $margin = $this->block->marginBottom;

        return is_int($margin) ? $margin : $this->constraint->verticalMargin($margin, $paper->printableWidthPx);
    }

    public function closingSpace(Paper $paper, ?int $margin = null): int
    {
        $this->measureBottomPadding($paper);
        $space = $this->bottomInset;
        $before = PageBreak::Auto;
        // For text, the last line must fit with the collapsed trailing margins. Galley has already counted the
        // child margins for a preceding empty row.
        if ($margin === null) {
            $margin = $this->trailingMargins === null ? 0 : $this->trailingMargins->pixels($paper, $before);
            if ($margin === null) {
                // A positive length gives the empty block its own row, so the preceding row ends above the
                // parent's bottom edge.
                return 0;
            }
            if ($this->block->containsLayout && $before->forcesPage()) {
                return 0;
            }
            if ($this->bottomInset > 0 || $this->block->flowRoot) {
                $space += $margin;
                $margin = 0;
            }
        }
        // When nested blocks end on the same row, their bottom margins collapse up to the first block with a
        // bottom border, bottom padding or its own formatting context.
        $child = $this;
        while (($parent = $child->closingParent) !== null) {
            try {
                $margin = max($margin, $child->bottomMargin($paper));
            } catch (InvalidArgumentException) {
                // A percentage margin can resolve to a fraction of a pixel on one sheet and a whole number of
                // pixels on the next.
            }
            $before = $child->block->breakAfter->combine($before);
            if ($parent->trailingMargins !== null) {
                $trailing = $parent->trailingMargins->pixels($paper, $before);
                if ($trailing === null) {
                    break;
                }
                $margin = max($margin, $trailing);
            }
            if ($parent->block->containsLayout && $before->forcesPage()) {
                break;
            }
            $parent->measureBottomPadding($paper);
            if ($parent->bottomInset > 0 || $parent->block->flowRoot) {
                $space += $margin + $parent->bottomInset;
                $margin = 0;
            }
            $child = $parent;
        }

        return $space;
    }

    public function measure(Paper $paper): ?string
    {
        $error = $this->constraint->measure($paper->printableWidthPx);
        $this->contentLeft = $paper->printableLeftPx + $this->constraint->contentOffset;
        $this->contentWidth = $this->constraint->content;
        $this->left = $paper->printableLeftPx + $this->constraint->borderOffset;
        $this->width = $this->constraint->outerWidth;

        return $error;
    }

    public function insideAdvance(LineBreaker $breaker, int $available): int
    {
        $marker = $this->insideMarker;
        if ($marker === null) {
            return 0;
        }
        $limit = $available * 1000;
        $width = is_string($marker->content) ? $breaker->advanceIfFits($marker->content, $limit)
            : $marker->font->sizePx * 1000;
        if ($width === null || $width > $limit) {
            throw new InvalidArgumentException('The inside list marker is too wide for the first line.');
        }

        return $width;
    }

    public function outline(int $pageTop, int $pageBottom, int $printableTop, ?Clip $clip): ?Outline
    {
        if ($this->block->outline === null) {
            return null;
        }
        $top = max($pageTop, $this->top);
        $bottom = min($pageBottom, $this->bottom ?? $pageBottom);

        [$color, $width, $distance, $style] = $this->block->outline;

        return new Outline($this->left, $printableTop + $top - $pageTop, $this->width, $bottom - $top,
            $color, $width, $distance, $style, $clip);
    }

    public function clip(?Clip $outer, Paper $paper, int $pageTop, int $pageBottom): ?Clip
    {
        $block = $this->block;
        if (!$block->clipX && !$block->clipY) {
            return $outer;
        }
        $left = $outer->left ?? 0;
        $right = $outer->right ?? $paper->widthPx;
        $top = $outer->top ?? 0;
        $bottom = $outer->bottom ?? $paper->heightPx;
        // For scroll containers, the clipping area may shrink, the clipping edge stays within the padding edge,
        // and border-box offsets have no effect.
        if ($block->scrollContainer && $block->clipMargin > 0) {
            $left = max($left, $this->left + $block->borderLeft);
            $right = min($right, $this->left + $this->width - $block->borderRight);
            $offset = $paper->printableTopPx - $pageTop;
            $end = $this->bottom === null ? $pageBottom : min($pageBottom, $this->bottom - $block->borderBottom);
            $top = max($top, $offset + max($pageTop, $this->top + $block->borderTop));
            $bottom = min($bottom, $offset + $end);
        }
        $margin = $block->clipMargin;
        if ($block->clipX) {
            [$start, $end] = match ($block->clipEdge) {
                'content-box' => [$this->contentLeft, $this->contentLeft + $this->contentWidth],
                'border-box' => [$this->left, $this->left + $this->width],
                default => [$this->left + $block->borderLeft, $this->left + $this->width - $block->borderRight],
            };
            $left = max($left, $start - $margin);
            $right = min($right, $end + $margin);
        }
        if ($block->clipY) {
            [$before, $after] = match ($block->clipEdge) {
                'content-box' => [$this->topInset, $this->bottomInset],
                'border-box' => [0, 0],
                default => [$block->borderTop, $block->borderBottom],
            };
            $offset = $paper->printableTopPx - $pageTop;
            $end = $this->bottom === null ? $pageBottom : min($pageBottom, $this->bottom - $after);
            $top = max($top, $offset + max($pageTop, $this->top + $before) - $margin);
            $bottom = min($bottom, $offset + $end + $margin);
        }

        return new Clip($left, $top, max($left, $right), max($top, $bottom));
    }

    public function marker(
        Paper $paper,
        int|float $baseline,
        LineBreaker $breaker,
        int|float $lineLeft,
        ?Clip $clip,
    ): TextLine|Bullet
    {
        $this->measure($paper);
        $marker = $this->block->marker;
        $font = $marker->font;
        $content = $marker->content;
        if ($content instanceof ListSymbol) {
            $unit = $font->sizePx / 16;
            $left = $marker->inside ? $lineLeft + $unit : $this->markerLeft(15 * $unit);

            return new Bullet($content, new Rectangle($marker->color, $left,
                $baseline - 8 * $unit, 6 * $unit, 6 * $unit), $clip);
        }
        $left = $lineLeft;
        if (!$marker->inside) {
            $advance = $breaker->advanceIfFits($content, $paper->widthPx * 1000);
            $left = $this->markerLeft($advance === null ? null : $advance / 1000);
        }
        $space = str_ends_with($content, ' ');

        return new TextLine($space ? substr($content, 0, -1) : $content,
            $left, $baseline, $font->sizePx,
            spaceAfter: $space, color: $marker->color, language: $this->language, font: $font->face, clip: $clip);
    }

    private function markerLeft(int|float|null $width): int|float
    {
        if ($width === null || $width > $this->left) {
            throw new InvalidArgumentException('Increase the list indentation so that the marker fits on the sheet.');
        }

        return $this->left - $width;
    }

    public function shapes(int $pageTop, int $pageBottom, int $printableTop): Generator
    {
        $block = $this->block;
        $offset = $printableTop - $pageTop;
        $top = max($this->top + $block->borderTop, $pageTop);
        $bottom = $this->bottom === null ? $pageBottom : min($this->bottom - $block->borderBottom, $pageBottom);
        $height = $bottom - $top;

        if ($block->borderColors !== []) {
            $first = $this->top >= $pageTop ? $block->borderTop : 0;
            $last = $this->bottom !== null && $this->bottom <= $pageBottom ? $block->borderBottom : 0;
            $outerTop = $top + $offset - $first;
            $outerHeight = $height + $first + $last;
            $fillBorderBox = $block->background !== null && $block->backgroundClip === 'border-box'
                && (array_any($block->borderColors, Color::hasTransparency(...))
                    || array_intersect($block->borderStyles, ['double', 'dotted', 'dashed']) !== []);
            if ($fillBorderBox && $outerHeight > 0) {
                yield new Rectangle($block->background, $this->left, $outerTop, $this->width, $outerHeight);
            }
            foreach (BorderGroup::layers($block->borderColors, [$first, $block->borderRight, $last, $block->borderLeft],
                $this->left, $outerTop, $this->width, $outerHeight, $block->borderStyles) as $shape) {
                yield $shape;
            }
            if ($fillBorderBox) {
                return;
            }
        }
        if ($block->background === null || $height <= 0) {
            return;
        }
        if ($block->backgroundClip !== 'content-box') {
            yield new Rectangle($block->background, $this->left + $block->borderLeft, $top + $offset,
                $this->width - $block->borderLeft - $block->borderRight, $height);
            return;
        }

        $top = max($this->top + $this->topInset, $pageTop);
        $bottom = $this->bottom === null ? $pageBottom : min($this->bottom - $this->bottomInset, $pageBottom);
        if ($bottom > $top) {
            yield new Rectangle($block->background, $this->contentLeft, $top + $offset,
                $this->contentWidth, $bottom - $top);
        }
    }
}
