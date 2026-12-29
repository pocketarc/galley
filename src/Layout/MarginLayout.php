<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;
use InvalidArgumentException;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;

final readonly class MarginLayout
{
    private const string WIDTH_ERROR = 'The text in the page margin must fit on one line without overlapping adjacent boxes.';

    private LineBreaker $breaker;

    public function __construct(Font $font, private int $fontSizePx)
    {
        $this->breaker = new LineBreaker($font, $fontSizePx);
    }

    public function lines(Paper $paper, array $boxes, int $page, int $pages): Generator
    {
        $maxAdvance = intdiv($paper->printableWidthPx * 1000, $this->fontSizePx);
        foreach (['top', 'bottom'] as $edge) {
            $height = $edge === 'top' ? $paper->marginTopPx : $paper->marginBottomPx;
            $top = $edge === 'top' ? 0 : $paper->heightPx - $height;
            $texts = [];
            $advances = [];
            foreach (['left', 'center', 'right'] as $position) {
                $box = $boxes[$edge.'-'.$position] ?? null;
                if ($box !== null) {
                    $text = $box['content']->text($page, $pages);
                    $texts[$position] = $text;
                    $advances[$position] = $this->breaker->advanceIfFits($text, $maxAdvance)
                        ?? throw new InvalidArgumentException(self::WIDTH_ERROR);
                }
            }
            if (array_sum($advances) === 0) {
                continue;
            }
            $spare = $height - $this->breaker->lineHeight;
            if ($spare < 0) {
                throw new InvalidArgumentException('The page margin must be tall enough for one line of text.');
            }

            $widths = self::widths($advances, $paper->printableWidthPx, $maxAdvance);
            $left = $paper->marginLeftPx;
            foreach ($widths as $position => $width) {
                if (($texts[$position] ?? '') !== '') {
                    $box = $boxes[$edge.'-'.$position];
                    $space = $width - $advances[$position] * $this->fontSizePx / 1000;
                    $x = $left + match ($box['text-align']) {
                        'left' => 0,
                        'center' => $space / 2,
                        'right' => $space,
                        default => throw new InvalidArgumentException('Galley does not support this declaration in a page margin box.'),
                    };
                    $y = $top + $this->breaker->baseline + match ($box['vertical-align']) {
                        'top' => 0,
                        'middle' => $spare / 2,
                        'bottom' => $spare,
                        default => throw new InvalidArgumentException('Galley does not support this declaration in a page margin box.'),
                    };
                    yield new TextLine($texts[$position], $x, $y, $this->fontSizePx,
                        color: $box['color'] ?? Color::BLACK);
                }
                $left += $width;
            }
        }
    }

    private static function widths(array $advances, int $available, int $maxAdvance): array
    {
        $left = $advances['left'] ?? 0;
        $right = $advances['right'] ?? 0;
        // Unequal side widths must not shift the center box (CSS Paged Media 3, section 5.3.2.2).
        $total = isset($advances['center']) ? 2 * max($left, $right) + $advances['center'] : $left + $right;
        if ($total > $maxAdvance) {
            throw new InvalidArgumentException(self::WIDTH_ERROR);
        }

        if (isset($advances['center'])) {
            $center = $available * ($advances['center'] / $total);
            $side = ($available - $center) / 2;

            return ['left' => $side, 'center' => $center, 'right' => $side];
        }
        $width = $available * ($left / $total);

        return ['left' => $width, 'right' => $available - $width];
    }
}
