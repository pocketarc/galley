<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Css\TextTransform;
use PocketArc\Galley\GlyphWidths;
use SplPriorityQueue;

final class MarginAdvances
{
    private const int LOWERCASE_ONLY = -1;
    private const int BOUNDARY = 0;
    private const int IN_WORD = 1;

    public readonly int $step;
    private readonly int $smallest;
    private readonly array $increments;
    private array $minimums = [[], []];
    private ?SplPriorityQueue $pending = null;

    public function __construct(array $box, array $repetitions, int $case = 0, array $spaceOffsets = [0])
    {
        $table = GlyphWidths::table($box['font']);
        $transform = $box['text-transform'];
        $letter = $box['letter-spacing'] * 1000;
        $glyphs = [];
        foreach ($table ?? [GlyphWidths::COURIER] as $code => $width) {
            $lower = $code >= ord('a') && $code <= ord('z');
            $upper = $code >= ord('A') && $code <= ord('Z');
            if ($code === 32 || ($transform === TextTransform::Uppercase && $lower)
                || ($transform === TextTransform::Lowercase && $upper)) {
                continue;
            }
            $advance = $width * $box['font-size'] + $letter;
            $state = match (true) {
                $lower => self::LOWERCASE_ONLY,
                $upper, $code === ord('_'), $code >= ord('0') && $code <= ord('9') => self::IN_WORD,
                default => self::BOUNDARY,
            };
            $glyphs[$advance] = max($glyphs[$advance] ?? self::LOWERCASE_ONLY, $state);
        }
        // A space occupies one glyph position and adds word spacing to its own width.
        $space = ($table[32] ?? GlyphWidths::COURIER) * $box['font-size'] + $letter + $box['word-spacing'] * 1000;
        if ($space > 0) {
            $glyphs[$space] = max($glyphs[$space] ?? self::BOUNDARY, self::BOUNDARY);
        }

        $variableCase = $table !== null && $case === DeferredLabel::VARIABLE_CASE;
        $widths = [];
        foreach ($variableCase ? [1] : $repetitions as $count) {
            foreach ($glyphs as $glyph => $state) {
                $width = $count * $glyph;
                $widths[$width] = max($widths[$width] ?? self::LOWERCASE_ONLY, $state);
            }
        }
        $offsets = array_map(static fn (int $spaces) => $spaces * $space, $spaceOffsets);
        $step = 0;
        foreach ([...array_keys($widths), ...$offsets] as $width) {
            while ($width !== 0) {
                [$step, $width] = [$width, $step % $width];
            }
        }
        $this->step = $step;
        if ($variableCase) {
            $widths = [$step => self::IN_WORD];
        }

        // With 'capitalize', only the first letter of a word must be uppercase.
        // Grouping all letters in one word before any punctuation preserves the sum of their glyph widths.
        $initial = $table !== null && $case === DeferredLabel::WORD_START ? self::BOUNDARY : self::IN_WORD;
        $increments = [[], []];
        foreach ($widths as $width => $state) {
            $units = intdiv($width, $step);
            $increments[self::IN_WORD][$units] = self::IN_WORD;
            if ($initial === self::BOUNDARY && $state !== self::LOWERCASE_ONLY) {
                $increments[self::BOUNDARY][$units] = $state;
            }
        }
        $this->increments = $increments;
        $this->smallest = min(array_keys($increments[$initial]));
        foreach ($offsets as $offset) {
            $units = intdiv($offset, $step);
            $key = $units % $this->smallest;
            $this->minimums[$initial][$key] = min($this->minimums[$initial][$key] ?? $units, $units);
        }
    }

    public function allowsBetween(int $first, int $last): bool
    {
        if ($last - $first >= $this->smallest - 1) {
            return true;
        }
        for ($n = $first; $n <= $last; ++$n) {
            if ($this->allows($n)) {
                return true;
            }
        }

        return false;
    }

    private function reached(int $units): bool
    {
        $key = $units % $this->smallest;

        return ($this->minimums[self::BOUNDARY][$key] ?? PHP_INT_MAX) <= $units
            || ($this->minimums[self::IN_WORD][$key] ?? PHP_INT_MAX) <= $units;
    }

    public function allows(int $units): bool
    {
        // Copies of the narrowest glyph can fill any gap between widths with the same remainder.
        if ($this->reached($units)) {
            return true;
        }
        if ($this->pending === null) {
            $this->pending = new SplPriorityQueue();
            foreach ($this->minimums as $state => $widths) {
                foreach ($widths as $width) {
                    $this->pending->insert([$width, $state], -$width);
                }
            }
        }
        while (!$this->pending->isEmpty() && $this->pending->top()[0] <= $units) {
            [$width, $state] = $this->pending->extract();
            if ($this->minimums[$state][$width % $this->smallest] < $width) {
                continue;
            }
            foreach ($this->increments[$state] as $increment => $nextState) {
                $next = $width + $increment;
                $key = $next % $this->smallest;
                if (($this->minimums[$nextState][$key] ?? PHP_INT_MAX) > $next) {
                    $this->minimums[$nextState][$key] = $next;
                    $this->pending->insert([$next, $nextState], -$next);
                }
            }
        }

        return $this->reached($units);
    }
}
