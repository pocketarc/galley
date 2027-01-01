<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;
use InvalidArgumentException;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Css\ListSymbol;
use PocketArc\Galley\Css\TextAlignment;
use PocketArc\Galley\Html\Block;
use PocketArc\Galley\Html\Bookmark;
use PocketArc\Galley\Html\Language;
use PocketArc\Galley\Html\ListMarker;
use PocketArc\Galley\Html\TextRole;
use PocketArc\Galley\Html\TextRun;
use PocketArc\Galley\Html\WrapMode;
use PocketArc\Galley\Paper;

final class BlockBox
{
    public int $top;
    public ?int $bottom = null;
    public readonly BlockWidth $constraint;
    public readonly ?Language $language;
    public ?StructureGroup $group { get => $this->block->group; }
    public string $color { get => $this->block->color; }
    public TextAlignment $alignment { get => $this->block->alignment; }
    public ?ListMarker $insideMarker { get => $this->block->marker?->inside ? $this->block->marker : null; }
    public WrapMode $wrapping { get => $this->block->wrapping; }
    public readonly TextRole $role;
    public readonly ?Bookmark $bookmark;
    public private(set) int|float $contentLeft;
    public private(set) int $contentWidth;
    private int|float $left;
    private int $width;
    private readonly ?LineBreaker $markerBreaker;

    public function __construct(
        private readonly Block $block,
        ?self $parent,
        public readonly LineBreaker $breaker,
        private readonly ?string $defaultLanguage = null,
    ) {
        $this->constraint = BlockWidth::forBlock($block, $parent?->constraint, $breaker->minimumWidthPx);
        $this->language = $block->language ?? $parent?->language;
        $this->role = $block->continuesParagraph && $parent !== null ? $parent->role : $block->role;
        $this->bookmark = $block->continuesParagraph ? $parent?->bookmark : $block->bookmark;
        $this->markerBreaker = $block->marker?->content instanceof TextRun
            ? $breaker->withAlignment($block->alignment->forChild(['font' => $block->marker->font])) : null;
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

    public function markerMetrics(): InlineBox
    {
        $font = $this->block->marker->font;
        if ($font === $this->alignment->font) {
            return $this->breaker->base;
        }

        return $this->markerBreaker->base ?? new InlineBox($font->face, $font->sizePx, $font->lineHeightPx);
    }

    private function markerAdvance(string $text, int $limit): ?int
    {
        return $this->markerBreaker->advanceIfFits($this->block->marker->spaceAfter ? $text.' ' : $text, $limit);
    }

    public function insideAdvance(int $available): int
    {
        $marker = $this->insideMarker;
        $limit = $available * 1000;
        $width = $marker->content instanceof ListSymbol ? $marker->font->sizePx * 1000
            : $this->markerAdvance($marker->content->display('', $this->language->tag ?? $this->defaultLanguage), $limit);
        if ($width === null || $width > $limit) {
            throw new InvalidArgumentException('The inside list marker is too wide to fit on the first line.');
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
                'content-box' => [$block->topInset, $block->bottomInset],
                'border-box' => [0, 0],
                default => [$block->borderTop, $block->borderBottom],
            };
            $offset = $paper->printableTopPx - $pageTop;
            $expansion = max(0, $margin);
            $start = $this->top < $pageTop ? $pageTop - $expansion : $this->top + $before - $margin;
            $end = $this->bottom === null || $this->bottom > $pageBottom
                ? $pageBottom + $expansion : $this->bottom - $after + $margin;
            $top = max($top, $offset + $start);
            $bottom = min($bottom, $offset + $end);
        }

        return new Clip($left, $top, max($left, $right), max($top, $bottom));
    }

    public function marker(
        Paper $paper,
        int|float $baseline,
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
        $text = $content->display('', $this->language->tag ?? $this->defaultLanguage);
        $left = $lineLeft;
        if (!$marker->inside) {
            $advance = $this->markerAdvance($text, $paper->widthPx * 1000);
            $left = $this->markerLeft($advance === null ? null : $advance / 1000);
        }

        // Paragraph numbers start at zero. Negative group IDs keep marker labels separate from paragraphs across layout passes.
        return new TextLine($text, $left, $baseline, $font->sizePx,
            paragraph: -$marker->group->id, spaceAfter: $marker->spaceAfter, color: $marker->color,
            wordSpacingPx: $this->markerBreaker->wordSpacingPx,
            letterSpacingPx: strlen($text) > 1 ? $this->markerBreaker->letterSpacingPx : 0,
            original: $text === $content->text ? null : $content->text, language: $this->language,
            font: $font->face, group: $marker->group, clip: $clip);
    }

    private function markerLeft(int|float|null $width): int|float
    {
        if ($width === null || $width > $this->left) {
            throw new InvalidArgumentException('Increase the list indentation so the marker fits on the sheet.');
        }

        return $this->left - $width;
    }

    public function items(int $pageTop, int $pageBottom, int $printableTop, ?Clip $outer): Generator
    {
        $parts = [];
        foreach ($this->shapes($pageTop, $pageBottom, $printableTop) as $shape) {
            if ($outer !== null) {
                $shape = $shape->clipped($outer);
                if ($shape === null) {
                    continue;
                }
            }
            if ($this->block->isRule) {
                $parts[] = $shape;
            } else {
                yield $shape;
            }
        }
        if (!$this->block->isRule) {
            return;
        }
        if ($parts === []) {
            $parts[] = new Rectangle(Color::TRANSPARENT, $this->left, $this->top + $printableTop - $pageTop,
                $this->width, ($this->bottom ?? $pageBottom) - $this->top);
        }
        yield new HorizontalRule($this->group, $parts);
    }

    private function shapes(int $pageTop, int $pageBottom, int $printableTop): Generator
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
                && (in_array(Color::TRANSPARENT, $block->borderColors, true)
                    || in_array('double', $block->borderStyles, true));
            if ($fillBorderBox && $outerHeight > 0) {
                yield new Rectangle($block->background, $this->left, $outerTop, $this->width, $outerHeight);
            }
            foreach (BorderSide::shapes($block->borderColors, [$first, $block->borderRight, $last, $block->borderLeft],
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

        $top = max($this->top + $block->topInset, $pageTop);
        $bottom = $this->bottom === null ? $pageBottom : min($this->bottom - $block->bottomInset, $pageBottom);
        if ($bottom > $top) {
            yield new Rectangle($block->background, $this->contentLeft, $top + $offset,
                $this->contentWidth, $bottom - $top);
        }
    }
}
