<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Closure;
use Generator;
use InvalidArgumentException;
use PocketArc\Galley\Css\PageBreak;
use PocketArc\Galley\Paper;

final class Paginator
{
    public static function groups(iterable $rows, ?Closure $onFirstOverflow = null): Generator
    {
        $page = [];
        foreach ($rows as $row) {
            if ($row === PageBreak::Forced) {
                yield self::validated($page);
                $page = [];
                $onFirstOverflow = null;
                continue;
            }
            $height = $row->paper->printableHeightPx;
            $top = $page[0]->top ?? $row->top;
            if ($row->requiredBottom() - $top > $height) {
                $resume = $page !== [] && $onFirstOverflow !== null ? $onFirstOverflow() : null;
                $onFirstOverflow = null;
                if ($resume !== null) {
                    // Wrapping on a narrower sheet can push the block's bottom border onto a later page.
                    $candidates = self::breaks($page, $row, 0);
                    do {
                        $cut = array_pop($candidates);
                        $rest = $resume($cut);
                    } while ($candidates !== [] && !self::keepsTogether($rest, array_slice($page, $cut)));
                    yield self::validated(array_slice($page, 0, $cut));
                    yield from $rest;
                    return;
                }
                $candidates = self::breaks($page, $row, $row->requiredBottom() - $height);
                yield self::validated(array_splice($page, 0, array_pop($candidates)));
            }
            $page[] = $row;
        }

        yield self::validated($page);
    }

    private static function validated(array $page): array
    {
        // A block that's too wide for the first page may fit on a wider page after pagination.
        foreach ($page as $row) {
            if ($row->error !== null) {
                throw new InvalidArgumentException($row->error);
            }
        }

        return $page;
    }

    private static function keepsTogether(Generator $rest, array $moved): bool
    {
        // An earlier break helps only if the moved content leaves room for new content at the next page's width.
        try {
            return self::progress($rest->current()) > self::progress($moved);
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    private static function progress(array $rows): int
    {
        $length = 0;
        foreach ($rows as $row) {
            // Empty lines and sized empty blocks count as progress even when the byte offset stays the same.
            $line = $row->line;
            $length += $line === null ? 1 : max(1, strlen($line->text) + ($line->spaceAfter ? 1 : 0));
        }

        return $length;
    }

    private static function breaks(array $page, Row $next, int $earliestTop): array
    {
        $candidates = [];
        $lowestPenalty = PHP_INT_MAX;
        for ($index = count($page); $index > 0; --$index) {
            $candidate = $page[$index] ?? $next;
            if ($candidate->top < $earliestTop) {
                break;
            }
            if (!$candidate->canBreakBefore) {
                continue;
            }
            $penalty = $candidate->breakPenalty();
            if ($penalty < $lowestPenalty) {
                $candidates[] = $index;
                $lowestPenalty = $penalty;
                if ($penalty === 0) {
                    break;
                }
            }
        }

        if ($candidates === []) {
            throw new InvalidArgumentException('The block, including its borders, does not fit in the printable area.');
        }

        return $candidates;
    }

    public static function place(array $rows, Paper $paper, LineBreaker $breaker): array
    {
        if ($rows === []) {
            return [];
        }

        $top = $rows[0]->top;
        $bottom = $rows[array_key_last($rows)]->bottom;
        $margin = $paper->marginTopPx;
        $painted = [];
        $page = [];
        foreach ($rows as $row) {
            foreach ($row->boxes as $box) {
                $id = spl_object_id($box);
                if (!isset($painted[$id])) {
                    $painted[$id] = true;
                    // The box may already have the next fragment's dimensions when Galley paints the previous sheet.
                    $box->measure($paper, $breaker);
                    foreach ($box->rectangles($top, $bottom, $margin) as $rectangle) {
                        $page[] = $rectangle;
                    }
                }
            }
            $line = $row->line;
            if ($line !== null) {
                // Mirrored margins can shift the text horizontally without changing line breaks.
                $left = $line->leftPx + $paper->marginLeftPx - $row->paper->marginLeftPx;
                $page[] = new TextLine($line->text, $left, $margin + $line->baselinePx - $top,
                    $line->fontSizePx, $line->paragraph, $line->spaceAfter);
            }
        }

        return $page;
    }
}
