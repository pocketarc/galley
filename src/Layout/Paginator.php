<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;
use InvalidArgumentException;
use PocketArc\Galley\Css\PageBreak;

final class Paginator
{
    public static function pages(iterable $rows, int $height, int $margin): Generator
    {
        $page = [];
        foreach ($rows as $row) {
            $top = $page[0]->top ?? $row->top;
            if ($row->requiredBottom() - $top > $height || ($page !== [] && $row->breakBefore === PageBreak::Forced)) {
                $breakAt = self::breakAt($page, $row, $height);
                yield self::place(array_splice($page, 0, $breakAt), $margin);
            }
            $page[] = $row;
        }

        yield self::place($page, $margin);
    }

    private static function breakAt(array $page, Row $next, int $height): int
    {
        $fallback = null;
        $lowestPenalty = PHP_INT_MAX;
        $earliestTop = $next->requiredBottom() - $height;
        for ($index = count($page); $index > 0; --$index) {
            $candidate = $page[$index] ?? $next;
            if ($candidate->top < $earliestTop) {
                break;
            }
            if (!$candidate->canBreakBefore) {
                continue;
            }
            $penalty = $candidate->breakPenalty();
            if ($penalty === 0) {
                return $index;
            }
            if ($penalty < $lowestPenalty) {
                $fallback = $index;
                $lowestPenalty = $penalty;
            }
        }

        return $fallback ?? throw new InvalidArgumentException('The block, including its borders, does not fit in the printable area.');
    }

    private static function place(array $rows, int $margin): array
    {
        if ($rows === []) {
            return [];
        }

        $top = $rows[0]->top;
        $bottom = $rows[array_key_last($rows)]->bottom;
        $painted = [];
        $page = [];
        foreach ($rows as $row) {
            foreach ($row->boxes as $box) {
                $id = spl_object_id($box);
                if (!isset($painted[$id])) {
                    $painted[$id] = true;
                    foreach ($box->rectangles($top, $bottom, $margin) as $rectangle) {
                        $page[] = $rectangle;
                    }
                }
            }
            $line = $row->line;
            if ($line !== null) {
                $page[] = new TextLine($line->text, $line->leftPx, $margin + $line->baselinePx - $top,
                    $line->fontSizePx, $line->paragraph, $line->spaceAfter);
            }
        }

        return $page;
    }
}
