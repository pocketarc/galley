<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;
use InvalidArgumentException;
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

    public function __construct(private Font $font, private int $sizePx) {}

    public function fitsCharacter(int $width): bool
    {
        $minimum = $this->font === Font::Courier ? self::COURIER_ADVANCE : min(self::TIMES_ROMAN_WINANSI_ADVANCES);

        return $width * 1000 >= $this->sizePx * $minimum;
    }

    public function wrap(string $text, int $width, bool $keepEmpty): Generator
    {
        $text = trim(preg_replace('/\s+/', ' ', $text));
        if ($text === '' && !$keepEmpty) {
            return;
        }

        $limit = intdiv($width * 1000, $this->sizePx);
        $lines = match ($this->font) {
            Font::Courier => explode("\n", wordwrap($text, intdiv($limit, self::COURIER_ADVANCE), "\n", true)),
            Font::TimesRoman => self::proportionalLines($text, $limit),
        };
        $offset = 0;
        foreach ($lines as $line) {
            $offset += strlen($line);
            $spaceAfter = ($text[$offset] ?? null) === ' ';
            if ($spaceAfter) {
                ++$offset;
            }
            yield [$line, $spaceAfter || ($keepEmpty && $line !== '' && $offset === strlen($text))];
        }
    }

    private static function proportionalLines(string $text, int $limit): Generator
    {
        $start = 0;
        do {
            $used = 0;
            $space = null;
            for ($end = $start; $end < strlen($text); ++$end) {
                if ($text[$end] === ' ') {
                    $space = $end;
                }
                $used += self::TIMES_ROMAN_WINANSI_ADVANCES[ord($text[$end])];
                if ($used > $limit) {
                    if ($end === $start) {
                        throw new InvalidArgumentException('The next glyph is wider than the block.');
                    }
                    $end = $space ?? $end;
                    break;
                }
            }
            yield substr($text, $start, $end - $start);
            $start = ($text[$end] ?? null) === ' ' ? $end + 1 : $end;
        } while ($start < strlen($text));
    }
}
