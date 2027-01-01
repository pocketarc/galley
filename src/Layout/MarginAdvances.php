<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Css\TextTransform;
use PocketArc\Galley\GlyphWidths;
use SplPriorityQueue;

final class MarginAdvances
{
    public readonly int $step;
    private readonly array $increments;
    private array $minimums = [0 => 0];
    private ?SplPriorityQueue $pending = null;

    public function __construct(array $box, array $repetitions, bool $variableCase = false)
    {
        $table = GlyphWidths::table($box['font']);
        $transform = $box['text-transform'];
        $letter = $box['letter-spacing'] * 1000;
        $glyphs = [];
        foreach ($table ?? [GlyphWidths::COURIER] as $code => $width) {
            if ($code === 32
                || ($transform === TextTransform::Uppercase && $code >= ord('a') && $code <= ord('z'))
                || ($transform === TextTransform::Lowercase && $code >= ord('A') && $code <= ord('Z'))) {
                continue;
            }
            $glyphs[$width * $box['font-size'] + $letter] = true;
        }
        // A space occupies one glyph position and adds word spacing to its own width.
        $space = ($table[32] ?? GlyphWidths::COURIER) * $box['font-size'] + $letter + $box['word-spacing'] * 1000;
        if ($space > 0) {
            $glyphs[$space] = true;
        }

        $variableCase = $table !== null && $variableCase;
        $widths = [];
        $step = 0;
        foreach ($variableCase ? [1] : $repetitions as $count) {
            foreach ($glyphs as $glyph => $_) {
                $width = $count * $glyph;
                $widths[$width] = true;
                while ($width !== 0) {
                    [$step, $width] = [$width, $step % $width];
                }
            }
        }
        $this->step = $step;
        if ($variableCase) {
            $this->increments = [1];
        } else {
            ksort($widths);
            $this->increments = array_map(static fn (int $width) => intdiv($width, $step), array_keys($widths));
        }
    }

    public function allowsBetween(int $first, int $last): bool
    {
        if ($last - $first >= $this->increments[0] - 1) {
            return true;
        }
        for ($n = $first; $n <= $last; ++$n) {
            if ($this->allows($n)) {
                return true;
            }
        }

        return false;
    }

    public function allows(int $units): bool
    {
        // Copies of the narrowest glyph can fill any gap between widths with the same remainder.
        $smallest = $this->increments[0];
        $remainder = $units % $smallest;
        if (isset($this->minimums[$remainder]) && $this->minimums[$remainder] <= $units) {
            return true;
        }
        if ($this->pending === null) {
            $this->pending = new SplPriorityQueue();
            $this->pending->insert(0, 0);
        }
        while (!$this->pending->isEmpty() && $this->pending->top() <= $units) {
            $width = $this->pending->extract();
            if ($this->minimums[$width % $smallest] < $width) {
                continue;
            }
            foreach ($this->increments as $increment) {
                $next = $width + $increment;
                $key = $next % $smallest;
                if (!isset($this->minimums[$key]) || $this->minimums[$key] > $next) {
                    $this->minimums[$key] = $next;
                    $this->pending->insert($next, -$next);
                }
            }
        }

        return isset($this->minimums[$remainder]) && $this->minimums[$remainder] <= $units;
    }
}
