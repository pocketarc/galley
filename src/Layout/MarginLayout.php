<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;
use InvalidArgumentException;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\TextTransform;
use PocketArc\Galley\GlyphWidths;
use PocketArc\Galley\Html\TextRun;
use PocketArc\Galley\Paper;

final class MarginLayout
{
    private const string WIDTH_ERROR = 'The text in the page margin must fit on one line. The page margin box must fit within the available width.';
    private const string LABEL_LENGTH_ERROR = 'The text in the page margin must fit on one line. The complete label exceeds the %d-character limit.';
    private const string HEIGHT_ERROR = 'The page margin box, including its padding, borders and margins, must fit within the height available.'
        .' Any label must fit within the height of the box\'s content area.';

    private array $breakers = [];

    public function __construct(
        private readonly ?string $language,
        private readonly ?RunningStrings $strings = null,
    ) {}

    public function lines(Paper $paper, array $boxes, array $counters): Generator
    {
        foreach ($this->items($paper, $boxes, $counters) as $item) {
            if ($item instanceof TextLine) {
                yield $item;
            }
        }
    }

    public function items(Paper $paper, array $boxes, array $counters): Generator
    {
        foreach ($this->layers($paper, $boxes, $counters) as [, $items]) {
            foreach ($items as $item) {
                yield $item;
            }
        }
    }

    public function layers(Paper $paper, array $boxes, array $counters, bool $beforePagination = false): Generator
    {
        $rows = [
            'top' => [0, $paper->marginTopPx],
            'bottom' => [$paper->heightPx - $paper->marginBottomPx, $paper->marginBottomPx],
        ];
        $columns = [
            'left' => [0, $paper->marginLeftPx],
            'right' => [$paper->widthPx - $paper->marginRightPx, $paper->marginRightPx],
        ];
        $rowWidth = $paper->widthInsideMarginsPx;
        $columnHeight = $paper->heightInsideMarginsPx;
        $lines = $advances = $insets = $lineHeights = [];
        $widths = $heights = $horizontal = $vertical = [];
        foreach ($boxes as $name => $box) {
            $font = $box['font'];
            $size = $box['font-size'];
            $word = $box['word-spacing'];
            $letter = $box['letter-spacing'];
            $key = implode(':', [$font->value, $size, $box['line-height'], $word, $letter]);
            $breaker = $this->breakers[$key] ??= new LineBreaker($font, $size, $box['line-height'], $word, $letter);
            // A word can span several strings and counter values.
            $content = $box['content'];
            $limit = $content->stringNames === [] ? PHP_INT_MAX : $breaker->maxMarginCharacters($paper->widthPx);
            $deferred = $beforePagination && $content->needsPagination($this->strings);
            $original = $content->text($counters, $this->strings, $limit, minimum: $deferred)
                ?? throw new InvalidArgumentException(sprintf(self::LABEL_LENGTH_ERROR, $limit));
            $run = new TextRun($original, $box['text-transform'], $box['color'] ?? Color::BLACK);
            if ($deferred && $box['text-transform'] === TextTransform::Capitalize) {
                $text = preg_replace_callback('/[a-z]/', static function (array $match) use ($font): string {
                    $lower = $match[0];
                    $upper = strtoupper($lower);

                    return GlyphWidths::advance($font, $lower) <= GlyphWidths::advance($font, $upper) ? $lower : $upper;
                }, $original);
            } else {
                $text = $run->display('', $deferred ? null : $this->language);
            }
            [$edge, $position] = explode('-', $name);
            $column = str_ends_with($name, '-corner') ? $position : $edge;
            $width = $columns[$column][1] ?? $rowWidth;
            $height = $rows[$edge][1] ?? $columnHeight;
            $insets[$name] = $box['border-width'];
            foreach ($box['padding'] as $i => $padding) {
                $insets[$name][$i] += self::pixels($padding, $i % 2 === 0 ? $height : $width);
            }
            // With negative margins, a label's advance can reach the full sheet width.
            $advance = $breaker->advanceIfFits($text, $paper->widthPx * 1000)
                ?? throw new InvalidArgumentException(self::WIDTH_ERROR);
            $lineHeight = $text === '' ? ($deferred ? null : 0) : $box['line-height'];
            $advances[$name] = max(0, $advance);
            // Percentage indents count as zero during intrinsic sizing because the final box width is still unknown.
            $indent = $box['text-align']->indent;
            $measured = !$lineHeight ? 0 : max(0, $advances[$name] + ($indent?->labelOffset() ?? 0) * 1000);
            $lineHeights[$name] = $lineHeight;
            $minimum = $beforePagination && $indent !== null
                ? $indent->minimumLabelWidth($measured) ?? throw new InvalidArgumentException(self::WIDTH_ERROR)
                : $measured;
            $x = self::dimension($box, 'width', $width, $insets[$name], $deferred ? null : $measured, $minimum);
            $y = self::dimension($box, 'height', $height, $insets[$name], $lineHeight === null ? null : $lineHeight * 1000,
                ($lineHeight ?? 0) * 1000);
            // The space across the margin is fixed even when the final label determines how boxes share the page edge.
            if (isset($columns[$column])) {
                $horizontal[$name] = $x->across($columns[$column][0], $width, $column === 'left', self::WIDTH_ERROR);
            } else {
                $widths[$name] = $x;
            }
            if (isset($rows[$edge])) {
                $vertical[$name] = $y->across($rows[$edge][0], $height, $edge === 'top', self::HEIGHT_ERROR);
            } else {
                $heights[$name] = $y;
            }
            if (!$deferred && $text !== '') {
                $lines[$name] = new TextLine($text, 0, $breaker->baseline, $size,
                    color: $run->color, wordSpacingPx: str_contains($text, ' ') ? $word : 0,
                    letterSpacingPx: strlen($text) > 1 ? $letter : 0, original: $text === $original ? null : $original,
                    font: $font, baselineOffsetPx: $breaker->baseline,
                    decorationChanges: $box['decorations'] === null ? [] : [0 => $box['decorations']]);
            }
        }

        foreach (['top', 'bottom'] as $edge) {
            $horizontal += MarginDimension::along($widths, [$edge.'-left', $edge.'-center', $edge.'-right'],
                $paper->marginLeftPx, $rowWidth, self::WIDTH_ERROR, $paper->widthPx);
        }
        foreach (['left', 'right'] as $edge) {
            $vertical += MarginDimension::along($heights, [$edge.'-top', $edge.'-middle', $edge.'-bottom'],
                $paper->marginTopPx, $columnHeight, self::HEIGHT_ERROR, $paper->heightPx);
        }

        uasort($boxes, static fn (array $a, array $b) => $a['z-index'] <=> $b['z-index']);
        foreach ($boxes as $name => $box) {
            $items = [];
            $label = self::placeLabel($paper, $box, $insets[$name], $horizontal[$name] ?? null, $vertical[$name] ?? null,
                $lines[$name] ?? null, $advances[$name], $lineHeights[$name]);
            if ($beforePagination) {
                continue;
            }
            [$left, $width] = $horizontal[$name];
            [$top, $height] = $vertical[$name];
            if (isset($box['background-color'])) {
                [$clipTop, $clipRight, $clipBottom, $clipLeft] = match ($box['background-clip']) {
                    'content-box' => $insets[$name],
                    'padding-box' => $box['border-width'],
                    default => [0, 0, 0, 0],
                };
                if ($width > $clipLeft + $clipRight && $height > $clipTop + $clipBottom) {
                    $items[] = new Rectangle($box['background-color'], $left + $clipLeft, $top + $clipTop,
                        $width - $clipLeft - $clipRight, $height - $clipTop - $clipBottom);
                }
            }
            if ($width > 0 && $height > 0 && array_sum($box['border-width']) > 0) {
                foreach (BorderSide::shapes($box['border-color'], $box['border-width'], $left, $top,
                    $width, $height, $box['border-style']) as $shape) {
                    $items[] = $shape;
                }
            }
            if ($label !== null) {
                $items[] = $label;
            }
            if (isset($box['outline'])) {
                $items[] = new Outline($left, $top, $width, $height, ...$box['outline']);
            }
            yield [$box['z-index'], $items];
        }
    }

    private static function placeLabel(
        Paper $paper, array $box, array $insets, ?array $horizontal, ?array $vertical,
        ?TextLine $line, int $advance, ?int $lineHeight,
    ): ?TextLine {
        MarginDimension::checkSheet($horizontal, $paper->widthPx);
        MarginDimension::checkSheet($vertical, $paper->heightPx);
        [$insetTop, $insetRight, $insetBottom, $insetLeft] = $insets;
        $spare = $vertical === null ? null : $vertical[1] - $insetTop - $insetBottom - ($lineHeight ?? 0);
        if ($spare !== null && $spare < 0) {
            throw new InvalidArgumentException(self::HEIGHT_ERROR);
        }
        if ($horizontal === null || !$lineHeight) {
            return null;
        }
        [$left, , $numerator, $scale] = $horizontal;
        $content = $numerator - ($insetLeft + $insetRight) * $scale;
        $indent = $box['text-align']->indent?->labelOffset($content, $scale) ?? 0;
        $remaining = $content * 1000 - ($advance + $indent * 1000) * $scale;
        if ($remaining < 0) {
            throw new InvalidArgumentException(self::WIDTH_ERROR);
        }
        if ($line === null) {
            return null;
        }
        $space = $remaining / ($scale * 1000);
        // Margin labels occupy one line, so text-align-last always applies.
        [$shift, $word, $letter] = $box['text-align']->offsets($line->text, $space, wraps: false);
        $x = $left + $insetLeft + $indent + $shift;
        if (round($x, 9) < 0) {
            throw new InvalidArgumentException(self::WIDTH_ERROR);
        }
        if ($vertical === null) {
            return null;
        }
        $y = $vertical[0] + $insetTop + $line->baselinePx + match ($box['vertical-align']) {
            'top' => 0,
            'middle' => $spare / 2,
            'bottom' => $spare,
            default => throw new InvalidArgumentException('Galley does not support this declaration in a page margin box.'),
        };

        return $line->at($x, $y, $word, $letter);
    }

    private static function dimension(
        array $box, string $axis, int $basis, array $insets, ?int $measured, int $minimum,
    ): MarginDimension {
        [$start, $end] = $axis === 'width' ? [3, 1] : [0, 2];
        $edges = $insets[$start] + $insets[$end];
        $subtract = $box['box-sizing'] === 'border-box' ? $edges : 0;
        $sizes = [];
        foreach ([$axis, 'min-'.$axis, 'max-'.$axis] as $property) {
            $length = self::pixels($box[$property], $basis);
            // Padding and borders can force the border box past its specified size because the content box can't shrink below zero.
            $sizes[] = $length === null ? null : max(0, $length - $subtract);
        }

        return new MarginDimension($sizes[0], $measured, $edges,
            self::pixels($box['margin'][$start], $basis), self::pixels($box['margin'][$end], $basis),
            $sizes[1], $sizes[2], $minimum);
    }

    private static function pixels(Length|int|null $length, int $basis): ?int
    {
        if (!$length instanceof Length) {
            return $length;
        }

        // Percentages along a page edge use the full distance between the corners, even when several labels share that edge.
        return $basis === 0 ? 0 : $length->resolve(percentOf: $basis);
    }
}
