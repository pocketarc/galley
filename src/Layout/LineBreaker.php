<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;
use InvalidArgumentException;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Font;
use PocketArc\Galley\GlyphWidths;

final readonly class LineBreaker
{
    public int $lineHeight;
    public int $baseline;

    public function __construct(private Font $font, private int $sizePx, ?int $lineHeightPx = null)
    {
        $normalHeight = Length::normalLineHeight($sizePx);
        $normalBaseline = self::normalBaseline($sizePx);
        $this->lineHeight = $lineHeightPx ?? $normalHeight;
        // To balance the space above and below the text, round the baseline to the nearest pixel,
        // with ties toward +Y (down the page).
        $this->baseline = intdiv(2 * $normalBaseline + $this->lineHeight - $normalHeight + 1, 2);
    }

    public static function normalBaseline(int $sizePx): int
    {
        return intdiv(7 * $sizePx + 4, 8);
    }

    public function advanceIfFits(string $text, int $maxAdvance): ?int
    {
        if ($this->font === Font::Courier) {
            $length = strlen($text);

            return $length > intdiv($maxAdvance, GlyphWidths::COURIER) ? null : $length * GlyphWidths::COURIER;
        }
        $width = 0;
        for ($i = 0; $i < strlen($text); ++$i) {
            $glyph = GlyphWidths::TIMES_ROMAN_WINANSI[ord($text[$i])];
            if ($glyph > $maxAdvance - $width) {
                return null;
            }
            $width += $glyph;
        }

        return $width;
    }

    public function fitsCharacter(int $width): bool
    {
        return $this->maxCharactersPerLine($width) > 0;
    }

    public function maxCharactersPerLine(int $width): int
    {
        $minimum = $this->font === Font::Courier ? GlyphWidths::COURIER : min(GlyphWidths::TIMES_ROMAN_WINANSI);

        return intdiv(max(0, $width) * 1000, $this->sizePx * $minimum);
    }

    public function wrap(
        string $text,
        int $width,
        bool $keepEmpty,
        ?int $firstWidth = null,
        array $breaks = [],
    ): Generator {
        $limit = intdiv($width * 1000, $this->sizePx);
        $first = $firstWidth === null ? $limit : intdiv($firstWidth * 1000, $this->sizePx);
        $lines = $this->font === Font::Courier && $breaks === []
            ? self::courierLines($text, intdiv($first, GlyphWidths::COURIER), intdiv($limit, GlyphWidths::COURIER))
            : $this->measuredLines($text, $first, $limit, $breaks);
        $offset = 0;
        foreach ($lines as [$line, $advance]) {
            $offset += strlen($line);
            $spaceAfter = ($text[$offset] ?? null) === ' ';
            if ($spaceAfter) {
                ++$offset;
            }
            $spaceAfter = $spaceAfter || ($keepEmpty && $line !== '' && $offset === strlen($text));
            yield [$line, $spaceAfter, $advance * $this->sizePx / 1000];
        }
    }

    public function suffixStarts(string $text, int $width, array $breaks = []): Generator
    {
        // With greedy wrapping, starting later never increases the line count.
        $limit = intdiv($width * 1000, $this->sizePx);
        $end = strlen($text);
        while ($end > 0) {
            $start = $end;
            $free = $limit;
            $partial = $end < strlen($text) && !isset($breaks[$end]);
            if ($text[$start - 1] === ' ') {
                --$start;
                $partial = false;
            }
            while ($start > 0) {
                $glyph = $text[$start - 1];
                if ($partial && ($glyph === ' ' || isset($breaks[$start]))) {
                    // Greedy wrapping can split only the first word on a line.
                    for ($i = $end; $i < strlen($text) && $text[$i] !== ' ' && !isset($breaks[$i]); ++$i) {
                        $free -= GlyphWidths::advance($this->font, $text[$i]);
                        if ($free < 0) {
                            break 2;
                        }
                    }
                    $partial = false;
                }
                $free -= GlyphWidths::advance($this->font, $glyph);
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

    private static function courierLines(string $text, int $first, int $rest): Generator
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
                yield [$chunk, strlen($chunk) * GlyphWidths::COURIER];
                return;
            }
            yield [substr($chunk, 0, $end), $end * GlyphWidths::COURIER];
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
                if ($end > $start && ($text[$end] === ' ' || isset($breaks[$end]))) {
                    $break = $end;
                    $beforeBreak = $used;
                }
                $advance = GlyphWidths::advance($this->font, $text[$end]);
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
