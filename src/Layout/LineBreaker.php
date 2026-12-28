<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Closure;
use Generator;
use InvalidArgumentException;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Font;
use PocketArc\Galley\GlyphWidths;
use PocketArc\Galley\Html\SpaceMode;
use PocketArc\Galley\Html\TextRun;
use PocketArc\Galley\Html\WrapMode;

final readonly class LineBreaker
{
    public int $lineHeight;
    public int $baseline;
    public InlineBox $base;
    private ?array $widths;
    private int $minimumAdvance;
    private int $spaceAdvance;
    private int $maximumLetterSpacing;

    public function __construct(
        Font $font,
        int $sizePx,
        ?int $lineHeightPx = null,
        private int $wordSpacingPx = 0,
        private int $letterSpacingPx = 0,
        private bool $anywhere = false,
        private array $fonts = [],
        private array $spacingDeltas = [],
    ) {
        $this->lineHeight = $lineHeightPx ?? Length::normalLineHeight($sizePx);
        $this->base = new InlineBox($font, $sizePx, $this->lineHeight);
        $this->baseline = $this->base->above;
        // Widths are in thousandths of a CSS pixel so adding gaps requires no rounding of glyph widths.
        $this->widths = GlyphWidths::table($font);
        $minimum = $sizePx * GlyphWidths::minimum($font) + 1000 * $letterSpacingPx;
        $space = $sizePx * GlyphWidths::advance($font, ' ') + 1000 * ($wordSpacingPx + $letterSpacingPx);
        $maximumLetter = $letterSpacingPx;
        // A narrower cover font can fit more text, so the estimate must
        // account for every possible break on the next sheet.
        foreach ($fonts as $box) {
            [$wordDelta, $letterDelta] = $spacingDeltas[$box->sizePx] ?? [0, 0];
            $letter = $letterSpacingPx + $letterDelta;
            $maximumLetter = max($maximumLetter, $letter);
            $minimum = min($minimum, $box->sizePx * GlyphWidths::minimum($box->face) + 1000 * $letter);
            $space = min($space, $box->sizePx * GlyphWidths::advance($box->face, ' ')
                + 1000 * ($wordSpacingPx + $wordDelta + $letter));
        }
        $this->maximumLetterSpacing = $maximumLetter;
        $this->minimumAdvance = $minimum;
        $this->spaceAdvance = $space;
        if ($this->minimumAdvance <= 0) {
            throw new InvalidArgumentException('Increase the letter spacing so every printable character in the font has a positive advance.');
        }
        if ($this->spaceAdvance < 0) {
            throw new InvalidArgumentException('Increase the word spacing or letter spacing to keep the next word from moving backward.');
        }
    }

    public function advanceIfFits(string $text, int $maxAdvance): ?int
    {
        if ($text === '') {
            return 0;
        }
        // Letter spacing applies only between characters. Labels on the same row can use different font sizes,
        // so widths are in thousandths of a pixel.
        $trailing = $this->letterSpacingPx * 1000;
        $limit = $maxAdvance + $trailing;
        if ($this->widths === null && $this->fonts === [] && $this->wordSpacingPx === 0) {
            $length = strlen($text);

            return $length > intdiv($limit, $this->minimumAdvance) ? null : $length * $this->minimumAdvance - $trailing;
        }
        $width = 0;
        $font = $this->base;
        for ($i = 0; $i < strlen($text); ++$i) {
            $previous = $i === 0 ? null : $font;
            $font = $this->fonts[$i] ?? $font;
            $width += $this->advance($text[$i], $font) + $this->gapAdjustment($previous, $font);
            if ($width > $limit) {
                return null;
            }
        }

        return $width - $trailing;
    }

    public function fitsCharacter(int $width): bool
    {
        return $this->maxCharactersPerLine($width) > 0;
    }

    public function maxCharactersPerLine(int $width): int
    {
        $limit = max(0, ($width + $this->maximumLetterSpacing) * 1000);
        if ($this->spaceAdvance < $this->minimumAdvance) {
            // After whitespace collapses, each pair of adjacent characters contains at most one space.
            $pair = $this->minimumAdvance + $this->spaceAdvance;
            return 2 * intdiv($limit, $pair) + ($limit % $pair >= $this->minimumAdvance ? 1 : 0);
        }

        return intdiv($limit, $this->minimumAdvance);
    }

    private function limit(int $width): int
    {
        // Each glyph's measured width includes a trailing gap, but the gap after the last character
        // doesn't count toward the line limit.
        return ($width + $this->letterSpacingPx) * 1000;
    }

    private function advance(string $glyph, InlineBox $font): int
    {
        if ($glyph === InlineText::NO_BREAK_SPACE) {
            $glyph = ' ';
        }
        $width = $font->face === $this->base->face ? ($this->widths[ord($glyph)] ?? GlyphWidths::COURIER)
            : GlyphWidths::advance($font->face, $glyph);

        $word = $glyph === ' ' ? $this->wordSpacingPx + ($this->spacingDeltas[$font->sizePx][0] ?? 0) : 0;

        return $width * $font->sizePx + 1000 * ($this->letterSpacingPx + $word);
    }

    private function gapAdjustment(?InlineBox $previous, InlineBox $current): int
    {
        if ($previous === null || $this->spacingDeltas === []) {
            return 0;
        }

        // Each character contributes half of its letter spacing to the gap.
        // The line width already includes block spacing, so add only the difference.
        return 500 * (($this->spacingDeltas[$previous->sizePx][1] ?? 0) + ($this->spacingDeltas[$current->sizePx][1] ?? 0));
    }

    private function tabAdvance(int $x, Length|int|null $size): int
    {
        // For numeric tab-size, measure spaces in the block's font even when the inline font differs.
        $space = $this->advance(' ', $this->base);
        $interval = match (true) {
            $size instanceof Length => $size->tabInterval($space),
            $size === null => 8 * $space,
            default => $size * 1000,
        };
        if ($interval === 0) {
            return 0;
        }

        $distance = $interval - (($x % $interval + $interval) % $interval);
        $ch = $this->base->sizePx * GlyphWidths::advance($this->base->face, '0');

        return $distance * 2 < $ch ? $distance + $interval : $distance;
    }

    public function wrap(
        string $text,
        int $width,
        bool $keepEmpty,
        ?int $firstWidth = null,
        array $breaks = [],
        array $wrapModes = [],
        array $spaceModes = [],
        int $firstIndent = 0,
        int $restIndent = 0,
        int $markerAdvance = 0,
        bool $breakAfterMarker = false,
        ?array $leader = null,
        bool $allowOverflow = false,
        string $wrapStyle = 'auto',
    ): Generator {
        $limit = $this->limit($width);
        $first = $firstWidth === null ? $limit : $this->limit($firstWidth);
        $lines = $leader === null && $markerAdvance === 0 && $this->widths === null && $this->fonts === []
            && (!$allowOverflow || min($first, $limit) >= $this->minimumAdvance)
            && $breaks === [] && $wrapModes === [] && $spaceModes === [] && $this->wordSpacingPx === 0 && !$this->anywhere
            ? $this->courierLines($text, intdiv($first, $this->minimumAdvance), intdiv($limit, $this->minimumAdvance))
            : $this->measuredLines($text, $first - $markerAdvance, $limit, $breaks, $wrapModes, $spaceModes,
                $firstIndent * 1000 + $markerAdvance, $restIndent * 1000, $markerAdvance > 0 && $breakAfterMarker,
                $leader, $allowOverflow);
        if ($leader === null && ($wrapStyle === 'balance' || $wrapStyle === 'avoid-short-last-line')) {
            $measure = fn (array $cuts, int $start = 0): Generator => $this->measuredLines(
                $text, $start === 0 ? $first - $markerAdvance : $limit, $limit, $breaks, $wrapModes, $spaceModes,
                $start === 0 ? $firstIndent * 1000 + $markerAdvance : $restIndent * 1000,
                $restIndent * 1000, false, null, false, $cuts, $start,
            );
            $available = ($firstWidth ?? $width) * 1000 - $markerAdvance;
            $lines = $wrapStyle === 'balance'
                ? $this->balancedLines($lines, $available, $width * 1000, $measure)
                : $this->avoidShortLastLine($lines, $available, $width * 1000, $measure);
        }
        $offset = 0;
        foreach ($lines as $result) {
            $line = $result[0];
            $offset += strlen($line);
            $spaceAfter = $result[2] ?? (($text[$offset] ?? null) === ' ');
            if ($spaceAfter) {
                ++$offset;
            }
            $spaceAfter = $spaceAfter || ($keepEmpty && $line !== '' && $offset === strlen($text));
            $widthPx = $this->lineAdvance($result) / 1000;
            if (isset($result[6])) {
                yield [$line, $spaceAfter, $widthPx, $result[3], $result[4], null, $result[6]];
                continue;
            }
            if (isset($result[5])) {
                yield [$line, $spaceAfter, $widthPx, $result[3], $result[4], $result[5]];
                continue;
            }
            yield $spaceModes === [] ? [$line, $spaceAfter, $widthPx]
                : [$line, $spaceAfter, $widthPx, $result[3], $result[4]];
        }
    }

    public function ellipsis(
        string $line, ?string $source, array $boxes, array $tabs, int $available, BlockBox $block,
    ): ?Ellipsis {
        $marker = $block->constraint->overflowMarker;
        if ($marker === null) {
            return null;
        }
        $trailing = $this->letterSpacingPx * 1000;
        $width = $marker === '' ? 0 : -$trailing;
        for ($i = 0; $i < strlen($marker); ++$i) {
            $width += $this->advance($marker[$i], $this->base);
        }
        $font = $this->base;
        $previous = null;
        $used = $offset = $prefix = $advance = 0;
        // Keep the first character visible when only a narrow space remains for the ellipsis.
        // Keep both letters of an expanded sharp s together.
        for ($i = 0; $i < strlen($line) - 1; ++$i) {
            $font = $boxes[$i] ?? $font;
            $glyph = $line[$i];
            $used += $this->gapAdjustment($previous, $font) + $this->advance($glyph === "\t" ? ' ' : $glyph, $font)
                + ($tabs[$i] ?? 0);
            $previous = $glyph === "\t" ? null : $font;
            if (($source[$i + 1] ?? null) === TextRun::CONTINUATION) {
                continue;
            }
            // No gap follows the last visible letter when the string is empty.
            $next = $marker === '' ? $used - $trailing : $used + $this->gapAdjustment($previous, $this->base);
            if ($next + $width > $available && $offset > 0) {
                break;
            }
            $offset = $i + 1;
            $prefix = $used - $trailing;
            $advance = $next;
        }

        return $offset === 0 ? null
            : new Ellipsis($marker, $offset, $prefix, $advance, $width, $this->base,
                $this->wordSpacingPx, $this->letterSpacingPx, $block->color, $block->decorations);
    }

    public function suffixStarts(string $text, int $width, array $breaks = []): Generator
    {
        // With greedy wrapping, starting later never increases the line count.
        $limit = $this->limit($width);
        $end = strlen($text);
        $before = [];
        $font = $this->base;
        foreach ($this->fonts as $at => $face) {
            $before[$at] = $font;
            $font = $face;
        }
        while ($end > 0) {
            $start = $end;
            $forward = $font;
            $free = $limit;
            // With line-break: anywhere, Galley can split a word even if the whole word would fit on the next line.
            $partial = !$this->anywhere && $end < strlen($text) && !isset($breaks[$end]);
            if ($text[$start - 1] === ' ') {
                --$start;
                $font = $before[$start] ?? $font;
                $partial = false;
            }
            while ($start > 0) {
                $glyph = $text[$start - 1];
                if ($partial && ($glyph === ' ' || isset($breaks[$start]))) {
                    // Greedy wrapping can split only the first word on a line.
                    // A backward scan alone can miss a split word.
                    for ($i = $end; $i < strlen($text) && $text[$i] !== ' ' && !isset($breaks[$i]); ++$i) {
                        $forward = $this->fonts[$i] ?? $forward;
                        $free -= $this->advance($text[$i], $forward);
                        if ($free < 0) {
                            break 2;
                        }
                    }
                    $partial = false;
                }
                $free -= $this->advance($glyph, $font);
                if ($free < 0) {
                    break;
                }
                --$start;
                $font = $before[$start] ?? $font;
            }
            if (($text[$start] ?? null) === ' ') {
                $font = $this->fonts[$start] ?? $font;
                ++$start;
            }
            if ($start >= $end) {
                throw new InvalidArgumentException('The next glyph is wider than the block.');
            }
            yield $start;
            $end = $start;
        }
    }

    private function courierLines(string $text, int $first, int $rest): Generator
    {
        $start = 0;
        while (true) {
            $columns = $start === 0 ? $first : $rest;
            if ($columns < 1) {
                throw new InvalidArgumentException('The next glyph is wider than the block.');
            }
            $chunk = substr($text, $start, $columns + 1);
            $end = strpos(wordwrap($chunk, $columns, "\n", true), "\n");
            if ($end === false) {
                yield $start => [$chunk, strlen($chunk) * $this->minimumAdvance];
                return;
            }
            yield $start => [substr($chunk, 0, $end), $end * $this->minimumAdvance];
            $start += $end;
            if ($text[$start] === ' ' || $text[$start] === "\n") {
                ++$start;
            }
        }
    }

    private function lineAdvance(array $line): int
    {
        // Do not subtract trailing letter spacing when a line contains only hanging spaces because it has no final glyph.
        if (($line[4] ?? 0) === strlen($line[0])) {
            return 0;
        }

        return $line[1] - 1000 * $this->letterSpacingPx;
    }

    private static function activeBefore(array $changes, int $offset): InlineBox|WrapMode|array|null
    {
        foreach ($changes as $at => $value) {
            if ($at >= $offset) {
                break;
            }
            $active = $value;
        }

        return $active ?? null;
    }

    private function avoidShortLastLine(Generator $lines, int $first, int $rest, Closure $measure): Generator
    {
        $pair = [];
        try {
            foreach ($lines as $start => $line) {
                if ($pair === null) {
                    yield $line;
                    continue;
                }
                if ($line[0] === '') {
                    yield from $pair;
                    $pair = null;
                    yield $line;
                    continue;
                }
                if (count($pair) === 2) {
                    $earliest = array_key_first($pair);
                    yield $pair[$earliest];
                    unset($pair[$earliest]);
                }
                $pair[$start] = $line;
            }
        } catch (InvalidArgumentException $failure) {
            yield from $pair ?? [];
            throw $failure;
        }

        if ($pair === null) {
            return;
        }
        if (count($pair) === 2) {
            $start = array_key_first($pair);
            $available = $start === 0 ? $first : $rest;
            $previous = $this->lineAdvance($pair[$start]);
            $last = $this->lineAdvance($pair[array_key_last($pair)]);
            $missing = intdiv($rest + 2, 3) - $last;
            if ($missing > 0 && $previous <= $available && 2 * $previous > $available) {
                // If the previous line is 0.001 pixels shorter, the current break is rejected.
                foreach ([$missing, 1] as $move) {
                    $trial = $measure([$available - $previous + $move, 0], $start);
                    $candidate = iterator_to_array($trial, false);
                    if (count($candidate) === 2 && $trial->getReturn() !== false && !isset($candidate[0][5])
                        && 2 * $this->lineAdvance($candidate[0]) >= $available
                        && $this->lineAdvance($candidate[1]) > $last) {
                        yield from $candidate;
                        return;
                    }
                }
            }
        }

        yield from $pair;
    }

    private function balancedLines(Generator $lines, int $first, int $rest, Closure $measure): Generator
    {
        $best = [];
        $gaps = [];
        try {
            foreach ($lines as $line) {
                if ($best === null) {
                    yield $line;
                    continue;
                }
                $gap = ($best === [] ? $first : $rest) - $this->lineAdvance($line);
                $best[] = $line;
                $gaps[] = $gap;
                // The ten-line limit bounds balancing and lets longer groups use ordinary wrapping while the remaining lines stream.
                if (count($best) > 10 || $gap < 0 || $line[0] === '') {
                    yield from $best;
                    $best = null;
                }
            }
        } catch (InvalidArgumentException $failure) {
            // Keep earlier lines available so a later fit error can still trigger a page break.
            yield from $best ?? [];
            throw $failure;
        }
        if ($best === null) {
            return;
        }

        $score = self::varianceScore($gaps);
        $count = count($best);
        $low = min($gaps) + 1;
        $high = max($gaps);
        while ($low <= $high && $score > 0) {
            $cut = intdiv($low + $high, 2);
            $trial = $this->trial($measure(array_fill(0, $count, $cut)), $first, $rest, $count);
            if ($trial === null) {
                $high = $cut - 1;
                continue;
            }
            [$candidate, $spaces] = $trial;
            $low = max($cut, min($spaces)) + 1;
            $next = self::varianceScore($spaces);
            if ($next < $score) {
                [$best, $gaps, $score] = [$candidate, $spaces, $next];
            }
        }
        for ($i = $count - 2; $i >= 0 && $score > 0; --$i) {
            if ($gaps[$i] >= $gaps[$i + 1]) {
                continue;
            }
            $cuts = array_pad(array_slice($gaps, 0, $i), $count, 0);
            $cuts[$i] = $gaps[$i] + 1;
            $trial = $this->trial($measure($cuts), $first, $rest, $count);
            if ($trial === null) {
                continue;
            }
            [$candidate, $spaces] = $trial;
            $next = self::varianceScore($spaces);
            if ($next < $score) {
                [$best, $gaps, $score] = [$candidate, $spaces, $next];
            }
        }

        yield from $best;
    }

    private function trial(Generator $lines, int $first, int $rest, int $count): ?array
    {
        $candidate = $gaps = [];
        foreach ($lines as $i => $line) {
            $candidate[] = $line;
            $gaps[] = ($i === 0 ? $first : $rest) - $this->lineAdvance($line);
        }

        return count($candidate) === $count && $lines->getReturn() !== false ? [$candidate, $gaps] : null;
    }

    // When line count is fixed, summed squared gap differences favor the most even layout.
    private static function varianceScore(array $gaps): int|float
    {
        $score = 0;
        foreach ($gaps as $i => $gap) {
            for ($j = 0; $j < $i; ++$j) {
                $score += ($gap - $gaps[$j]) ** 2;
            }
        }

        return $score;
    }

    private function measuredLines(
        string $text,
        int $first,
        int $rest,
        array $breaks,
        array $wrapModes,
        array $spaceModes,
        int $firstIndent,
        int $restIndent,
        bool $breakAfterMarker,
        ?array $leader,
        bool $allowOverflow,
        array $cuts = [],
        int $start = 0,
    ): Generator {
        [$leaderAt, $patternLength, $mayWrap] = $leader ?? [PHP_INT_MAX, 0, false];
        $font = $this->base;
        $mode = WrapMode::AllowSplits;
        $spaces = [SpaceMode::Collapse, null];
        if ($start > 0) {
            $font = self::activeBefore($this->fonts, $start) ?? $font;
            $mode = self::activeBefore($wrapModes, $start) ?? $mode;
            $spaces = self::activeBefore($spaceModes, $start) ?? $spaces;
        }
        $index = 0;
        do {
            $limit = $full = $first;
            if ($cuts !== []) {
                if (!isset($cuts[$index])) {
                    return false;
                }
                $limit -= $cuts[$index++];
            }
            $indent = $firstIndent;
            $first = $rest;
            $firstIndent = $restIndent;
            $used = $hanging = $hung = 0;
            $period = $patternEnd = 0;
            $tabs = [];
            $previous = null;
            $previousFont = null;
            $hyphen = null;
            $break = $breakAfterMarker ? [0, 0, $font, $mode, $spaces, false, 0, null] : null;
            $preferred = $breakAfterMarker && isset($breaks[0]);
            $breakAfterMarker = $skip = false;
            for ($end = $start; $end < strlen($text); ++$end) {
                $font = $this->fonts[$end] ?? $font;
                $mode = $wrapModes[$end] ?? $mode;
                $spaces = $spaceModes[$end] ?? $spaces;
                $glyph = $text[$end];
                $current = $glyph === ' ' || $glyph === "\t" ? $spaces[0] : null;
                $afterSpace = $previous === SpaceMode::BreakAfter
                    || ($previous === SpaceMode::Hang && $current !== SpaceMode::Hang);
                // Keep one complete pattern with the label when the leader wraps.
                if ($end === $leaderAt && $mayWrap && $end > $start && $previous !== SpaceMode::Collapse) {
                    $break = [$end, $used - $hanging, $font, $mode, $spaces, false, $hung, null];
                } elseif ($end < $leaderAt && $end > $start && $previous !== SpaceMode::Collapse
                    && ($mode !== WrapMode::NoWrap || $afterSpace || isset($breaks[$end]))) {
                    $candidate = $breaks[$end] ?? null;
                    $extra = 0;
                    // The hyphen counts toward line width only when the word breaks at that point. An earlier break may still fit.
                    if ($candidate instanceof TextRun) {
                        $suffix = $candidate->hyphen();
                        $markerFont = $candidate->box ?? $this->base;
                        for ($i = 0; $i < strlen($suffix); ++$i) {
                            $extra += $this->advance($suffix[$i], $markerFont)
                                + $this->gapAdjustment($i === 0 ? $previousFont : $markerFont, $markerFont);
                        }
                        if ($suffix === '') {
                            $candidate = true;
                        } elseif ($used + $extra > $limit && (!$allowOverflow || $break !== null
                            || $this->anywhere || $mode->allowsEmergencyBreak())) {
                            $candidate = null;
                            $extra = 0;
                        }
                    }
                    $opportunity = $this->anywhere || $afterSpace || $current === SpaceMode::Collapse
                        || $candidate !== null || $mode->breaksBetween($text[$end - 1], $glyph);
                    // A narrower trial must preserve any word that fits on the target line so it cannot create an invalid split.
                    if ($opportunity || ($cuts === [] && !$preferred && $mode->allowsEmergencyBreak())) {
                        $preferred = $opportunity;
                        $break = [$end, $used - $hanging + $extra, $font, $mode, $spaces, $current === SpaceMode::Collapse,
                            $hung, $candidate instanceof TextRun ? $candidate : null];
                    }
                }
                $gap = $this->gapAdjustment($previousFont, $font);
                if ($glyph === "\t") {
                    // Tab stops in the label move as the leader grows.
                    if ($end >= $leaderAt) {
                        throw new InvalidArgumentException('Tabs and optional breaks are not allowed after leader().');
                    }
                    $advance = $this->tabAdvance($indent + $used + $gap, $spaces[1]);
                    $tabs[$end - $start] = $advance - $this->advance(' ', $font);
                } else {
                    $advance = $this->advance($glyph, $font);
                }
                if ($end >= $leaderAt && $end - $leaderAt < $patternLength) {
                    // Repeat leader text at the generated text's font size and apply its letter spacing to new gaps.
                    $period += $advance + 1000 * ($this->spacingDeltas[$font->sizePx][1] ?? 0);
                    $patternEnd = $used + $advance + $gap;
                }
                $advance += $gap;
                $previousFont = $glyph === "\t" ? null : $font;
                if ($current === SpaceMode::Hang) {
                    $hanging += $advance;
                    ++$hung;
                } elseif ($used + $advance > $limit && ($break !== null || !$allowOverflow || $end >= $leaderAt)) {
                    if ($cuts !== [] && $break === null) {
                        return false;
                    }
                    if ($end >= $leaderAt && $break === null) {
                        throw new InvalidArgumentException('The leader and its label must fit on one line.');
                    }
                    if ($end === $start && $break === null) {
                        throw new InvalidArgumentException('The next glyph is wider than the block.');
                    }
                    if ($break === null) {
                        throw new InvalidArgumentException($mode === WrapMode::NoWrap
                            ? 'Text with nowrap is too wide to fit on one line.'
                            : 'The word is too wide to fit on one line.');
                    }
                    [$end, $used, $font, $mode, $spaces, $skip, $hung, $hyphen] = $break;
                    while ($tabs !== [] && array_key_last($tabs) >= $end - $start) {
                        array_pop($tabs);
                    }
                    break;
                } else {
                    $hanging = $hung = 0;
                }
                $used += $advance;
                $previous = $current;
            }
            // With pre-wrap, trailing spaces affect alignment only when they fit before a forced line break.
            if ($end === strlen($text) && $hung > 0) {
                // Forced-break trailing space uses the full line width because the trial width only selects candidate breaks.
                $used = min($used, $full);
                $hung = 0;
            }
            $fill = $end > $leaderAt ? [$leaderAt - $start, $patternLength, $limit - $used, $period, $used - $patternEnd] : null;
            yield $start => [substr($text, $start, $end - $start), $used, $skip, $tabs, $hung, $hyphen, $fill];
            $start = $skip ? $end + 1 : $end;
        } while ($start < strlen($text));
    }
}
