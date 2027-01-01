<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Css\TextTransform;
use PocketArc\Galley\GlyphWidths;
use SplPriorityQueue;
use WeakMap;

final class MarginAdvances
{
    private const int LOWERCASE_ONLY = -1;
    private const int BOUNDARY = 0;
    private const int IN_WORD = 1;

    public readonly int $step;
    public readonly int $narrowest;
    public readonly int $widest;
    private readonly int $smallest;
    private readonly array $increments;
    private readonly array $endings;
    private array $minimums = [];
    private ?SplPriorityQueue $pending = null;
    private ?WeakMap $pairs = null;

    public function __construct(array $box, array $repetitions, array $case = [], array $spaceOffsets = [0])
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
        $this->narrowest = min(array_keys($glyphs));
        $this->widest = max(array_keys($glyphs));
        // A space occupies one glyph position and adds word spacing to its own width.
        $space = ($table[32] ?? GlyphWidths::COURIER) * $box['font-size'] + $letter + $box['word-spacing'] * 1000;
        if ($space > 0) {
            $glyphs[$space] = max($glyphs[$space] ?? self::BOUNDARY, self::BOUNDARY);
        }

        $start = $case['start'] ?? 'a';
        $suffix = $case['suffix'] ?? [];
        $changes = $case['changes'] ?? [];
        $widths = [];
        foreach ($changes !== [] ? [1] : $repetitions as $count) {
            foreach ($glyphs as $glyph => $state) {
                $width = $count * $glyph;
                $widths[$width] = max($widths[$width] ?? self::LOWERCASE_ONLY, $state);
            }
        }
        if ($space > 0) {
            foreach ($case['space-repetitions'] ?? [] as $count) {
                $width = $count * $space;
                $widths[$width] = max($widths[$width] ?? self::BOUNDARY, self::BOUNDARY);
            }
        }
        $offsets = array_map(static fn (int $spaces) => $spaces * $space, $spaceOffsets);
        $this->step = $step = self::commonStep([...array_keys($widths), ...$offsets, ...$suffix, ...$changes]);
        if ($table !== null && $suffix) {
            // The suffix's capitalization can change only if the continuation adds or removes a word boundary before it.
            $initial = $start;
            $this->increments = $this->transitions($table, $box, $repetitions[0], $space, $case['dutch']);
            $this->smallest = $this->cycle($initial);
            $endings = [];
            foreach ($suffix as $state => $width) {
                foreach ($offsets as $index => $offset) {
                    $endings[] = [$state, intdiv($width + $offset, $step)];
                    if ($spaceOffsets[$index] > 0 && isset($suffix['']) && $suffix[''] !== $width) {
                        $endings[] = [$state, intdiv($suffix[''] + $offset, $step)];
                    }
                }
            }
            $this->endings = $endings;
            $offsets = [0];
        } else {
            // With 'capitalize', only the first letter of a word must be uppercase.
            // Grouping all letters in one word before any punctuation preserves the sum of their glyph widths.
            $initial = $table !== null && $start === '' ? self::BOUNDARY : self::IN_WORD;
            $endings = [[self::BOUNDARY, 0], [self::IN_WORD, 0]];
            $increments = [[], []];
            foreach ($widths as $width => $state) {
                $units = intdiv($width, $step);
                $increments[self::IN_WORD][] = [$units, self::IN_WORD];
                if ($initial === self::BOUNDARY && $state !== self::LOWERCASE_ONLY) {
                    $increments[self::BOUNDARY][] = [$units, $state];
                }
            }
            if ($changes !== []) {
                $initial = self::BOUNDARY;
                $increments[$initial] = $increments[self::IN_WORD];
                $endings = [[self::IN_WORD, 0]];
                if (isset($case['empty'])) {
                    $endings[] = [$initial, intdiv($case['empty'], $step)];
                }
                if ($space === 0) {
                    $increments[$initial][] = [0, self::IN_WORD];
                }
                foreach ($changes as $change) {
                    $increments[self::IN_WORD][] = [intdiv($change, $step), self::IN_WORD];
                }
            }
            $this->endings = $endings;
            $this->increments = $increments;
            $this->smallest = min(array_filter(array_column($increments[$initial], 0)));
        }
        foreach ($offsets as $offset) {
            $units = intdiv($offset, $step);
            $key = $units % $this->smallest;
            $this->minimums[$initial][$key] = min($this->minimums[$initial][$key] ?? $units, $units);
        }
    }

    public static function commonStep(array $widths): int
    {
        $step = 0;
        foreach ($widths as $width) {
            while ($width !== 0) {
                [$step, $width] = [$width, $step % $width];
            }
        }

        return $step;
    }

    private function transitions(array $table, array $box, int $copies, int $space, bool $dutch): array
    {
        $transitions = [];
        foreach ($dutch ? ['', 'a', "a'", 'i'] : ['', 'a', "a'"] as $before) {
            $steps = [];
            foreach ($table as $code => $width) {
                $char = chr($code);
                if (($before === '' && $char >= 'a' && $char <= 'z') || ($before === 'i' && $char === 'j')) {
                    continue;
                }
                $after = match (true) {
                    $dutch && $before === '' && $char === 'I' => 'i',
                    $char === "'" && ($before === 'a' || $before === 'i') => "a'",
                    preg_match('/[A-Za-z0-9_]/', $char) === 1 => 'a',
                    default => '',
                };
                $advance = $code === 32 ? $space : $width * $box['font-size'] + 1000 * $box['letter-spacing'];
                $units = intdiv($advance * $copies, $this->step);
                $steps[$after.':'.$units] = [$units, $after];
            }
            $transitions[$before] = array_values($steps);
        }

        return $transitions;
    }

    private function cycle(string $start): int
    {
        $shortest = PHP_INT_MAX;
        foreach ($this->increments[$start] as [$width, $next]) {
            if ($next === $start && $width > 0) {
                $shortest = min($shortest, $width);
            }
            foreach ($this->increments[$next] as [$extra, $end]) {
                if ($end === $start && $width + $extra > 0) {
                    $shortest = min($shortest, $width + $extra);
                }
            }
        }

        return $shortest;
    }

    public function pairs(self $other, array $left, array $right): MarginGlyphPairs
    {
        $this->pairs ??= new WeakMap();

        return $this->pairs[$other] ??= new MarginGlyphPairs($left, $right);
    }

    public function allowsBetween(int $first, int $last): bool
    {
        if ($last - $first >= $this->smallest - 1 && $this->reached(0)) {
            return true;
        }
        for ($n = max($first, $last - $this->smallest + 1); $n <= $last; ++$n) {
            if ($this->allows($n)) {
                return true;
            }
        }

        return false;
    }

    private function reached(int $units): bool
    {
        foreach ($this->endings as [$state, $offset]) {
            $width = $units - $offset;
            if (($this->minimums[$state][$width % $this->smallest] ?? PHP_INT_MAX) <= $width) {
                return true;
            }
        }

        return false;
    }

    public function allows(int $units): bool
    {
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
            foreach ($this->increments[$state] as [$increment, $nextState]) {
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
