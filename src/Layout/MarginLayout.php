<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;
use InvalidArgumentException;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\TextAlignment;
use PocketArc\Galley\Html\TextRun;
use PocketArc\Galley\Paper;

final class MarginLayout
{
    private const string WIDTH_ERROR = 'The text in the page margin must fit on one line without overlapping adjacent boxes.';
    private const string HEIGHT_ERROR = 'The margin label must fit within the height of its box without overlapping adjacent boxes.';

    private array $breakers = [];

    public function __construct(private readonly ?string $language) {}

    public function lines(Paper $paper, array $boxes, int $page, int $pages): Generator
    {
        foreach ($this->items($paper, $boxes, $page, $pages) as $item) {
            if ($item instanceof TextLine) {
                yield $item;
            }
        }
    }

    public function items(Paper $paper, array $boxes, int $page, int $pages): Generator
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
        $lines = $advances = $heights = $padding = [];
        foreach ($boxes as $name => $box) {
            // A word can span several strings and counter values.
            $original = $box['content']->text($page, $pages);
            $run = new TextRun($original, $box['text-transform'], $box['color'] ?? Color::BLACK);
            $text = $run->display('', $this->language);
            $font = $box['font'];
            $size = $box['font-size'];
            $word = $box['word-spacing'];
            $letter = $box['letter-spacing'];
            $key = implode(':', [$font->value, $size, $box['line-height'], $word, $letter]);
            $breaker = $this->breakers[$key] ??= new LineBreaker($font, $size, $box['line-height'], $word, $letter);
            [$edge, $position] = explode('-', $name);
            $column = str_ends_with($name, '-corner') ? $position : $edge;
            $width = $columns[$column][1] ?? $rowWidth;
            $height = $rows[$edge][1] ?? $columnHeight;
            $padding[$name] = self::padding($box['padding'], $width, $height);
            [$padTop, $padRight, $padBottom, $padLeft] = $padding[$name];
            $heights[$name] = $padTop + ($text === '' ? 0 : $box['line-height']) + $padBottom;
            if ($heights[$name] > $height) {
                throw new InvalidArgumentException(self::HEIGHT_ERROR);
            }
            if ($padLeft + $padRight > $width) {
                throw new InvalidArgumentException(self::WIDTH_ERROR);
            }
            $advance = $breaker->advanceIfFits($text, ($width - $padLeft - $padRight) * 1000)
                ?? throw new InvalidArgumentException(self::WIDTH_ERROR);
            $advances[$name] = max(0, $advance) + ($padLeft + $padRight) * 1000;
            if ($text !== '') {
                $lines[$name] = new TextLine($text, 0, $breaker->baseline, $size,
                    color: $run->color, wordSpacingPx: str_contains($text, ' ') ? $word : 0,
                    letterSpacingPx: strlen($text) > 1 ? $letter : 0, original: $text === $original ? null : $original,
                    font: $font, baselineOffsetPx: $breaker->baseline);
            }
        }

        $horizontal = $vertical = [];
        foreach ($rows as $edge => $row) {
            foreach ($columns as $side => $column) {
                $name = $edge.'-'.$side.'-corner';
                $horizontal[$name] = $column;
                $vertical[$name] = $row;
            }
            $widths = self::sizes($advances[$edge.'-left'] ?? null, $advances[$edge.'-center'] ?? null,
                $advances[$edge.'-right'] ?? null, $rowWidth, $rowWidth * 1000, self::WIDTH_ERROR);
            $left = $paper->marginLeftPx;
            foreach (['left', 'center', 'right'] as $index => $position) {
                $name = $edge.'-'.$position;
                $horizontal[$name] = [$left, $widths[$index]];
                $vertical[$name] = $row;
                $left += $widths[$index];
            }
        }
        foreach ($columns as $side => $column) {
            $sizes = self::sizes($heights[$side.'-top'] ?? null, $heights[$side.'-middle'] ?? null,
                $heights[$side.'-bottom'] ?? null, $columnHeight, $columnHeight, self::HEIGHT_ERROR);
            $top = $paper->marginTopPx;
            foreach (['top', 'middle', 'bottom'] as $index => $position) {
                $name = $side.'-'.$position;
                $horizontal[$name] = $column;
                $vertical[$name] = [$top, $sizes[$index]];
                $top += $sizes[$index];
            }
        }

        foreach ($boxes as $name => $box) {
            [$left, $width] = $horizontal[$name];
            [$top, $height] = $vertical[$name];
            [$padTop, $padRight, $padBottom, $padLeft] = $padding[$name];
            if (isset($box['background-color'])) {
                $clip = $box['background-clip'] === 'content-box';
                $paintWidth = $clip ? $width - $padLeft - $padRight : $width;
                $paintHeight = $clip ? $height - $padTop - $padBottom : $height;
                if ($paintWidth > 0 && $paintHeight > 0) {
                    yield new Rectangle($box['background-color'], $clip ? $left + $padLeft : $left,
                        $clip ? $top + $padTop : $top, $paintWidth, $paintHeight);
                }
            }
            if (!isset($lines[$name])) {
                continue;
            }
            $line = $lines[$name];
            $spare = $height - $heights[$name];
            $space = $width - $advances[$name] / 1000;
            // Margin labels occupy one line, so text-align-last always applies.
            $align = $box['text-align'];
            [$shift, $word, $letter] = $align instanceof TextAlignment
                ? $align->offsets($line->text, $space, wraps: false)
                : [$align->offset($space), 0, 0];
            $y = $top + $padTop + $line->baselinePx + match ($box['vertical-align']) {
                'top' => 0,
                'middle' => $spare / 2,
                'bottom' => $spare,
                default => throw new InvalidArgumentException('Galley does not support this declaration in a page margin box.'),
            };
            yield $line->at($left + $padLeft + $shift, $y, $word, $letter);
        }
    }

    private static function padding(array $padding, int $width, int $height): array
    {
        // For the variable dimension of a non-corner margin box, percentage padding
        // is relative to the full distance between the corner boxes.
        foreach ($padding as $i => $length) {
            if ($length instanceof Length) {
                $basis = $i % 2 === 0 ? $height : $width;
                $padding[$i] = $basis === 0 ? 0 : $length->resolve(percentOf: $basis);
            }
        }

        return $padding;
    }

    private static function sizes(?int $first, ?int $middle, ?int $last, int $available, int $limit, string $error): array
    {
        // An empty label still requires a centered middle box.
        $total = $middle === null ? ($first ?? 0) + ($last ?? 0) : 2 * max($first ?? 0, $last ?? 0) + $middle;
        if ($total > $limit) {
            throw new InvalidArgumentException($error);
        }
        if ($middle === null) {
            $start = match (true) {
                $first === null => 0,
                $last === null => $available,
                $total === 0 => $available / 2,
                default => $available * $first / $total,
            };

            return [$start, 0, $available - $start];
        }

        // In WPT dimensions-010, each position occupies one third of the available space when all three labels are empty.
        $center = match (true) {
            $first === null && $last === null => $available,
            $total === 0 => $available / 3,
            default => $available * $middle / $total,
        };
        $side = ($available - $center) / 2;

        return [$side, $center, $side];
    }
}
