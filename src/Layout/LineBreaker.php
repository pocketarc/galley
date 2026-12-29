<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;
use InvalidArgumentException;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\TextAlignment;
use PocketArc\Galley\Font;
use PocketArc\Galley\GlyphWidths;

final readonly class LineBreaker
{
    public int $lineHeight;
    public int $baseline;
    public int $minimumWidthPx;
    private ?array $widths;
    private int $minimumAdvance;
    private int $spaceAdvance;

    public function __construct(
        Font $font,
        private int $sizePx,
        ?int $lineHeightPx = null,
        public int $wordSpacingPx = 0,
        public int $letterSpacingPx = 0,
        private bool $anywhere = false,
    ) {
        $normalHeight = Length::normalLineHeight($sizePx);
        $this->widths = GlyphWidths::table($font);
        // Widths are in thousandths of a CSS pixel so adding gaps requires no rounding of glyph widths.
        $minimum = $sizePx * GlyphWidths::minimum($font);
        $this->minimumWidthPx = intdiv($minimum + 999, 1000);
        $this->minimumAdvance = $minimum + 1000 * $letterSpacingPx;
        $this->spaceAdvance = $sizePx * GlyphWidths::advance($font, ' ') + 1000 * ($wordSpacingPx + $letterSpacingPx);
        if ($this->minimumAdvance <= 0) {
            throw new InvalidArgumentException('Increase the letter spacing so every printable character in the font has a positive advance.');
        }
        if ($this->spaceAdvance < 0) {
            throw new InvalidArgumentException('Increase the word spacing or letter spacing to keep the next word from moving backward.');
        }
        $normalBaseline = self::normalBaseline($sizePx);
        $this->lineHeight = $lineHeightPx ?? $normalHeight;
        // To balance the space above and below the text, round the baseline to the nearest pixel,
        // with ties toward +Y (down the page).
        $this->baseline = intdiv(2 * $normalBaseline + $this->lineHeight - $normalHeight + 1, 2);
    }

    public function withAlignment(TextAlignment $alignment): self
    {
        $font = $alignment->font;
        $word = $alignment->wordSpacingPx;
        $letter = $alignment->letterSpacingPx;

        return $font->sizePx === $this->sizePx && $font->lineHeightPx === $this->lineHeight
            && $word === $this->wordSpacingPx && $letter === $this->letterSpacingPx
            && $alignment->anywhere === $this->anywhere && GlyphWidths::table($font->face) === $this->widths
            ? $this : new self($font->face, $font->sizePx, $font->lineHeightPx, $word, $letter, $alignment->anywhere);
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
        if ($this->widths === null && $this->wordSpacingPx === 0) {
            $length = strlen($text);

            return $length > intdiv($limit, $this->minimumAdvance) ? null : $length * $this->minimumAdvance - $trailing;
        }
        $width = 0;
        for ($i = 0; $i < strlen($text); ++$i) {
            $width += $this->advance($text[$i]);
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

    public function maxCharactersPerLine(int $width): int
    {
        $limit = max(0, $this->limit($width));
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

    private function advance(string $glyph): int
    {
        return $glyph === ' ' ? $this->spaceAdvance
            : ($this->widths[ord($glyph)] ?? GlyphWidths::COURIER) * $this->sizePx + $this->letterSpacingPx * 1000;
    }

    public function wrap(
        string $text,
        int $width,
        bool $keepEmpty,
        ?int $firstWidth = null,
        array $breaks = [],
    ): Generator {
        $limit = $this->limit($width);
        $first = $firstWidth === null ? $limit : $this->limit($firstWidth);
        $lines = $this->widths === null && $breaks === [] && $this->wordSpacingPx === 0 && !$this->anywhere
            ? $this->courierLines($text, intdiv($first, $this->minimumAdvance), intdiv($limit, $this->minimumAdvance))
            : $this->measuredLines($text, $first, $limit, $breaks);
        $offset = 0;
        foreach ($lines as [$line, $advance]) {
            $offset += strlen($line);
            $spaceAfter = ($text[$offset] ?? null) === ' ';
            if ($spaceAfter) {
                ++$offset;
            }
            $spaceAfter = $spaceAfter || ($keepEmpty && $line !== '' && $offset === strlen($text));
            yield [$line, $spaceAfter, $line === '' ? 0 : ($advance - 1000 * $this->letterSpacingPx) / 1000];
        }
    }

    public function suffixStarts(string $text, int $width, array $breaks = []): Generator
    {
        // With greedy wrapping, starting later never increases the line count.
        $limit = $this->limit($width);
        $end = strlen($text);
        while ($end > 0) {
            $start = $end;
            $free = $limit;
            // With line-break: anywhere, Galley can split a word even if the whole word would fit on the next line.
            $partial = !$this->anywhere && $end < strlen($text) && !isset($breaks[$end]);
            if ($text[$start - 1] === ' ') {
                --$start;
                $partial = false;
            }
            while ($start > 0) {
                $glyph = $text[$start - 1];
                if ($partial && ($glyph === ' ' || isset($breaks[$start]))) {
                    // Greedy wrapping can split only the first word on a line.
                    for ($i = $end; $i < strlen($text) && $text[$i] !== ' ' && !isset($breaks[$i]); ++$i) {
                        $free -= $this->advance($text[$i]);
                        if ($free < 0) {
                            break 2;
                        }
                    }
                    $partial = false;
                }
                $free -= $this->advance($glyph);
                if ($free < 0) {
                    break;
                }
                --$start;
            }
            if (($text[$start] ?? null) === ' ') {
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
                yield [$chunk, strlen($chunk) * $this->minimumAdvance];
                return;
            }
            yield [substr($chunk, 0, $end), $end * $this->minimumAdvance];
            $start += $end;
            if ($text[$start] === ' ' || $text[$start] === "\n") {
                ++$start;
            }
        }
    }

    private function measuredLines(string $text, int $first, int $rest, array $breaks): Generator
    {
        $start = 0;
        do {
            $limit = $start === 0 ? $first : $rest;
            $used = 0;
            $break = null;
            $beforeBreak = 0;
            for ($end = $start; $end < strlen($text); ++$end) {
                // Even with line-break: anywhere, Galley must trim a collapsed space at the end of a line.
                if ($end > $start && ($this->anywhere
                    ? $text[$end - 1] !== ' '
                    : $text[$end] === ' ' || isset($breaks[$end]))) {
                    $break = $end;
                    $beforeBreak = $used;
                }
                $advance = $this->advance($text[$end]);
                if ($used + $advance > $limit) {
                    if ($end === $start) {
                        throw new InvalidArgumentException('The next glyph is wider than the block.');
                    }
                    if ($break !== null) {
                        $end = $break;
                        $used = $beforeBreak;
                    }
                    break;
                }
                $used += $advance;
            }
            yield [substr($text, $start, $end - $start), $used];
            $start = ($text[$end] ?? null) === ' ' ? $end + 1 : $end;
        } while ($start < strlen($text));
    }
}
