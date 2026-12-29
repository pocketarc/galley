<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;
use InvalidArgumentException;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Font;

final readonly class LineBreaker
{
    private const int COURIER_ADVANCE = 600;
    private const array TIMES_ROMAN_WINANSI_ADVANCES = [
        32 => 250, 333, 408, 500, 500, 833, 778, 180, 333, 333, 500, 564, 250, 333, 250, 278,
        48 => 500, 500, 500, 500, 500, 500, 500, 500, 500, 500, 278, 278, 564, 564, 564, 444,
        64 => 921, 722, 667, 667, 722, 611, 556, 722, 722, 333, 389, 722, 611, 889, 722, 722,
        80 => 556, 722, 667, 556, 611, 722, 722, 944, 722, 722, 611, 333, 278, 333, 469, 500,
        96 => 333, 444, 500, 444, 500, 444, 333, 500, 500, 278, 278, 500, 278, 778, 500, 500,
        112 => 500, 500, 333, 389, 278, 500, 500, 722, 500, 500, 444, 480, 200, 480, 541,
    ];

    public int $lineHeight;
    public int $baseline;

    public function __construct(private Font $font, private int $sizePx, ?int $lineHeightPx = null)
    {
        $normalHeight = Length::normalLineHeight($sizePx);
        $normalBaseline = intdiv(7 * $sizePx + 4, 8);
        $this->lineHeight = $lineHeightPx ?? $normalHeight;
        // To balance the space above and below the text, round the baseline to the nearest pixel,
        // with ties toward +Y (down the page).
        $this->baseline = intdiv(2 * $normalBaseline + $this->lineHeight - $normalHeight + 1, 2);
    }

    public function advanceIfFits(string $text, int $maxAdvance): ?int
    {
        if ($this->font === Font::Courier) {
            $length = strlen($text);

            return $length > intdiv($maxAdvance, self::COURIER_ADVANCE) ? null : $length * self::COURIER_ADVANCE;
        }
        $width = 0;
        for ($i = 0; $i < strlen($text); ++$i) {
            $glyph = self::TIMES_ROMAN_WINANSI_ADVANCES[ord($text[$i])];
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
        $minimum = $this->font === Font::Courier ? self::COURIER_ADVANCE : min(self::TIMES_ROMAN_WINANSI_ADVANCES);

        return intdiv(max(0, $width) * 1000, $this->sizePx * $minimum);
    }

    public function wrap(string $text, int $width, bool $keepEmpty): Generator
    {
        $limit = intdiv($width * 1000, $this->sizePx);
        $lines = match ($this->font) {
            Font::Courier => self::courierLines($text, intdiv($limit, self::COURIER_ADVANCE)),
            Font::TimesRoman => self::proportionalLines($text, $limit),
        };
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

    public function suffixStarts(string $text, int $width): Generator
    {
        // With greedy wrapping, starting later never increases the line count.
        $limit = intdiv($width * 1000, $this->sizePx);
        $end = strlen($text);
        while ($end > 0) {
            $start = $end;
            $free = $limit;
            $partial = $end < strlen($text);
            if ($text[$start - 1] === ' ') {
                --$start;
                $partial = false;
            }
            while ($start > 0) {
                $glyph = $text[$start - 1];
                if ($glyph === ' ' && $partial) {
                    // Greedy wrapping can split only the first word on a line.
                    for ($i = $end; $i < strlen($text) && $text[$i] !== ' '; ++$i) {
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

    private function advance(string $glyph): int
    {
        return $this->font === Font::Courier ? self::COURIER_ADVANCE : self::TIMES_ROMAN_WINANSI_ADVANCES[ord($glyph)];
    }

    private static function courierLines(string $text, int $columns): Generator
    {
        if ($columns < 1) {
            throw new InvalidArgumentException('The next glyph is wider than the block.');
        }
        $start = 0;
        while (true) {
            $chunk = substr($text, $start, $columns + 1);
            $end = strpos(wordwrap($chunk, $columns, "\n", true), "\n");
            if ($end === false) {
                yield [$chunk, strlen($chunk) * self::COURIER_ADVANCE];
                return;
            }
            yield [substr($chunk, 0, $end), $end * self::COURIER_ADVANCE];
            $start += $end;
            if ($text[$start] === ' ' || $text[$start] === "\n") {
                ++$start;
            }
        }
    }

    private static function proportionalLines(string $text, int $limit): Generator
    {
        $start = 0;
        do {
            $used = 0;
            $space = null;
            $beforeSpace = 0;
            for ($end = $start; $end < strlen($text); ++$end) {
                if ($text[$end] === ' ') {
                    $space = $end;
                    $beforeSpace = $used;
                }
                $advance = self::TIMES_ROMAN_WINANSI_ADVANCES[ord($text[$end])];
                if ($used + $advance > $limit) {
                    if ($end === $start) {
                        throw new InvalidArgumentException('The next glyph is wider than the block.');
                    }
                    if ($space !== null) {
                        $end = $space;
                        $used = $beforeSpace;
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
