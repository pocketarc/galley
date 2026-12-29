<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Closure;
use Generator;
use InvalidArgumentException;
use PocketArc\Galley\Css\PageBreak;
use PocketArc\Galley\PageLimitExceeded;
use PocketArc\Galley\Paper;

final class Paginator
{
    private const string NO_FIT = 'The block, including its borders, does not fit in the printable area.';
    public const string WIDTH_CHANGE = 'The printable width cannot change at an automatic page break '
        .'after the second sheet. Force a page break or change the page name.';

    public static function groups(
        Generator $rows,
        Closure $nextPaper,
        ?Closure $planFrom,
        ?Closure $resume,
        ?int $coverProgress,
        ?SectionPlan $sections,
        bool $startsLeft,
        ?Closure $wrapPerSheet,
    ): Generator {
        if ($coverProgress !== null && $sections?->hasCoverMinimum && ($failure = $sections->failure()) !== null) {
            throw self::sectionError($rows->current()->error ?? $failure);
        }
        $page = [];
        $pending = [];
        $previousCuts = [];
        $side = $resume === null ? 1 : 0;
        $height = null;
        $plan = null;
        $overLimit = false;
        while (($row = $rows->current()) !== null) {
            if ($row instanceof PageBreak) {
                if ($pending !== []) {
                    yield self::validated($pending);
                    $pending = $previousCuts = [];
                }
                $page = self::validated($page);
                if (($failure = $sections?->failureForEnd($side)) !== null) {
                    throw self::sectionError($failure);
                }
                yield $page;
                $sections?->advance($side);
                if ($row->parity($startsLeft) === $side) {
                    yield null;
                } else {
                    $side = 1 - $side;
                }
                $page = [];
                $height = null;
                $plan = null;
                $resume = null;
                $coverProgress = null;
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

            // The pending sheet counts toward the next sheet's number for @page :nth().
            $next = $nextPaper($row->pageName, $pending === [] ? 1 : 2);
            $rewrap = $row->paper->printableWidthPx !== $next->printableWidthPx;
            if ($rewrap && $planFrom === null) {
                throw new RewrapRequired(self::WIDTH_CHANGE);
            }
            if ($rewrap && $resume === null) {
                if ($wrapPerSheet === null) {
                    throw new InvalidArgumentException(self::WIDTH_CHANGE);
                }
                yield from $wrapPerSheet($rows->key() - count($page));
                return;
            }
            // Wrapping on a narrower sheet can push the block's bottom border onto a later page.
            $earliestTop = $row->requiredBottom() - $next->printableHeightPx;
            // On a wider second sheet, a soft break before the first overflow row
            // can leave the sheet with only text carried over from the cover.
            if ($coverProgress > 0) {
                $progress = 0;
                foreach ($page as $part) {
                    $earliestTop = max($earliestTop, $part->bottom);
                    $progress += $part->progress();
                    if ($progress > $coverProgress) {
                        break;
                    }
                }
            }
            $endSide = $sections?->endSide();
            // The regular planner reuses heights by side. When heights vary by position, the next sheet's actual
            // height is valid only for this break.
            $alternatives = $planFrom !== null
                && ($resume !== null || $height !== $next->printableHeightPx || $endSide !== null);
            $candidates = BreakPlan::candidates(self::penalties($page, $row, $rewrap ? 0 : $earliestTop,
                $rewrap ? null : $next->printableHeightPx), $planFrom === null || $alternatives);
            if ($pending !== []) {
                if ($candidates === []) {
                    foreach ($previousCuts as $later) {
                        $move = $later - count($pending);
                        if ($move > 0 && $row->requiredBottom() - $page[$move]->top <= $height) {
                            array_push($pending, ...array_splice($page, 0, $move));
                            continue 2;
                        }
                    }
                    if ($row->canBreakBefore) {
                        $candidates = self::earlierBreak($pending, $page, $previousCuts, $height, $next->printableHeightPx);
                    }
                }
                yield self::validated($pending);
                $pending = $previousCuts = [];
            }
            if ($candidates === []) {
                throw new InvalidArgumentException(self::NO_FIT);
            }
            if ($rewrap) {
                [$cut, $rest] = self::resumeAfterCover($resume, $page, $candidates, $next, $sections, $earliestTop);
                yield array_slice($page, 0, $cut);
                // On PHP 8.5, yield from can skip the current page if the generator has already started.
                while ($rest->valid()) {
                    yield $rest->current();
                    $rest->next();
                }
                return;
            }
            $cut = $candidates[0];
            if ($alternatives && ($coverProgress !== null || count($candidates) > 1)) {
                $following = self::followingHeight($nextPaper, $row->pageName, $next);
                if ($endSide !== null || $height !== $next->printableHeightPx || $height !== $following) {
                    if ($plan === null) {
                        [$plan, $overLimit] = $planFrom($page[0]->top, $height, $next->printableHeightPx, $following);
                    }
                    // The cover break can change which side a tall block lands on.
                    $cut = $plan->choose($candidates, count($page), $next->printableHeightPx, $following, $overLimit);
                    if ($cut === null && ($coverProgress !== null || $overLimit)) {
                        throw new InvalidArgumentException(self::NO_FIT);
                    }
                    $cut ??= max($candidates);
                }
            }
            // Keep the first preferred break that works. With a later break, the block may fit here. With an earlier
            // break, rows may overflow onto the short sheet and the block may fit on the taller sheet that follows.
            if ($planFrom === null && count($candidates) > 1) {
                $pending = array_splice($page, 0, $cut);
                $previousCuts = $candidates;
            } elseif (!$overLimit || $coverProgress !== null) {
                // The caller can reject this trial if the first rewrapped page contains only cover text.
                yield self::validated(array_splice($page, 0, $cut));
            }
            if ($overLimit) {
                throw new PageLimitExceeded();
            }
            $side = 1 - $side;
            $plan?->advance($cut);
            $resume = null;
            $coverProgress = null;
            $height = $next->printableHeightPx;
        }

        if ($pending !== []) {
            yield self::validated($pending);
        }
        yield self::validated($page);
    }

    private static function earlierBreak(
        array &$pending,
        array &$page,
        array $cuts,
        int $height,
        int $nextHeight,
    ): array {
        // Any rows that won't fit on the short sheet must stay here. At least one whole row must fit there.
        $first = null;
        $bottom = 0;
        for ($index = count($page) - 1; $index > 0; --$index) {
            $part = $page[$index];
            $bottom = max($bottom, $part->requiredBottom());
            if ($bottom - $part->top > $nextHeight) {
                break;
            }
            if ($part->canBreakBefore) {
                $first = $index;
            }
        }
        if ($first === null) {
            return [];
        }
        $minimum = $maximum = 0;
        foreach ($page as $index => $part) {
            $maximum = max($maximum, $part->requiredBottom());
            if ($index < $first) {
                $minimum = $maximum;
            }
        }

        foreach ($cuts as $cut) {
            if ($cut >= count($pending)) {
                continue;
            }
            // Without an overflowing row, the short sheet would be empty.
            $limit = $pending[$cut]->top + $height;
            if ($limit < $minimum || $limit >= $maximum) {
                continue;
            }

            $overflow = array_find_key($page, static fn (Row $part) => $part->requiredBottom() > $limit);
            $prefix = array_slice($page, 0, $overflow);
            $choices = self::penalties($prefix, $page[$overflow], $page[$first]->top, $nextHeight, $first);
            $split = BreakPlan::candidates($choices, false)[0];
            $moved = array_splice($pending, $cut);
            $page = [...$moved, ...$page];

            return [count($moved) + $split];
        }

        return [];
    }

    private static function resumeAfterCover(
        Closure $resume,
        array $page,
        array $candidates,
        Paper $next,
        ?SectionPlan $sections,
        int $earliestTop,
    ): array {
        $right = $sections?->failureForEnd(0);
        $left = $sections?->failureForEnd(1);
        if ($right === null || $left === null || $sections->hasCoverMinimum) {
            try {
                return $resume($page, $candidates, $next, $sections, $earliestTop);
            } catch (InvalidArgumentException $error) {
                if (($right === null && $left === null) || ($error instanceof PageLimitExceeded && $sections->endSide() !== null)) {
                    throw $error;
                }
                $right ??= $error;
                $left ??= $error;
            }
        }

        // If both sections fail validation, the opening section's error takes precedence.
        [, $remaining] = $resume($page, $candidates, $next, null, $earliestTop, openingOnly: true);
        $failure = iterator_count($remaining) % 2 === 0 ? $right : $left;
        throw $failure instanceof InvalidArgumentException ? $failure : self::sectionError($failure);
    }

    private static function sectionError(SectionFailure|string $failure): InvalidArgumentException
    {
        return match ($failure) {
            SectionFailure::PageLimit => new PageLimitExceeded(),
            SectionFailure::Width => new InvalidArgumentException(self::WIDTH_CHANGE),
            SectionFailure::Block => new InvalidArgumentException(self::NO_FIT),
            default => new InvalidArgumentException($failure),
        };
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

    public static function chooseCoverBreak(
        array $page,
        array $candidates,
        Closure $trials,
        int $earliestTop,
        int $firstProgressCut,
    ): array {
        $limit = array_find_key($page, static fn (Row $row) => $row->error !== null) ?? count($page);
        $first = $firstProgressCut;
        foreach ($candidates as $cut) {
            if ($cut < $first && self::canFallBack($page, $cut, $limit, $earliestTop)) {
                $first = $cut;
            }
        }
        $bound = $firstProgressCut;
        while ($bound > $first) {
            // An earlier break can put a named section on its required side or move a block that's too wide off the cover.
            $fallbacks = [];
            $nextBound = $first;
            foreach ($candidates as $cut) {
                if (!self::canFallBack($page, $cut, $limit, $earliestTop)) {
                    continue;
                }
                if ($cut < $bound) {
                    $nextBound = $cut;
                    break;
                }
                $fallbacks[$cut] = true;
            }
            $choice = self::rewrap($page, $candidates, $trials($bound), $earliestTop, $limit, $fallbacks);
            if ($choice !== null) {
                return $choice;
            }
            if ($bound !== $firstProgressCut) {
                break;
            }
            $bound = $nextBound;
        }

        // With an earlier break, no content beyond the original cover fits
        // on sheet 2. None of those breaks qualify as fallbacks.
        return self::rewrap($page, $candidates, $trials($first), $earliestTop, $limit);
    }

    private static function canFallBack(array $page, int $cut, int $limit, int $earliestTop): bool
    {
        return $cut <= $limit && isset($page[$cut])
            && ($limit < count($page) || $page[$cut]->top >= $earliestTop);
    }

    private static function rewrap(
        array $page,
        array $candidates,
        Generator $continuations,
        int $earliestTop,
        int $limit,
        ?array $allowedFallbacks = null,
    ): ?array {
        $minimum = 1;
        $shortPenalty = PHP_INT_MAX;
        // Even the last fallback can carry a deferred width error.
        for (; $continuations->valid(); $continuations->send($fallback[0] ?? $minimum)) {
            $cut = $continuations->key();
            [$resume, $errors] = $continuations->current();
            if (isset($fallback, $errors[$fallback[0]])) {
                $deferredError ??= $errors[$fallback[0]];
                unset($fallback);
            }
            if (isset($short, $page[$cut]) && $page[$cut]->breakPenalty(null) >= $shortPenalty) {
                return $short;
            }
            if ($cut > $limit || $cut < $minimum) {
                continue;
            }
            if (isset($errors[$cut])) {
                $deferredError ??= $errors[$cut];
                continue;
            }
            try {
                // An earlier break helps only if the moved content leaves room for new
                // content after wrapping at the next page's width.
                $moved = self::progress(array_slice($page, $cut));
                $rest = $resume(0);
                if (self::progress($rest->current()) <= $moved) {
                    $allowed = $allowedFallbacks === null
                        ? self::canFallBack($page, $cut, $limit, $earliestTop)
                        : isset($allowedFallbacks[$cut]);
                    if ($allowed) {
                        $fallback ??= [$cut, $rest];
                    } elseif ($allowedFallbacks === null && !isset($fallback)) {
                        // Requiring more progress at each break can add two sheets.
                        $retry = $resume($moved);
                        if (self::progress($retry->current()) > $moved) {
                            $fallback = [$cut, $retry];
                        }
                    }
                    // An earlier break would move even more cover text onto the second sheet.
                    $minimum = $cut + 1;
                    continue;
                }
            } catch (PageLimitExceeded $error) {
                $pageLimit ??= $error;
                continue;
            } catch (InvalidArgumentException $error) {
                $firstError ??= $error;
                continue;
            }
            $first = $rest->current()[0];
            if (isset($short) && $first->breakPenalty(null) >= $shortPenalty) {
                return $short;
            }
            if ($first->widowHeight > $first->paper->printableHeightPx && !$first->orphan) {
                $short ??= [$cut, $rest];
                $shortPenalty = $first->breakPenalty($first->paper->printableHeightPx);
                continue;
            }
            return [$cut, $rest];
        }

        if (isset($short)) {
            return $short;
        }
        $failure = $continuations->getReturn();
        $canRetry = $failure === null || $failure === SectionFailure::PageLimit;
        if (isset($fallback) || ($allowedFallbacks !== null && $canRetry)) {
            return $fallback ?? null;
        }
        if (isset($pageLimit) || $failure === SectionFailure::PageLimit) {
            throw $pageLimit ?? new PageLimitExceeded();
        }
        self::validated(array_slice($page, 0, max($candidates)));
        if (isset($deferredError) || is_string($failure)) {
            throw self::sectionError($deferredError ?? $failure);
        }
        throw $firstError ?? new InvalidArgumentException(self::NO_FIT);
    }

    private static function progress(array $rows): int
    {
        $length = 0;
        foreach ($rows as $row) {
            $length += $row->progress();
        }

        return $length;
    }

    public static function followingHeight(Closure $nextPaper, string $name, Paper $next, int $index = 2): int
    {
        try {
            $following = $nextPaper($name, $index);
        } catch (InvalidArgumentException) {
            return 0;
        }

        return $following->printableWidthPx === $next->printableWidthPx ? $following->printableHeightPx : 0;
    }

    private static function penalties(
        array $page,
        Row $next,
        int $earliestTop,
        ?int $nextHeight,
        int $first = 1,
    ): Generator {
        for ($index = count($page); $index >= $first; --$index) {
            $candidate = $page[$index] ?? $next;
            if ($candidate->top < $earliestTop) {
                break;
            }
            if ($candidate->canBreakBefore) {
                yield $index => $candidate->breakPenalty($nextHeight);
            }
        }
    }

    public static function place(array $rows, Paper $paper): array
    {
        if ($rows === []) {
            return [];
        }

        $top = $rows[0]->top;
        $bottom = $rows[array_key_last($rows)]->bottom;
        $printableTop = $paper->printableTopPx;
        $painted = [];
        $page = [];
        foreach ($rows as $row) {
            $clip = null;
            foreach ($row->boxes as $box) {
                $id = spl_object_id($box);
                if (!array_key_exists($id, $painted)) {
                    // The box may already have the next fragment's dimensions when Galley paints the previous sheet.
                    $box->measure($paper);
                    $painted[$id] = $box->clip($clip, $paper, $top, $bottom);
                    $outline = $box->outline($top, $bottom, $printableTop, $clip);
                    if ($outline !== null) {
                        $page[] = $outline;
                    }
                    // The block's own border and background stay visible. Only the ancestor's clip applies to them.
                    foreach ($box->shapes($top, $bottom, $printableTop) as $shape) {
                        if ($clip !== null) {
                            $shape = $shape->clipped($clip);
                        }
                        if ($shape !== null) {
                            $page[] = $shape;
                        }
                    }
                }
                $clip = $painted[$id];
            }
            foreach ([$row->stringsBefore, $row->stringsAfter] as $items) {
                foreach ($items as $item) {
                    if ($item->target !== null) {
                        $item->target->topPx = $printableTop + $row->top - $top;
                        $item->target->bottomPx = $printableTop + $row->bottom - $top;
                    }
                }
            }
            foreach ($row->stringsBefore as $strings) {
                $page[] = $strings;
            }
            $line = $row->line;
            if ($line !== null) {
                // Different margins or padding on facing pages can shift text without changing line breaks.
                $left = $line->leftPx + $paper->printableLeftPx - $row->paper->printableLeftPx;
                $baseline = $printableTop + $line->baselinePx - $top;
                $markers = [];
                foreach ($row->markers as [$box, $breaker, $owner]) {
                    $markerClip = $owner === null ? null : $painted[spl_object_id($owner)];
                    $marker = $box->marker($paper, $baseline, $breaker, $left, $markerClip);
                    if ($marker instanceof Bullet) {
                        $page[] = $marker;
                    } else {
                        $markers[] = $marker;
                    }
                }
                $page[] = $line->at($left + $row->markerAdvance / 1000, $baseline, markers: $markers, clip: $clip);
            }
            foreach ($row->stringsAfter as $strings) {
                $page[] = $strings;
            }
        }

        return $page;
    }
}
