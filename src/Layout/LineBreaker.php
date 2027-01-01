<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;
use InvalidArgumentException;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\TextAlignment;
use PocketArc\Galley\Font;
use PocketArc\Galley\GlyphWidths;
use PocketArc\Galley\Html\SpaceMode;
use PocketArc\Galley\Html\TextRun;
use PocketArc\Galley\Html\WrapMode;
use PocketArc\Galley\Paper;
use PocketArc\Galley\PdfWriter;

final readonly class LineBreaker
{
    public int $lineHeight;
    public int $baseline;
    public int $minimumWidthPx;
    public InlineBox $base;
    private ?array $widths;
    private int $minimumAdvance;
    private int $spaceAdvance;
    private int $maximumLetterSpacing;
    private bool $canMeasureSuffix;

    public function __construct(
        Font $font,
        int $sizePx,
        ?int $lineHeightPx = null,
        public int $wordSpacingPx = 0,
        public int $letterSpacingPx = 0,
        private bool $anywhere = false,
        private array $fonts = [],
        private array $spacingBySize = [],
    ) {
        $this->lineHeight = $lineHeightPx ?? Length::normalLineHeight($sizePx);
        $this->base = new InlineBox($font, $sizePx, $this->lineHeight);
        $this->baseline = $this->base->above;
        $this->widths = GlyphWidths::table($font);
        // Advances use thousandths of a CSS pixel to preserve fractional widths.
        $minimum = $sizePx * GlyphWidths::minimum($font);
        $advance = $minimum + 1000 * $letterSpacingPx;
        $space = $this->advance(' ', $this->base);
        $maximumLetter = $letterSpacingPx;
        // Ignoring a narrower inline font can underestimate how many characters fit on the next sheet.
        foreach ($fonts as $box) {
            $width = $box->sizePx * GlyphWidths::minimum($box->face);
            $letter = $this->letterAt($box->sizePx);
            $maximumLetter = max($maximumLetter, $letter);
            $minimum = min($minimum, $width);
            $advance = min($advance, $width + 1000 * $letter);
            $space = min($space, $box->sizePx * GlyphWidths::advance($box->face, ' ')
                + 1000 * ($this->wordAt($box->sizePx) + $letter));
        }
        $this->minimumWidthPx = intdiv($minimum + 999, 1000);
        $this->maximumLetterSpacing = $maximumLetter;
        $this->canMeasureSuffix = $spacingBySize === [] || ($letterSpacingPx >= 0 && $wordSpacingPx >= 0
            && !array_any($spacingBySize, static fn (array $pair) => $pair[0] < 0 || $pair[1] < 0));
        $this->minimumAdvance = $advance;
        $this->spaceAdvance = $space;
        if ($this->minimumAdvance <= 0) {
            throw new InvalidArgumentException('Increase the letter spacing so every printable character in the font has a positive advance.');
        }
        if ($this->spaceAdvance < 0) {
            throw new InvalidArgumentException('Increase the word spacing or letter spacing to keep the next word from moving backward.');
        }
    }

    public function withAlignment(TextAlignment $alignment): self
    {
        $font = $alignment->font;
        $word = $alignment->wordSpacingAt($font->sizePx);
        $letter = $alignment->letterSpacingAt($font->sizePx);

        return $font->sizePx === $this->base->sizePx && $font->lineHeightPx === $this->lineHeight
            && $word === $this->wordSpacingPx && $letter === $this->letterSpacingPx
            && $alignment->anywhere === $this->anywhere && $font->face === $this->base->face
            ? $this : new self($font->face, $font->sizePx, $font->lineHeightPx, $word, $letter, $alignment->anywhere);
    }

    public function withFonts(array $fonts, TextAlignment $alignment, array $breaks): self
    {
        $spacing = [];
        if (!is_int($alignment->wordSpacing) || !is_int($alignment->letterSpacing)) {
            foreach ($fonts as $font) {
                $spacing[$font->sizePx] = true;
            }
            foreach ($breaks as $break) {
                if ($break instanceof TextRun && $break->box !== null && $break->hyphen() !== '') {
                    $spacing[$break->box->sizePx] = true;
                }
            }
            unset($spacing[$this->base->sizePx]);
            foreach ($spacing as $size => $_) {
                $spacing[$size] = [$alignment->wordSpacingAt($size), $alignment->letterSpacingAt($size)];
            }
        }

        return $fonts === $this->fonts && $spacing === $this->spacingBySize ? $this
            : new self($this->base->face, $this->base->sizePx, $this->lineHeight,
                $this->wordSpacingPx, $this->letterSpacingPx, $this->anywhere, $fonts, $spacing);
    }

    public function wordAt(int $size): int
    {
        return $this->spacingBySize[$size][0] ?? $this->wordSpacingPx;
    }

    public function letterAt(int $size): int
    {
        return $this->spacingBySize[$size][1] ?? $this->letterSpacingPx;
    }

    public function canMeasureSuffix(): bool
    {
        return $this->canMeasureSuffix;
    }

    public function hasSpacing(): bool
    {
        return $this->wordSpacingPx !== 0 || $this->letterSpacingPx !== 0 || $this->spacingBySize !== [];
    }

    private function gapAdjustment(?InlineBox $previous, InlineBox $current): int
    {
        if ($this->spacingBySize === [] || $previous === null) {
            return 0;
        }

        return 500 * ($this->letterAt($previous->sizePx) + $this->letterAt($current->sizePx) - 2 * $this->letterSpacingPx);
    }

    public static function normalBaseline(int $sizePx): int
    {
        return intdiv(7 * $sizePx + 4, 8);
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
        return $width >= $this->minimumWidthPx;
    }

    public function checkPaper(Paper $paper): void
    {
        if (!$this->fitsCharacter($paper->printableWidthPx) || $paper->printableHeightPx < $this->lineHeight) {
            throw new InvalidArgumentException('The page must be at least one character wide and one line high.');
        }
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

    public function maxMarginCharacters(int $width): int
    {
        // Nonbreaking spaces can have zero advance, so a width limit alone cannot bound text length.
        if ($this->spaceAdvance === 0) {
            return max(PdfWriter::MAX_STRING_BYTES, $this->maxCharactersPerLine($width));
        }

        return intdiv(max(0, $this->limit($width)), min($this->minimumAdvance, $this->spaceAdvance));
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

        return $width * $font->sizePx + 1000 * ($this->letterSpacingPx + ($glyph === ' ' ? $this->wordAt($font->sizePx) : 0));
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
    ): Generator {
        $limit = $this->limit($width);
        $first = $firstWidth === null ? $limit : $this->limit($firstWidth);
        if ($markerAdvance === 0 && $this->widths === null && $this->fonts === [] && $breaks === [] && $wrapModes === []
            && $spaceModes === [] && $this->wordSpacingPx === 0 && !$this->anywhere) {
            return $this->courierLines($text, intdiv($first, $this->minimumAdvance),
                intdiv($limit, $this->minimumAdvance), $keepEmpty);
        }

        return $this->measuredLines($text, $first - $markerAdvance, $limit, $breaks, $wrapModes, $spaceModes,
            $firstIndent * 1000 + $markerAdvance, $restIndent * 1000, $keepEmpty, $markerAdvance > 0 && $breakAfterMarker);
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
            $next = null;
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
                        $previous = $forward;
                        $forward = $this->fonts[$i] ?? $forward;
                        $free -= $this->advance($text[$i], $forward) + $this->gapAdjustment($previous, $forward);
                        if ($free < 0) {
                            break 2;
                        }
                    }
                    $partial = false;
                }
                $free -= $this->advance($glyph, $font) + $this->gapAdjustment($next, $font);
                if ($free < 0) {
                    break;
                }
                --$start;
                $next = $font;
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

    private function courierLines(string $text, int $first, int $rest, bool $keepEmpty): Generator
    {
        $start = 0;
        while (true) {
            $columns = $start === 0 ? $first : $rest;
            if ($columns < 1) {
                throw new InvalidArgumentException('The next glyph is wider than the block.');
            }
            $chunk = substr($text, $start, $columns + 1);
            $end = strpos(wordwrap($chunk, $columns, "\n", true), "\n");
            $line = $end === false ? $chunk : substr($chunk, 0, $end);
            $start += strlen($line);
            $space = ($text[$start] ?? null) === ' ';
            $width = $line === '' ? 0 : (strlen($line) * $this->minimumAdvance - 1000 * $this->letterSpacingPx) / 1000;
            yield new WrappedLine($line, $space || ($keepEmpty && $line !== '' && $end === false), $width);
            if ($end === false) {
                return;
            }
            if ($space || $text[$start] === "\n") {
                ++$start;
            }
        }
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
        bool $keepEmpty,
        bool $breakAfterMarker,
    ): Generator {
        $start = 0;
        $font = $this->base;
        $mode = WrapMode::AllowSplits;
        $spaces = new SpaceStyle();
        $trailing = 1000 * $this->letterSpacingPx;
        do {
            // The marker alone can fill the first line.
            $limit = $first;
            $indent = $firstIndent;
            $first = $rest;
            $firstIndent = $restIndent;
            $used = $width = $hung = $finalSpacing = 0;
            $tabs = [];
            $previous = null;
            $previousFont = null;
            $hyphen = null;
            $break = $breakAfterMarker ? new WrapPoint(0, 0, $font, $mode, $spaces, false, 0, 0) : null;
            $preferred = $breakAfterMarker && isset($breaks[0]);
            $breakAfterMarker = $skip = false;
            for ($end = $start; $end < strlen($text); ++$end) {
                $font = $this->fonts[$end] ?? $font;
                $mode = $wrapModes[$end] ?? $mode;
                $spaces = $spaceModes[$end] ?? $spaces;
                $glyph = $text[$end];
                $current = $glyph === ' ' || $glyph === "\t" ? $spaces->mode : null;
                $afterSpace = $previous === SpaceMode::BreakAfter
                    || ($previous === SpaceMode::Hang && $current !== SpaceMode::Hang);
                if ($end > $start && $previous !== SpaceMode::Collapse && ($mode !== WrapMode::NoWrap || $afterSpace)) {
                    $extra = 0;
                    if (($candidate = $breaks[$end] ?? null) instanceof TextRun) {
                        $suffix = $candidate->hyphen();
                        $markerFont = $candidate->box ?? $this->base;
                        for ($i = 0; $i < strlen($suffix); ++$i) {
                            $extra += $this->advance($suffix[$i], $markerFont)
                                + $this->gapAdjustment($i === 0 ? $previousFont : $markerFont, $markerFont);
                        }
                        if ($suffix === '') {
                            $candidate = true;
                        } elseif ($used + $extra > $limit) {
                            $candidate = null;
                            $extra = 0;
                        }
                    }
                    $opportunity = $this->anywhere || $afterSpace || $current === SpaceMode::Collapse
                        || $candidate !== null || $mode->breaksBetween($text[$end - 1], $glyph);
                    if ($opportunity || (!$preferred && $mode->allowsEmergencyBreak())) {
                        $preferred = $opportunity;
                        $break = new WrapPoint($end, $width + $extra, $font, $mode, $spaces,
                            skipSpace: $current === SpaceMode::Collapse, hangingLength: $hung, finalSpacing: $finalSpacing,
                            hyphen: $candidate instanceof TextRun ? $candidate : null);
                    }
                }
                $gap = $this->gapAdjustment($previousFont, $font);
                if ($glyph === "\t") {
                    $advance = $this->tabAdvance($indent + $used + $gap, $spaces->tabSize);
                    $tabs[$end - $start] = new TabAdvance($advance, $advance - $this->advance(' ', $font));
                    // A zero-width tab preserves the gap after the preceding character.
                    $retained = $advance === 0 && $end > $start ? $finalSpacing : $trailing;
                    if ($advance === 0) {
                        $gap = 0;
                    } else {
                        $previousFont = null;
                    }
                } else {
                    $advance = $this->advance($glyph, $font);
                    $previousFont = $font;
                    // Negative word spacing can make a space narrower than the letter spacing removed at the end of a line.
                    $retained = max(0, $trailing - $advance);
                }
                $advance += $gap;
                if ($current === SpaceMode::Hang) {
                    ++$hung;
                } elseif ($used + $advance + $retained > $limit) {
                    if ($end === $start && $break === null) {
                        throw new InvalidArgumentException('The next glyph is wider than the block.');
                    }
                    if ($break === null) {
                        throw new InvalidArgumentException($mode === WrapMode::NoWrap
                            ? 'Text with nowrap is too wide to fit on one line.'
                            : 'The word is too wide to fit on one line.');
                    }
                    $end = $break->end;
                    $width = $break->width;
                    $font = $break->font;
                    $mode = $break->mode;
                    $spaces = $break->spaces;
                    $skip = $break->skipSpace;
                    $hung = $break->hangingLength;
                    $finalSpacing = $break->finalSpacing;
                    $hyphen = $break->hyphen;
                    while ($tabs !== [] && array_key_last($tabs) >= $end - $start) {
                        array_pop($tabs);
                    }
                    break;
                } else {
                    $width = $used + $advance + $retained - $trailing;
                    $hung = 0;
                }
                $finalSpacing = $retained;
                $used += $advance;
                $previous = $current;
            }
            // With pre-wrap, trailing spaces affect alignment only when they fit before a forced line break.
            if ($end === strlen($text) && $hung > 0) {
                $width = max(0, min($used + $finalSpacing, $limit) - $trailing);
                $hung = 0;
            }
            $line = substr($text, $start, $end - $start).($hyphen?->hyphen() ?? '');
            $spaceAfter = $skip || ($keepEmpty && $line !== '' && $end === strlen($text));
            yield new WrappedLine($line, $spaceAfter, $width / 1000, $tabs, $hung, $finalSpacing / 1000, $hyphen);
            $start = $skip ? $end + 1 : $end;
        } while ($start < strlen($text));
    }
}
