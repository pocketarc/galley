<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;
use InvalidArgumentException;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Paper;

final class MarginLayout
{
    private const string WIDTH_ERROR = 'The text in the page margin must fit on one line without overlapping adjacent boxes.';
    private const string HEIGHT_ERROR = 'The margin label must fit within the height of its box without overlapping adjacent boxes.';

    private array $breakers = [];

    public function __construct(private readonly int $fontSizePx, private readonly int $lineHeightPx) {}

    public function lines(Paper $paper, array $boxes, int $page, int $pages): Generator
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
        $texts = $advances = $heights = [];
        foreach ($boxes as $name => $box) {
            $text = $box['content']->text($page, $pages);
            $texts[$name] = $text;
            $heights[$name] = $text === '' ? 0 : $this->lineHeightPx;
            $font = $box['font'];
            $breaker = $this->breakers[$font->value] ??= new LineBreaker($font, $this->fontSizePx, $this->lineHeightPx);
            [$edge, $position] = explode('-', $name);
            $column = str_ends_with($name, '-corner') ? $position : $edge;
            $width = $columns[$column][1] ?? $rowWidth;
            $limit = intdiv($width * 1000, $this->fontSizePx);
            $advances[$name] = $breaker->advanceIfFits($text, $limit)
                ?? throw new InvalidArgumentException(self::WIDTH_ERROR);
        }

        $horizontal = $vertical = [];
        foreach ($rows as $edge => $row) {
            foreach ($columns as $side => $column) {
                $name = $edge.'-'.$side.'-corner';
                $horizontal[$name] = $column;
                $vertical[$name] = $row;
            }
            $widths = self::sizes($advances[$edge.'-left'] ?? 0, $advances[$edge.'-center'] ?? null,
                $advances[$edge.'-right'] ?? 0, $rowWidth,
                intdiv($rowWidth * 1000, $this->fontSizePx), self::WIDTH_ERROR);
            $left = $paper->marginLeftPx;
            foreach (['left', 'center', 'right'] as $index => $position) {
                $name = $edge.'-'.$position;
                $horizontal[$name] = [$left, $widths[$index]];
                $vertical[$name] = $row;
                $left += $widths[$index];
            }
        }
        foreach ($columns as $side => $column) {
            $sizes = self::sizes($heights[$side.'-top'] ?? 0, $heights[$side.'-middle'] ?? null,
                $heights[$side.'-bottom'] ?? 0, $columnHeight, $columnHeight, self::HEIGHT_ERROR);
            $top = $paper->marginTopPx;
            foreach (['top', 'middle', 'bottom'] as $index => $position) {
                $name = $side.'-'.$position;
                $horizontal[$name] = $column;
                $vertical[$name] = [$top, $sizes[$index]];
                $top += $sizes[$index];
            }
        }

        foreach ($boxes as $name => $box) {
            if ($texts[$name] === '') {
                continue;
            }
            [$left, $width] = $horizontal[$name];
            [$top, $height] = $vertical[$name];
            $spare = $height - $this->lineHeightPx;
            if ($spare < 0) {
                throw new InvalidArgumentException(self::HEIGHT_ERROR);
            }
            $space = $width - $advances[$name] * $this->fontSizePx / 1000;
            $x = $left + $box['text-align']->offset($space);
            $y = $top + $this->breakers[$box['font']->value]->baseline + match ($box['vertical-align']) {
                'top' => 0,
                'middle' => $spare / 2,
                'bottom' => $spare,
                default => throw new InvalidArgumentException('Galley does not support this declaration in a page margin box.'),
            };
            yield new TextLine($texts[$name], $x, $y, $this->fontSizePx,
                color: $box['color'] ?? Color::BLACK, font: $box['font']);
        }
    }

    private static function sizes(int $first, ?int $middle, int $last, int $available, int $limit, string $error): array
    {
        // An empty label still requires a centered middle box.
        $total = $middle === null ? $first + $last : 2 * max($first, $last) + $middle;
        if ($total > $limit) {
            throw new InvalidArgumentException($error);
        }
        if ($total === 0) {
            return [0, 0, 0];
        }
        if ($middle !== null) {
            $center = $available * ($middle / $total);
            $side = ($available - $center) / 2;

            return [$side, $center, $side];
        }
        $start = $available * ($first / $total);

        return [$start, 0, $available - $start];
    }
}
