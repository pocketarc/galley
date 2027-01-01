<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;
use InvalidArgumentException;
use PocketArc\Galley\Css\LengthScale;
use PocketArc\Galley\Css\TextIndent;
use PocketArc\Galley\GlyphWidths;

final readonly class MarginWeight
{
    public function __construct(
        public int $minimum,
        public int $maximum,
        private int $base = 0,
        private int $step = 1,
        private ?array $pattern = null,
        private ?TextIndent $indent = null,
        private int $edges = 0,
        private ?MarginAdvances $advances = null,
    ) {}

    public static function label(array $box, int $advance, int $length, int $sheet): self
    {
        $indent = ($box['text-align']->indent?->labelOffset() ?? 0) * 1000;
        $letter = $box['letter-spacing'] * 1000;
        $table = GlyphWidths::table($box['font']);
        $advances = $box['advances'] ?? new MarginAdvances($box, [1]);
        $pattern = $box['title-pattern'] ?? null;
        if ($pattern !== null) {
            $pattern['glyphs'][] = $table === null ? null : $box['text-transform'];
            $pattern['widths'] = $table;
            $pattern['spacing'] = [$box['font-size'], $letter, $box['word-spacing'] * 1000];
            $pattern['space'] = ($table[32] ?? GlyphWidths::COURIER) * $box['font-size'] + $letter + $box['word-spacing'] * 1000;
        }

        return new self($length === 0 ? 0 : max(0, $advance + $indent), max(0, $sheet * 1000 + $indent),
            $advance + $indent - ($length === 0 ? $letter : 0), $advances->step, $pattern, $box['text-align']->indent,
            advances: $advances);
    }

    public function withEdges(int $edges): self
    {
        return new self(max(0, $this->minimum + $edges), max(0, $this->maximum + $edges),
            $this->base + $edges, $this->step, $this->pattern, $this->indent, intdiv($edges, 1000), $this->advances);
    }

    private function sharesGlyphs(self $other): bool
    {
        return $this->pattern !== null && $other->pattern !== null
            && $this->pattern['glyphs'] === $other->pattern['glyphs'] && $this->pattern['widths'] === $other->pattern['widths'];
    }

    private function scalesWith(?self $other): bool
    {
        if ($other === null || !$this->sharesGlyphs($other) || $this->pattern['copies'] !== $other->pattern['copies']
            || $this->pattern['joins'] !== $other->pattern['joins'] || $this->pattern['suffix'] !== $other->pattern['suffix']) {
            return false;
        }
        [$size, $letter, $word] = $this->pattern['spacing'];
        [$otherSize, $otherLetter, $otherWord] = $other->pattern['spacing'];
        if ($this->pattern['widths'] === null && $word === 0 && $otherWord === 0) {
            return true;
        }

        // Glyph advances scale with the font size when both spacing values scale by the same factor.
        return $letter * $otherSize === $otherLetter * $size && $word * $otherSize === $otherWord * $size;
    }

    private function increments(int $limit): int
    {
        return max(0, intdiv($limit - $this->base, $this->step));
    }

    private function at(int $n): int
    {
        return $n === 0 ? $this->minimum : max($this->minimum, $this->base + $n * $this->step);
    }

    private function breakpoints(self $other, int $last, ?self $opposite = null): array
    {
        $points = [0, $last];
        foreach (array_filter([$this, $other, $opposite]) as $weight) {
            $start = max(0, intdiv($weight->minimum - $weight->base, $weight->step));
            foreach ([1, $start, $start + 1] as $n) {
                if ($n < $last) {
                    $points[] = $n;
                }
            }
        }
        sort($points);

        return array_unique($points);
    }

    public function range(self $other, int $available, int $copies): array
    {
        $share = static fn (int $a, int $b) => $a + $b === 0 ? $available / (1 + $copies) : $available * $a / ($copies * $a + $b);
        if (!$this->scalesWith($other)) {
            if (!$this->sharesGlyphs($other) || $this->minimum !== $this->base || $other->minimum !== $other->base) {
                return [$share($this->minimum, $other->maximum), $share($this->maximum, $other->minimum)];
            }
            $table = $this->pattern['widths'];
            [$size, $letter] = $this->pattern['spacing'];
            [$otherSize, $otherLetter] = $other->pattern['spacing'];
            // The number of times a title appears can vary by box.
            $first = $this->pattern['copies'];
            $second = $other->pattern['copies'];
            $shares = [$share($first * $size, $second * $otherSize),
                $share($first * $this->pattern['space'], $second * $other->pattern['space'])];
            $endings = $this->endings($other);
            foreach ($this->pattern['joins'] as $i => $spaces) {
                foreach ($endings as [$suffix, $otherSuffix]) {
                    $shares[] = $share($this->minimum + $spaces * $this->pattern['space'] + $suffix,
                        $other->minimum + $other->pattern['joins'][$i] * $other->pattern['space'] + $otherSuffix);
                }
            }
            foreach ($table === null ? [GlyphWidths::COURIER] : [min($table), max($table)] as $glyph) {
                $shares[] = $share($first * ($glyph * $size + $letter), $second * ($glyph * $otherSize + $otherLetter));
            }

            return [min($shares), max($shares)];
        }

        $last = min($this->increments($this->maximum), $other->increments($other->maximum));
        $shares = [];
        foreach ($this->breakpoints($other, $last) as $n) {
            $shares[] = $share($this->at($n), $other->at($n));
        }

        return [min($shares), max($shares)];
    }

    private function next(int $weight): int
    {
        if ($weight <= $this->minimum) {
            return $this->minimum;
        }

        return $this->at(max(1, intdiv($weight - $this->base + $this->step - 1, $this->step)));
    }

    public function limit(int $numerator, int $scale): int
    {
        if ($this->minimum === $this->maximum) {
            return $this->maximum;
        }
        $limit = intdiv($numerator * 1000, $scale);
        if ($this->indent !== null) {
            try {
                $offset = $this->indent->labelOffset($numerator - $this->edges * $scale, $scale);
            } catch (InvalidArgumentException) {
                return $this->minimum;
            }
            $limit -= ($offset - $this->indent->labelOffset()) * 1000;
        }

        return max($this->minimum, min($limit, $this->maximum));
    }

    public function splits(self $other, LengthScale $width, int $available, int $copies, ?self $opposite = null): Generator
    {
        $fraction = $width->multiply(1, $available);
        if ($fraction === null) {
            return;
        }
        $p = $fraction->numerator;
        if ($p > intdiv($fraction->denominator, $copies)) {
            return;
        }
        $q = $fraction->denominator - $copies * $p;
        $floor = max($this->minimum, $opposite->minimum ?? 0);
        if ($p === $q && $floor === 0 && $other->minimum === 0) {
            yield [[$this, 0], [$other, 0]];
        }
        if ($p === 0 || $q === 0) {
            if ($p === 0 && $floor === 0 && $other->maximum > 0) {
                yield [[$this, 0]];
            } elseif ($q === 0 && $other->minimum === 0 && $this->maximum >= max(1, $floor)) {
                yield [[$other, 0]];
            }
            return;
        }
        if ($p > $this->maximum || $q > $other->maximum) {
            return;
        }
        $left = $this->limit($available * $p, $fraction->denominator);
        $right = $other->limit($available * $q, $fraction->denominator);
        if ($left < $floor) {
            return;
        }
        $oppositeLimit = $opposite?->limit($available * $p, $fraction->denominator);
        if ($this->scalesWith($other)) {
            $last = min($this->increments($left), $other->increments($right));
            if ($this->scalesWith($opposite)) {
                $last = min($last, $opposite->increments($oppositeLimit));
            } else {
                $opposite = null;
            }

            yield from $this->sharedSplits($other, $p, $q, $last, max(1, $floor), $opposite);
            return;
        }

        $shared = $this->sharesGlyphs($other);
        // A growing box's share must fit a whole number of glyphs exactly.
        $high = min(intdiv($left, $p), intdiv($right, $q));
        $k = max(1, intdiv($floor + $p - 1, $p), intdiv($other->minimum + $q - 1, $q));
        while ($k <= $high) {
            $a = $this->next($p * $k);
            $b = $other->next($q * $k);
            if ($a === $p * $k && $b === $q * $k) {
                $side = $a === $this->minimum ? 0 : $this->increments($a);
                $center = $b === $other->minimum ? 0 : $other->increments($b);
                $against = $this->scalesWith($opposite) ? $side : ($other->scalesWith($opposite) ? $center : 0);
                if (($opposite === null || $opposite->at($against) <= min($a, $oppositeLimit))
                    && (!$shared || $this->commonText($other, $a, $b))
                    && ($this->advances?->allows($side) ?? true) && ($other->advances?->allows($center) ?? true)) {
                    yield [[$this, $a], [$other, $b]];
                }
                ++$k;
                continue;
            }
            $k = max(intdiv($a + $p - 1, $p), intdiv($b + $q - 1, $q));
        }
    }

    public static function compatible(array $first, array $second, bool $atMost = false): bool
    {
        foreach ($first as [$a, $x]) {
            foreach ($second as [$b, $y]) {
                if ($a->sharesGlyphs($b) && !$a->commonText($b, $x, $y, $atMost)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function endings(self $other): array
    {
        $left = $this->pattern['endings'];
        $right = $other->pattern['endings'];
        $pairs = [];
        foreach ($left + $right as $ending => $_) {
            if (($ending !== 0 || ($left === [0] && $right === [0]))
                && ($left === [0] || isset($left[$ending])) && ($right === [0] || isset($right[$ending]))) {
                $pairs[$ending] = [$left[$ending] ?? 0, $right[$ending] ?? 0];
            }
        }

        return $pairs;
    }

    private function commonText(self $other, int $a, int $b, bool $atMost = false): bool
    {
        if (($a === $this->minimum && $a !== $this->base) || ($b === $other->minimum && $b !== $other->base)) {
            return true;
        }
        $left = $this->pattern;
        $right = $other->pattern;
        $endings = $this->endings($other);
        foreach ($left['joins'] as $i => $spaces) {
            $before = match ($i) {
                'empty' => $left['start'],
                'space', 'trailing', 'both' => '',
                default => null,
            };
            foreach ($endings as $ending => [$width, $otherWidth]) {
                if ($ending !== 0 && $before !== null && $before !== $ending) {
                    continue;
                }
                $x = $a - $this->base - $spaces * $left['space'] - $width;
                $y = $b - $other->base - $right['joins'][$i] * $right['space'] - $otherWidth;
                if ($x < 0 || $y < 0 || $x % $left['copies'] !== 0 || (!$atMost && $y % $right['copies'] !== 0)) {
                    continue;
                }
                if ($i === 'empty' || $i === 'space') {
                    if ($x === 0 && ($atMost || $y === 0)) {
                        return true;
                    }
                    continue;
                }
                $x = intdiv($x, $left['copies']);
                $y = intdiv($y, $right['copies']);
                if ($atMost ? self::fitsWithin($left, $right, $x, $y) : self::sameCounts($left, $right, $x, $y)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function fitsWithin(array $left, array $right, int $x, int $limit): bool
    {
        if ($left['space'] > 0 && $x * $right['space'] <= $limit * $left['space']) {
            return true;
        }
        [$size, $letter] = $left['spacing'];
        [$otherSize, $otherLetter] = $right['spacing'];
        $table = $left['widths'];
        foreach ($table === null ? [GlyphWidths::COURIER] : [min($table), max($table)] as $glyph) {
            if ($x * ($glyph * $otherSize + $otherLetter) <= $limit * ($glyph * $size + $letter)) {
                return true;
            }
        }

        return false;
    }

    private static function sameCounts(array $left, array $right, int $x, int $y): bool
    {
        // Both labels have the same extra characters and spaces even when their spacing differs.
        [$size, $letter] = $left['spacing'];
        [$otherSize, $otherLetter] = $right['spacing'];
        $table = $left['widths'];
        if ($table === null) {
            $size = GlyphWidths::COURIER * $size + $letter;
            $otherSize = GlyphWidths::COURIER * $otherSize + $otherLetter;
            $letter = $otherLetter = 0;
        }
        $difference = $x * $otherSize - $y * $size;
        $perGlyph = $letter * $otherSize - $otherLetter * $size;
        $perSpace = $left['space'] * $otherSize - $right['space'] * $size;
        if ($perGlyph === 0) {
            if ($perSpace === 0) {
                return $difference === 0;
            }
            if ($difference % $perSpace !== 0 || ($spaces = intdiv($difference, $perSpace)) < 0) {
                return false;
            }
            $width = $x - $spaces * $left['space'];

            return $width >= 0 && ($letter !== 0 || $width % $size === 0);
        }
        $limit = max($left['space'], $right['space']) === 0 ? 0 : min(
            $left['space'] === 0 ? PHP_INT_MAX : intdiv($x, $left['space']),
            $right['space'] === 0 ? PHP_INT_MAX : intdiv($y, $right['space']),
        );
        for ($spaces = 0; $spaces <= $limit; ++$spaces) {
            $remaining = $difference - $spaces * $perSpace;
            if ($remaining % $perGlyph !== 0 || ($glyphs = intdiv($remaining, $perGlyph)) < 0) {
                continue;
            }
            $width = $x - $spaces * $left['space'] - $glyphs * $letter;
            if ($width % $size === 0 && $width >= $glyphs * min($table) * $size
                && $width <= $glyphs * max($table) * $size) {
                return true;
            }
        }

        return false;
    }

    private function sharedSplits(self $other, int $p, int $q, int $last, int $floor, ?self $opposite): Generator
    {
        $start = 0;
        foreach ($this->breakpoints($other, $last, $opposite) as $end) {
            $a = $this->at($start);
            $b = $other->at($start);
            $c = $opposite?->at($start) ?? 0;
            $span = $end - $start;
            $slopeA = $span === 0 ? 0 : intdiv($this->at($end) - $a, $span);
            $slopeB = $span === 0 ? 0 : intdiv($other->at($end) - $b, $span);
            $slopeC = $span === 0 || $opposite === null ? 0 : intdiv($opposite->at($end) - $c, $span);
            $difference = $q * $a - $p * $b;
            $change = $q * $slopeA - $p * $slopeB;
            $low = 0;
            $high = $span;
            foreach ([[$difference, $change], [-$difference, -$change], [$a - $floor, $slopeA],
                [$a - $c, $slopeA - $slopeC]] as [$value, $slope]) {
                if ($value < 0) {
                    if ($slope <= 0) {
                        $high = -1;
                        break;
                    }
                    $low = max($low, intdiv(-$value + $slope - 1, $slope));
                } elseif ($slope < 0) {
                    $high = min($high, intdiv($value, -$slope));
                }
            }
            if ($low <= $high && ($this->advances?->allowsBetween($start + $low, $start + $high) ?? true)) {
                for ($n = $start + $low; $n <= $start + $high; ++$n) {
                    if ($this->advances?->allows($n) ?? true) {
                        yield [[$this, $this->at($n)], [$other, $other->at($n)]];
                    }
                }
            }
            $start = $end;
        }
    }
}
