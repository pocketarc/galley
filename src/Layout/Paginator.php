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
    private const string NO_FIT = 'The block, including its borders, does not fit in the printable area.';

    public static function groups(
        Generator $rows,
        Closure $nextPaper,
        Closure $planFrom,
        ?Closure $resume,
        bool $trial,
    ): Generator {
        $page = [];
        $height = null;
        $plan = null;
        while (($row = $rows->current()) !== null) {
            if ($row === PageBreak::Forced) {
                yield self::validated($page);
                $page = [];
                $height = null;
                $plan = null;
                $resume = null;
                $trial = false;
                $rows->next();
                continue;
            }
            $height ??= $row->paper->printableHeightPx;
            $top = $page[0]->top ?? $row->top;
            if ($row->requiredBottom() - $top <= $height) {
                $page[] = $row;
                $rows->next();
                continue;
            }
            if ($page === []) {
                throw new InvalidArgumentException(self::NO_FIT);
            }

            $next = $nextPaper($row->pageName, 1);
            $rewrap = $row->paper->printableWidthPx !== $next->printableWidthPx;
            if ($rewrap && $resume === null) {
                throw new InvalidArgumentException('The printable width cannot change at an automatic page break '
                    .'after the second sheet. Force a page break or change the page name.');
            }
            // Wrapping on a narrower sheet can push the block's bottom border onto a later page.
            $earliestTop = $rewrap ? 0 : $row->requiredBottom() - $next->printableHeightPx;
            // If later sheets have equal heights, earlier cuts with the same penalty only rewrap more of the cover.
            $keepTies = $rewrap
                ? self::followingHeight($nextPaper, $row->pageName, $next) !== $next->printableHeightPx
                : $resume !== null || $height !== $next->printableHeightPx;
            $candidates = BreakPlan::candidates(self::penalties($page, $row, $earliestTop), $keepTies);
            if ($candidates === []) {
                throw new InvalidArgumentException(self::NO_FIT);
            }
            if ($rewrap) {
                foreach ($candidates as $index => $cut) {
                    $trial = $index !== array_key_last($candidates);
                    $rest = $resume($cut, $trial);
                    if (!$trial || self::keepsTogether($rest, array_slice($page, $cut))) {
                        break;
                    }
                }
                yield self::validated(array_slice($page, 0, $cut));
                yield from $rest;
                return;
            }
            if ($trial && $height !== $next->printableHeightPx) {
                $plan = $planFrom($page[0]->top);
                if (!$plan->allows(0, $height, $next->printableHeightPx)) {
                    throw new InvalidArgumentException(self::NO_FIT);
                }
            }
            $cut = $candidates[0];
            if (count($candidates) > 1 && ($resume !== null || $height !== $next->printableHeightPx)) {
                $following = self::followingHeight($nextPaper, $row->pageName, $next);
                if ($height !== $next->printableHeightPx || $height !== $following) {
                    $plan ??= $planFrom($page[0]->top);
                    $cut = $plan->choose($candidates, count($page), $next->printableHeightPx, $following);
                }
            }
            yield self::validated(array_splice($page, 0, $cut));
            $plan?->advance($cut);
            $resume = null;
            $trial = false;
            $height = $next->printableHeightPx;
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

    private static function followingHeight(Closure $nextPaper, string $name, Paper $next): int
    {
        try {
            $following = $nextPaper($name, 2);
        } catch (InvalidArgumentException) {
            return 0;
        }

        return $following->printableWidthPx === $next->printableWidthPx ? $following->printableHeightPx : 0;
    }

    private static function penalties(array $page, Row $next, int $earliestTop): Generator
    {
        for ($index = count($page); $index > 0; --$index) {
            $candidate = $page[$index] ?? $next;
            if ($candidate->top < $earliestTop) {
                break;
            }
            if ($candidate->canBreakBefore) {
                yield $index => $candidate->breakPenalty();
            }
        }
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
