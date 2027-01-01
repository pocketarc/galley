<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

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
        if ($other === null || !$this->sharesGlyphs($other) || $this->pattern['joins'] !== $other->pattern['joins']) {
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
            $shares = [$share($size, $otherSize), $share($this->pattern['space'], $other->pattern['space'])];
            foreach ($this->pattern['joins'] as $i => $spaces) {
                $shares[] = $share($this->minimum + $spaces * $this->pattern['space'],
                    $other->minimum + $other->pattern['joins'][$i] * $other->pattern['space']);
            }
            foreach ($table === null ? [GlyphWidths::COURIER] : [min($table), max($table)] as $glyph) {
                $shares[] = $share($glyph * $size + $letter, $glyph * $otherSize + $otherLetter);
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

    private function limit(int $numerator, int $scale): int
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

    public function canShare(self $other, LengthScale $width, int $available, int $copies, ?self $opposite = null): bool
    {
        $fraction = $width->multiply(1, $available);
        if ($fraction === null) {
            return false;
        }
        $p = $fraction->numerator;
        if ($p > intdiv($fraction->denominator, $copies)) {
            return false;
        }
        $q = $fraction->denominator - $copies * $p;
        $floor = max($this->minimum, $opposite->minimum ?? 0);
        if ($p === $q && $floor === 0 && $other->minimum === 0) {
            return true;
        }
        if ($p === 0 || $q === 0) {
            return $p === 0 && $floor === 0 && $other->maximum > 0
                || $q === 0 && $other->minimum === 0 && $this->maximum >= max(1, $floor);
        }
        if ($p > $this->maximum || $q > $other->maximum) {
            return false;
        }
        $left = $this->limit($available * $p, $fraction->denominator);
        $right = $other->limit($available * $q, $fraction->denominator);
        if ($left < $floor) {
            return false;
        }
        $oppositeLimit = $opposite?->limit($available * $p, $fraction->denominator);
        if ($this->scalesWith($other)) {
            $last = min($this->increments($left), $other->increments($right));
            if ($this->scalesWith($opposite)) {
                $last = min($last, $opposite->increments($oppositeLimit));
            } else {
                $opposite = null;
            }

            return $this->sharedSplit($other, $p, $q, $last, max(1, $floor), $opposite);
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
                    return true;
                }
                ++$k;
                continue;
            }
            $k = max(intdiv($a + $p - 1, $p), intdiv($b + $q - 1, $q));
        }

        return false;
    }

    private function commonText(self $other, int $a, int $b): bool
    {
        if (($a === $this->minimum && $a !== $this->base) || ($b === $other->minimum && $b !== $other->base)) {
            return true;
        }
        $left = $this->pattern;
        $right = $other->pattern;
        $copies = $left['copies'];
        foreach ($left['joins'] as $i => $spaces) {
            $before = match ($i) {
                'empty' => $left['start'],
                'space', 'trailing', 'both' => '',
                default => null,
            };
            foreach ($left['endings'] as $ending => $width) {
                if ($ending !== 0 && $before !== null && $before !== $ending) {
                    continue;
                }
                $x = $a - $this->base - $spaces * $left['space'] - $width;
                $y = $b - $other->base - $right['joins'][$i] * $right['space'] - $right['endings'][$ending];
                if ($x < 0 || $y < 0 || $x % $copies !== 0 || $y % $copies !== 0) {
                    continue;
                }
                if ($i === 'empty' || $i === 'space') {
                    if ($x === 0 && $y === 0) {
                        return true;
                    }
                    continue;
                }
                if (self::sameCounts($left, $right, intdiv($x, $copies), intdiv($y, $copies))) {
                    return true;
                }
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

    private function sharedSplit(self $other, int $p, int $q, int $last, int $floor, ?self $opposite): bool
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
                return true;
            }
            $start = $end;
        }

        return false;
    }
}
