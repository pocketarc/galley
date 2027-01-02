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
    public const string NO_FIT = 'The block, including its borders, does not fit in the printable area.';
    private const string WIDTH_CHANGE = 'The printable width cannot change at an automatic page break '
        .'after the second sheet. Force a page break or change the page name.';

    public static function groups(
        Generator $rows,
        Closure $nextPaper,
        Closure $planFrom,
        ?Closure $resume,
        ?int $coverProgress,
        ?SectionPlan $sections,
        ?Closure $interrupted = null,
    ): Generator {
        if ($coverProgress !== null && $sections?->hasCoverMinimum && ($failure = $sections->failure()) !== null) {
            throw self::sectionError($rows->current()->error ?? $failure);
        }
        $page = [];
        $side = $resume === null ? 1 : 0;
        $height = null;
        $plan = null;
        $overLimit = false;
        $discarded = [];
        $added = 0;
        while (($row = $rows->current()) !== null) {
            if ($row === PageBreak::Forced) {
                $page = self::validated($page, $interrupted);
                if (($failure = $sections?->failureForEnd($side)) !== null) {
                    throw self::sectionError($failure);
                }
                yield $page;
                if ($discarded !== []) {
                    $discarded = self::remainingMargins($discarded, $page);
                    $added = 0;
                }
                $sections?->advance($side);
                $side = 1 - $side;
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
            // A row that fits vertically can still contain all the text Galley couldn't wrap.
            $extended = $discarded === [] ? 0 : $row->extend($discarded, $added);
            $required = max($row->bottom + $extended, $row->minimumBottom + $added);
            if (!$row->retryOnNextPage && $required - $top <= $height) {
                $added = $extended;
                $page[] = $row;
                try {
                    $rows->next();
                } catch (InvalidArgumentException $error) {
                    if ($interrupted !== null) {
                        $interrupted(self::validated($page, $interrupted));
                    }
                    throw $error;
                }
                continue;
            }
            if ($page === []) {
                throw new InvalidArgumentException(self::NO_FIT);
            }

            $next = $nextPaper($row->pageName, 1);
            $rewrap = $row->paper->printableWidthPx !== $next->printableWidthPx;
            if ($rewrap && $resume === null) {
                throw new InvalidArgumentException(self::WIDTH_CHANGE);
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
            $alternatives = $resume !== null || $height !== $next->printableHeightPx || $endSide !== null;
            $candidates = BreakPlan::candidates(self::penalties($page, $row, $rewrap ? 0 : $earliestTop), $alternatives);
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
            if ($alternatives && ($coverProgress !== null || count($candidates) > 1 || ($page[$cut] ?? $row)->marginGaps !== [])) {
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
            // The caller can reject this trial if the first rewrapped page contains only cover text.
            if (!$overLimit || $coverProgress !== null) {
                $finished = self::validated(array_splice($page, 0, $cut), $interrupted);
                yield $finished;
                $gaps = ($page[0] ?? $row)->marginGaps;
                if ($discarded !== [] || $gaps !== []) {
                    $discarded = self::remainingMargins($discarded, $finished);
                    foreach ($gaps as $id => $gap) {
                        $discarded[$id] = ($discarded[$id] ?? 0) + $gap;
                    }
                    $added = 0;
                    foreach ($page as $moved) {
                        $added = $moved->extend($discarded, $added);
                    }
                }
                unset($finished);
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

        yield self::validated($page, $interrupted);
    }

    private static function remainingMargins(array $discarded, array $page): array
    {
        // Only blocks that span the break may need extra height on the next sheet.
        $added = 0;
        foreach ($page as $row) {
            foreach ($row->minimumEnds as $id => $_) {
                unset($discarded[$id]);
            }
            $added += array_sum($row->extensions);
        }
        foreach ($discarded as $id => $gap) {
            $discarded[$id] = $gap - $added;
        }

        return $discarded;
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

    private static function validated(array $page, ?Closure $interrupted = null): array
    {
        // A block that's too wide for the first page may fit on a wider page after pagination.
        foreach ($page as $index => $row) {
            if ($row->error !== null) {
                if ($interrupted !== null) {
                    $interrupted(array_slice($page, 0, $index));
                }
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
        // Even the last fallback can carry a deferred width error.
        for (; $continuations->valid(); $continuations->send($fallback[0] ?? $minimum)) {
            $cut = $continuations->key();
            [$resume, $errors] = $continuations->current();
            if (isset($fallback, $errors[$fallback[0]])) {
                $deferredError ??= $errors[$fallback[0]];
                unset($fallback);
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
            return [$cut, $rest];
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

    public static function place(array $rows, Paper $paper): array
    {
        if ($rows === []) {
            return [];
        }

        $top = $rows[0]->top;
        $bottom = $rows[array_key_last($rows)]->bottom;
        $extensions = [];
        foreach ($rows as $row) {
            foreach ($row->extensions as $depth => $height) {
                // A box ending on this row need not enclose the block that's short of its minimum height.
                for ($i = 0; $i < $depth; ++$i) {
                    $id = spl_object_id($row->boxes[$i]);
                    $extensions[$id] = ($extensions[$id] ?? 0) + $height;
                }
                $bottom += $height;
            }
        }
        $printableTop = $paper->printableTopPx;
        $painted = [];
        $page = [];
        foreach ($rows as $row) {
            $clip = null;
            $rule = null;
            foreach ($row->boxes as $box) {
                $id = spl_object_id($box);
                if (!array_key_exists($id, $painted)) {
                    // The box may already have the next fragment's dimensions when Galley paints the previous sheet.
                    $box->measure($paper);
                    if (isset($extensions[$id]) && $box->bottom !== null) {
                        $box = clone $box;
                        $box->bottom += $extensions[$id];
                    }
                    $painted[$id] = $box->clip($clip, $paper, $top, $bottom);
                    $outline = $box->outline($top, $bottom, $printableTop, $clip);
                    if ($outline !== null) {
                        $page[] = $outline;
                    }
                    foreach ($box->items($top, $bottom, $printableTop, $clip) as $item) {
                        if ($item instanceof HorizontalRule && $row->markers !== []) {
                            $rule = $item;
                        } else {
                            $page[] = $item;
                        }
                    }
                }
                $clip = $painted[$id];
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
                $textLeft = $left + $row->markerAdvance / 1000;
                $previousRight = 0;
                foreach ($row->markers as [$box, $owner]) {
                    // The marker must fit beside the item's first line after pagination and alignment.
                    $markerClip = $owner === null ? null : $painted[spl_object_id($owner)];
                    $marker = $box->marker($paper, $baseline, $left, $markerClip);
                    if ($marker instanceof Bullet) {
                        $start = $marker->bounds->leftPx;
                        $right = $start + $marker->bounds->widthPx;
                        $page[] = $marker;
                    } elseif ($marker->text === '' && !$marker->spaceAfter) {
                        continue;
                    } else {
                        $start = $marker->leftPx;
                        $right = $marker->textRightPx();
                        $markers[] = $marker;
                    }
                    if (round($start - $previousRight, 3) < 0
                        || ($line->text !== '' && round($right - $textLeft, 3) > 0)) {
                        throw new InvalidArgumentException('Increase the list indentation or adjust the text indent to keep markers clear of the text.');
                    }
                    $previousRight = $right;
                }
                $page[] = $line->at($textLeft, $baseline, markers: $markers, spaceAfterBlock: $row->spaceAfterBlock, clip: $clip);
            }
            if ($rule !== null) {
                $page[] = $rule;
            }
            foreach ($row->stringsAfter as $strings) {
                $page[] = $strings;
            }
            if ($row->extensions !== []) {
                $shift = array_sum($row->extensions);
                $top -= $shift;
                $bottom -= $shift;
            }
        }

        return $page;
    }
}
