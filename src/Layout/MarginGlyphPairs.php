<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Css\TextTransform;
use PocketArc\Galley\GlyphWidths;
use SplPriorityQueue;

final class MarginGlyphPairs
{
    private const int SEARCH_LIMIT = 4096;

    private readonly array $low;
    private readonly array $high;
    private readonly int $step;
    private readonly int $horizontalStep;
    private readonly int $verticalStep;
    private readonly array $increments;
    private readonly array $bounded;
    private readonly int $firstStep;
    private readonly int $secondStep;
    private readonly array $shortest;
    private array $minimums = [0];
    private int $queries = 0;

    public function __construct(array $left, array $right)
    {
        $pairs = [];
        $low = $high = null;
        // The width ratio of shared text is a weighted average of its glyph width ratios.
        for ($code = 32; $code <= 126; ++$code) {
            foreach (self::glyphs($left, $right, $code) as [$x, $y]) {
                if ($x === 0 && $y === 0) {
                    continue;
                }
                $pairs[$x.':'.$y] = [$x, $y];
                if ($low === null || $y * $low[0] < $x * $low[1]) {
                    $low = [$x, $y];
                }
                if ($high === null || $y * $high[0] > $x * $high[1]) {
                    $high = [$x, $y];
                }
            }
        }

        $this->low = $low;
        $this->high = $high;
        // Each extreme glyph advances one axis by a full step and leaves the other unchanged.
        $this->step = $low[0] * $high[1] - $low[1] * $high[0];
        $this->firstStep = MarginAdvances::commonStep(array_column($pairs, 0));
        $this->secondStep = MarginAdvances::commonStep(array_column($pairs, 1));
        $increments = $bounded = $shortest = [];
        foreach ($pairs as [$x, $y]) {
            if ($x > 0) {
                $units = intdiv($x, $this->firstStep);
                $shortest[$units] = min($shortest[$units] ?? PHP_INT_MAX, $y);
            }
            [$u, $v] = $this->coordinates($x, $y);
            if ($this->step > 0 && ($u % $this->step !== 0 || $v % $this->step !== 0)) {
                $increments[] = [$u, $v];
            }
            if ($x % $low[0] !== 0 || $v !== 0) {
                $bounded[] = [$x, $v];
            }
        }
        $this->increments = $increments;
        $this->bounded = $bounded;
        $this->shortest = $shortest;
        $this->horizontalStep = MarginAdvances::commonStep([$this->step, ...array_column($increments, 0)]);
        $this->verticalStep = MarginAdvances::commonStep([$this->step, ...array_column($increments, 1)]);
    }

    private static function glyphs(array $left, array $right, int $code): iterable
    {
        $x = self::advance($left, $code);
        $y = self::advance($right, $code);
        yield [$x, $y];
        if ($code < ord('a') || $code > ord('z')) {
            return;
        }
        // A shared letter can start a word in just one label and be capitalized only there.
        $first = $left['glyphs'][2] === TextTransform::Capitalize;
        $second = $right['glyphs'][2] === TextTransform::Capitalize;
        if ($first && (!$second || $left['start'] !== $right['start'])) {
            yield [self::advance($left, $code - 32), $y];
        }
        if ($second && (!$first || $left['start'] !== $right['start'])) {
            yield [$x, self::advance($right, $code - 32)];
        }
    }

    private static function advance(array $pattern, int $code): int
    {
        if ($code === 32) {
            return $pattern['space'];
        }
        $code = match ($pattern['glyphs'][2]) {
            TextTransform::Uppercase => ord(strtoupper(chr($code))),
            TextTransform::Lowercase => ord(strtolower(chr($code))),
            default => $code,
        };
        [$size, $letter] = $pattern['spacing'];

        return ($pattern['widths'][$code] ?? GlyphWidths::COURIER) * $size + $letter;
    }

    private function coordinates(int $x, int $y): array
    {
        return [$x * $this->high[1] - $y * $this->high[0], $y * $this->low[0] - $x * $this->low[1]];
    }

    public function coversAllWidths(int $x, int $minimum, int $maximum): bool
    {
        return $this->high[0] > 0 && $x * $this->low[1] > ($minimum - 1) * $this->low[0]
            && $x * $this->high[1] < ($maximum + 1) * $this->high[0];
    }

    public function allows(int $x, int $y, ?int $minimum = null): bool
    {
        if ($x % $this->firstStep !== 0) {
            return false;
        }
        $minimum ??= $y;
        $minimum = intdiv($minimum + $this->secondStep - 1, $this->secondStep) * $this->secondStep;
        $y -= $y % $this->secondStep;
        [$width, $lower] = $this->coordinates($x, $minimum);
        [, $height] = $this->coordinates($x, $y);
        if ($width < 0 || $height < 0 || $minimum > $y) {
            return false;
        }
        if ($minimum === $y && $this->step > 0) {
            if ($width % $this->horizontalStep !== 0 || $height % $this->verticalStep !== 0) {
                return false;
            }
            return self::search($this->increments, $width, $height, $this->step);
        }
        $units = intdiv($x, $this->firstStep);
        if (++$this->queries > 8 && $units <= 4 * self::SEARCH_LIMIT) {
            $least = $this->minimumWidth($units);
            if ($least >= $minimum) {
                return $least <= $y;
            }
        }
        // A glyph with the lowest width ratio adds to the first width without changing the excess in the second.
        return self::search($this->bounded, $x, $height, $this->low[0], max(0, $lower));
    }

    private function minimumWidth(int $units): int
    {
        for ($i = count($this->minimums); $i <= $units; ++$i) {
            $width = PHP_INT_MAX;
            foreach ($this->shortest as $step => $advance) {
                if ($step <= $i && $this->minimums[$i - $step] !== PHP_INT_MAX) {
                    $width = min($width, $this->minimums[$i - $step] + $advance);
                }
            }
            $this->minimums[] = $width;
        }

        return $this->minimums[$units];
    }

    private static function search(array $increments, int $width, int $height, int $step, ?int $lower = null): bool
    {
        // The exact excess matters until the second width reaches its minimum.
        $remainder = static fn (int $v) => $lower === null ? $v % $step : max(0, $lower - $v);
        $target = $remainder($height);
        if ($width % $step === 0 && $remainder(0) === $target) {
            return true;
        }
        $best = $queued = [];
        $pending = new SplPriorityQueue();
        $pending->insert([0, 0], 0);
        while (!$pending->isEmpty()) {
            [$u, $v] = $pending->extract();
            unset($queued[$u.':'.$v]);
            $key = ($u % $step).':'.$remainder($v);
            // In order of increasing second coordinate, only a smaller first coordinate can improve on an earlier entry with the same remainders.
            if (($best[$key] ?? PHP_INT_MAX) <= $u) {
                continue;
            }
            $best[$key] = $u;
            foreach ($increments as [$du, $dv]) {
                $next = $u + $du;
                $other = $v + $dv;
                if ($next > $width || $other > $height) {
                    continue;
                }
                $rest = $remainder($other);
                if (($width - $next) % $step === 0 && $rest === $target) {
                    return true;
                }
                if (isset($queued[$next.':'.$other]) || ($best[($next % $step).':'.$rest] ?? PHP_INT_MAX) <= $next) {
                    continue;
                }
                // An incomplete search can miss a valid spelling, so the bounds still apply.
                if ($pending->count() + count($best) >= self::SEARCH_LIMIT) {
                    return true;
                }
                $queued[$next.':'.$other] = true;
                $pending->insert([$next, $other], -$other);
            }
        }

        return false;
    }
}
