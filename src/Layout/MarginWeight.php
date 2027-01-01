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
    ) {}

    public static function label(array $box, int $advance, int $length, int $sheet): self
    {
        $indent = ($box['text-align']->indent?->labelOffset() ?? 0) * 1000;
        $letter = $box['letter-spacing'] * 1000;
        $mono = GlyphWidths::table($box['font']) === null;
        $step = $mono ? GlyphWidths::COURIER * $box['font-size'] + $letter : $box['font-size'];
        foreach ([$mono ? 0 : abs($letter), abs($box['word-spacing']) * 1000] as $spacing) {
            while ($spacing !== 0) {
                [$step, $spacing] = [$spacing, $step % $spacing];
            }
        }
        $pattern = $box['title-pattern'] ?? null;
        if ($pattern !== null) {
            $pattern = $mono && $box['word-spacing'] === 0 ? [$pattern] : [$pattern, $box['font'], $box['font-size'], $letter,
                $box['word-spacing'], $box['text-transform']];
        }

        return new self($length === 0 ? 0 : max(0, $advance + $indent), max(0, $sheet * 1000 + $indent),
            $advance + $indent - ($length === 0 ? $letter : 0), $step, $pattern, $box['text-align']->indent);
    }

    public function withEdges(int $edges): self
    {
        return new self(max(0, $this->minimum + $edges), max(0, $this->maximum + $edges),
            $this->base + $edges, $this->step, $this->pattern, $this->indent, intdiv($edges, 1000));
    }

    private function sharesTitle(self $other): bool
    {
        return $this->pattern !== null && $this->pattern === $other->pattern;
    }

    private function increments(int $limit): int
    {
        return max(0, intdiv($limit - $this->base, $this->step));
    }

    private function at(int $n): int
    {
        return $n === 0 ? $this->minimum : max($this->minimum, $this->base + $n * $this->step);
    }

    private function breakpoints(self $other, int $last): array
    {
        $points = [0, $last];
        foreach ([$this, $other] as $weight) {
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
        if (!$this->sharesTitle($other)) {
            return [$share($this->minimum, $other->maximum), $share($this->maximum, $other->minimum)];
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

    public function canShare(self $other, LengthScale $width, int $available, int $copies): bool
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
        if ($p === $q && $this->minimum === 0 && $other->minimum === 0) {
            return true;
        }
        if ($p === 0 || $q === 0) {
            return $p === 0 && $this->minimum === 0 && $other->maximum > 0
                || $q === 0 && $other->minimum === 0 && $this->maximum > 0;
        }
        if ($p > $this->maximum || $q > $other->maximum) {
            return false;
        }
        $left = $this->limit($available * $p, $fraction->denominator);
        $right = $other->limit($available * $q, $fraction->denominator);
        if ($this->sharesTitle($other)) {
            $last = min($this->increments($left), $other->increments($right));

            return $this->sharedSplit($other, $p, $q, $last);
        }

        // A growing box's share must fit a whole number of glyphs exactly.
        $high = min(intdiv($left, $p), intdiv($right, $q));
        $k = max(1, intdiv($this->minimum + $p - 1, $p), intdiv($other->minimum + $q - 1, $q));
        while ($k <= $high) {
            $a = $this->next($p * $k);
            $b = $other->next($q * $k);
            if ($a === $p * $k && $b === $q * $k) {
                return true;
            }
            $k = max(intdiv($a + $p - 1, $p), intdiv($b + $q - 1, $q));
        }

        return false;
    }

    private function sharedSplit(self $other, int $p, int $q, int $last): bool
    {
        $previous = $start = 0;
        foreach ($this->breakpoints($other, $last) as $n) {
            $difference = $q * $this->at($n) - $p * $other->at($n);
            if ($difference === 0 && $this->at($n) > 0) {
                return true;
            }
            if (($previous < 0 && $difference > 0) || ($previous > 0 && $difference < 0)) {
                $slope = intdiv($difference - $previous, $n - $start);

                if ($previous % $slope === 0) {
                    return true;
                }
            }
            $start = $n;
            $previous = $difference;
        }

        return false;
    }
}
