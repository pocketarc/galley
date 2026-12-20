<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;
use InvalidArgumentException;
use PocketArc\Galley\Html\BreakType;
use PocketArc\Galley\Paper;

final class TextLayout
{
    private const int FONT_SIZE = 16;
    private const int LINE_HEIGHT = 20;
    private const int BASELINE = 14;
    private const int COURIER_ADVANCE_PER_1000_EM = 600;

    public static function pages(iterable $flow, Paper $paper): Generator
    {
        $width = $paper->widthPx - 2 * $paper->marginPx;
        $columns = intdiv($width * 1000, self::FONT_SIZE * self::COURIER_ADVANCE_PER_1000_EM);
        $rows = intdiv($paper->heightPx - 2 * $paper->marginPx, self::LINE_HEIGHT);
        if ($columns < 1 || $rows < 1) {
            throw new InvalidArgumentException('The page must be at least one character wide and one line high.');
        }

        $page = [];
        $newPage = false;
        $paragraph = 0;
        foreach (self::lines($flow, $columns) as $line) {
            if ($line instanceof BreakType) {
                ++$paragraph;
                if ($line === BreakType::Page && $page !== []) {
                    $newPage = true;
                }
                continue;
            }

            if ($newPage || count($page) === $rows) {
                yield $page;
                $page = [];
            }

            $newPage = false;
            $baseline = $paper->marginPx + count($page) * self::LINE_HEIGHT + self::BASELINE;
            [$text, $spaceAfter] = $line;
            $page[] = new TextLine($text, $paper->marginPx, $baseline, self::FONT_SIZE, $paragraph, $spaceAfter);
        }

        yield $page;
    }

    private static function lines(iterable $flow, int $columns): Generator
    {
        $text = '';
        foreach ($flow as $part) {
            if (is_string($part)) {
                $text .= $part;
                continue;
            }

            yield from self::wrap($text, $columns, $part === BreakType::Line);
            $text = '';

            if ($part !== BreakType::Line) {
                yield $part;
            }
        }

        yield from self::wrap($text, $columns, false);
    }

    private static function wrap(string $text, int $columns, bool $keepEmpty): Generator
    {
        $text = trim(preg_replace('/\s+/', ' ', $text));
        if ($text === '' && !$keepEmpty) {
            return;
        }

        $offset = 0;
        foreach (explode("\n", wordwrap($text, $columns, "\n", true)) as $line) {
            $offset += strlen($line);
            $spaceAfter = ($text[$offset] ?? null) === ' ';
            if ($spaceAfter) {
                ++$offset;
            }
            yield [$line, $spaceAfter || ($keepEmpty && $line !== '' && $offset === strlen($text))];
        }
    }
}
