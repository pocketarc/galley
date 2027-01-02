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
            $pattern['transform'] = $table === null ? null : $box['text-transform'];
            if (isset($pattern['gaps'])) {
                $pattern['gaps'][] = $pattern['transform'];
            }
            if (isset($pattern['glyphs'])) {
                $pattern['glyphs'][] = $pattern['transform'];
            }
            $pattern['empty'] = $length === 0;
            $pattern['length'] = $length;
            $pattern['advance'] = $advance - ($length === 0 ? $letter : 0);
            $align = $box['text-align'];
            $pattern['word-gap'] = $align->labelShift(2, 0, 1) !== $align->labelShift(2, 1, 1);
            $pattern['occupied'] = isset($box['minimum-advance']);
            $pattern['widths'] = $table;
            $pattern['spacing'] = [$box['font-size'], $letter, $box['word-spacing'] * 1000];
            $pattern['space'] = ($table[32] ?? GlyphWidths::COURIER) * $box['font-size'] + $letter + $box['word-spacing'] * 1000;
        }

        $minimum = $length > 0 || isset($box['minimum-advance']) ? max(0, ($box['minimum-advance'] ?? $advance) + $indent) : 0;

        return new self($minimum, max(0, $sheet * 1000 + $indent),
            $advance + $indent - ($length === 0 ? $letter : 0), $advances->step, $pattern, $box['text-align']->indent,
            advances: $advances);
    }

    public function withEdges(int $edges): self
    {
        return new self(max(0, $this->minimum + $edges), max(0, $this->maximum + $edges),
            $this->base + $edges, $this->step, $this->pattern, $this->indent, intdiv($edges, 1000), $this->advances);
    }

    public static function unfinishedTitles(array $weights, array $positions = []): ?MarginTitle
    {
        $patterns = [];
        foreach ($weights as $name => $weight) {
            if (!isset($weight->pattern['glyphs']) && !isset($weight->pattern['gaps'])) {
                continue;
            }
            $id = spl_object_id($weight);
            $patterns[$id] = $weight->pattern + [
                'base' => $weight->base, 'floor' => max(0, $weight->edges * 1000), 'advances' => $weight->advances,
                'name' => $name, 'endings' => [0], 'limit' => $positions[$id] ?? PHP_INT_MAX,
            ];
        }

        return $patterns === [] ? null : new MarginTitle($patterns);
    }

    private function sharesGlyphs(self $other): bool
    {
        return isset($this->pattern['glyphs'], $other->pattern['glyphs'])
            && $this->pattern['glyphs'] === $other->pattern['glyphs'] && $this->pattern['widths'] === $other->pattern['widths'];
    }

    private function samePassages(self $other): bool
    {
        // Both copies of the label depend on the same unfinished text for capitalization.
        if (isset($this->pattern['label']) && $this->pattern['label'] === ($other->pattern['label'] ?? null)) {
            return $this->pattern['widths'] === $other->pattern['widths'];
        }
        if (isset($this->pattern['gaps'], $other->pattern['gaps'])) {
            return $this->pattern['gaps'] === $other->pattern['gaps']
                && $this->pattern['sources'] === $other->pattern['sources'] && $this->pattern['widths'] === $other->pattern['widths'];
        }

        return $this->sharesGlyphs($other) && $this->pattern['copies'] === $other->pattern['copies']
            && $this->pattern['joins'] === $other->pattern['joins'] && $this->pattern['suffix'] === $other->pattern['suffix'];
    }

    private function scalesWith(?self $other): bool
    {
        if ($other === null || !$this->samePassages($other)) {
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
        return max($this->minimum, $this->positionLimit($numerator, $scale, 0, 0));
    }

    public function positionLimit(int $numerator, int $scale, int|float $left, int|float $shift): int
    {
        if ($this->pattern === null && $this->minimum === $this->maximum) {
            return $this->maximum;
        }
        $limit = intdiv($numerator * 1000, $scale);
        if ($this->indent !== null) {
            try {
                $offset = $this->indent->labelOffset($numerator - $this->edges * $scale, $scale);
            } catch (InvalidArgumentException) {
                return $this->minimum;
            }
            $free = $numerator * 1000 - ($offset - $this->indent->labelOffset()) * $scale * 1000;
            $limit = intdiv($free, $scale);
            if ($left + $offset < 0 && $shift > 0) {
                $low = $this->base;
                while ($low < $limit) {
                    $mid = $low + intdiv($limit - $low + 1, 2);
                    $space = ($free - $mid * $scale) / ($scale * 1000);
                    if (round($left + $offset + $shift * $space, 9) < 0) {
                        $limit = $mid - 1;
                    } else {
                        $low = $mid;
                    }
                }
            }
        }

        return min($limit, $this->maximum);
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

            foreach ($this->sharedIntervals($other, $p, $q, $last, max(1, $floor), $opposite) as [$low, $high]) {
                for ($n = $low; $n <= $high; ++$n) {
                    if ($this->advances->allows($n)) {
                        yield [[$this, $this->at($n)], [$other, $other->at($n)]];
                    }
                }
            }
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

    private function firstIncrement(int $minimum): int
    {
        return $minimum <= $this->minimum ? 0 : $this->increments($this->next($minimum));
    }

    public function interval(array $constraints): array
    {
        $minimum = $this->minimum;
        $maximum = $this->maximum;
        $passages = [];
        foreach ($constraints as $constraint) {
            [$other, $low] = $constraint;
            $high = $constraint[2] ?? $low;
            if ($other === $this) {
                $minimum = max($minimum, $low);
                $maximum = min($maximum, $high);
                continue;
            }
            if ($other->pattern === null || $this->pattern === null) {
                continue;
            }
            if ($this->scalesWith($other)) {
                // When the same text scales with the font, both labels grow by the same number of width increments.
                $minimum = max($minimum, $this->at($other->firstIncrement($low)));
                $maximum = min($maximum, $this->at($other->increments($high)));
                continue;
            }
            if (isset($this->pattern['joins'], $other->pattern['joins'])
                && array_key_first($this->pattern['sources']) === array_key_first($other->pattern['sources'])) {
                $maximum = min($maximum, $other->upperBound($this, $high));
            }
            if ($low <= $other->minimum) {
                continue;
            }
            // One box can limit the width of a shared passage in another.
            $extra = $other->contribution($this, $low);
            if (count($other->pattern['sources']) === 1) {
                $id = array_key_first($other->pattern['sources']);
                $passages[$id] = max($passages[$id] ?? 0, $extra);
            } elseif ($extra > 0) {
                $minimum = max($minimum, $this->base + $extra);
            }
        }
        $growth = array_sum($passages);
        if ($growth > 0) {
            $minimum = max($minimum, $this->base + $growth);
        }

        return [$minimum, $maximum];
    }

    public function ratio(self $other, int $x, int $y, bool $fixed): ?array
    {
        $high = $fixed ? $this->limit($x, 1) : $this->maximum;
        $limit = $fixed ? $other->limit($y, 1) : $other->maximum;
        if ($this->scalesWith($other)) {
            $last = min($this->increments($high), $other->increments($limit));
            $first = null;
            $end = 0;
            foreach ($this->sharedIntervals($other, $x, $y, $last, 0, null, exact: false) as [$low, $end]) {
                $first ??= $low;
            }

            return $first === null ? null : [[$this, $this->at($first), $this->at($end)],
                [$other, $other->at($first), $other->at($end)]];
        }
        $low = $other->minimum;
        // A minimum or maximum width can fix the split while allowing a range of label width ratios.
        if ($x > 0) {
            $low = max($low, intdiv($this->minimum * $y + $x - 1, $x));
        }
        if ($y > 0) {
            $high = min($high, intdiv($limit * $x, $y));
        }

        return $this->minimum > $high || $low > $limit ? null
            : [[$this, $this->minimum, $high, [$other, $x, $y]], [$other, $low, $limit]];
    }

    private function sharedSpaces(self $other, array $range, int $low, int $high): array
    {
        [$size, $letter] = $this->pattern['spacing'];
        [$otherSize, $otherLetter] = $other->pattern['spacing'];
        [$first, $last] = $this->growth(...$range);
        [$from, $to] = $other->growth($low, $high);
        $minimum = $first * $otherSize - $to * $size;
        $maximum = $last * $otherSize - $from * $size;

        $space = $this->pattern['space'];
        $otherSpace = $other->pattern['space'];
        $step = $space * $otherSize - $otherSpace * $size;
        $spacing = $letter * $otherSize - $otherLetter * $size;
        if ($spacing !== 0) {
            if ($minimum === $maximum && $minimum % MarginAdvances::commonStep([abs($spacing), abs($step)]) !== 0) {
                return [1, 0];
            }
            $letters = min(intdiv($last, $this->advances->narrowest), intdiv($to, $other->advances->narrowest));
            $minimum -= max(0, $spacing * $letters);
            $maximum -= min(0, $spacing * $letters);
        }

        // After scaling to the same font size, glyph widths cancel.
        // The remaining difference must be an integer multiple of the difference in word spacing.
        if ($step < 0) {
            [$minimum, $maximum, $step] = [-$maximum, -$minimum, -$step];
        }
        if ($maximum < 0 || ($step === 0 && $minimum > 0)) {
            return [1, 0];
        }

        return [
            $step === 0 ? 0 : intdiv(max(0, $minimum) + $step - 1, $step),
            min($step === 0 ? PHP_INT_MAX : intdiv($maximum, $step),
                $space === 0 ? PHP_INT_MAX : intdiv($last, $space),
                $otherSpace === 0 ? PHP_INT_MAX : intdiv($to, $otherSpace)),
        ];
    }

    private function growth(int $low, int $high): array
    {
        return [$low <= max(0, $this->edges * 1000) ? 0 : max(0, $low - $this->base), max(0, $high - $this->base)];
    }

    public function feasibleRange(array $constraints): ?array
    {
        [$minimum, $maximum] = $this->interval($constraints);
        if ($minimum > $maximum) {
            return null;
        }
        $fewest = 0;
        $most = PHP_INT_MAX;
        foreach ($constraints as $constraint) {
            [$other, $low] = $constraint;
            if ($other !== $this && isset($this->pattern['label'], $other->pattern['label']) && $this->samePassages($other)) {
                [$first, $last] = $this->sharedSpaces($other, [$minimum, $maximum], $low, $constraint[2] ?? $low);
                $fewest = max($fewest, $first);
                $most = min($most, $last);
                if ($fewest > $most) {
                    return null;
                }
            }
            if ($other === $this || ($constraint[2] ?? $low) !== $low || !isset($this->pattern['glyphs'], $other->pattern['glyphs'])
                || $this->pattern['glyphs'][0] !== $other->pattern['glyphs'][0]) {
                continue;
            }
            // Both advances must come from the same characters, even when the fonts differ.
            if (!$other->commonText($this, $low, $maximum, $minimum)) {
                return null;
            }
        }

        $weight = $this->next($minimum);
        if ($weight > $maximum || ($weight > $this->minimum
            && !$this->advances->allowsBetween($this->increments($weight), $this->increments($maximum)))) {
            return null;
        }

        return [$weight, $maximum];
    }

    private function contribution(self $other, int $minimum): int
    {
        $from = $this->pattern;
        $to = $other->pattern;
        // A passage unique to one label can widen that label alone.
        if (array_diff_key($from['sources'], $to['sources']) !== [] || !empty($from['changes'])) {
            return 0;
        }
        $extra = $minimum - $this->base;
        if (isset($from['joins'], $to['joins'])) {
            $least = PHP_INT_MAX;
            foreach ($from['joins'] as $kind => $spaces) {
                $remaining = max(0, $extra - $spaces * $from['space'] - max($from['endings']));
                if ($remaining > 0 && ($kind === 'empty' || $kind === 'space')) {
                    continue;
                }
                $one = intdiv($remaining + $from['copies'] - 1, $from['copies']);
                $least = min($least, $to['joins'][$kind] * $to['space'] + $to['copies'] * $this->scaledAdvance($other, $one));
            }

            return $least;
        }

        $numerator = null;
        $denominator = 1;
        foreach ($from['sources'] as $id => $count) {
            $copies = $to['sources'][$id];
            if ($numerator === null || $copies * $denominator < $numerator * $count) {
                $numerator = $copies;
                $denominator = $count;
            }
        }
        $minimumGrowth = 0;
        if (isset($from['boundaries'])) {
            // Resolving a later title can separate two spaces that currently collapse into one.
            $between = array_sum($from['boundaries'][1]);
            $remaining = max(0, $extra - $between * $from['space']);
            $perCharacter = max($this->advances->widest, $from['space']) + $from['space'];
            $characters = intdiv($remaining + $perCharacter - 1, $perCharacter);
            $minimumGrowth = intdiv($characters * $numerator + $denominator - 1, $denominator)
                * min($other->advances->narrowest, $to['space']);
        }
        // Only leading and trailing spaces can disappear when the surrounding text changes.
        $spaces = $this->lostSpaces($other, $numerator, $denominator)
            ?? (isset($from['joins']) ? max($from['joins']) : 2 * array_sum($from['sources']));
        $extra -= $spaces * $from['space'] + max($from['endings'] ?? [0]);
        if ($extra <= 0) {
            return $minimumGrowth;
        }
        return max($minimumGrowth, $this->scaledAdvance($other, intdiv($extra * $numerator, $denominator)));
    }

    private function lostSpaces(self $other, int $numerator, int $denominator): ?int
    {
        if (!isset($this->pattern['gaps'], $other->pattern['gaps'])) {
            return null;
        }
        // A suffix can make a trailing space count toward the passage width.
        $lost = 0;
        foreach ($this->pattern['gaps'][1] as $gap => $from) {
            $to = $other->pattern['gaps'][1][$gap] ?? [0, 0, 0, 0, 0, 0];
            if (substr_count($gap, '|') !== 2 && $from[0] * $numerator !== $to[0] * $denominator) {
                return null;
            }
            $most = 0;
            for ($i = 1; $i < count($from); ++$i) {
                $most = max($most, $from[$i] - intdiv($to[$i] * $denominator, $numerator));
            }
            $lost += $most;
        }

        return $lost;
    }

    private function upperBound(self $other, int $high): int
    {
        $from = $this->pattern;
        $to = $other->pattern;
        if ($from['space'] === 0 && $to['space'] > 0) {
            return $other->maximum;
        }

        $a = $this->advances;
        $b = $other->advances;
        $ratios = $this->sharesGlyphs($other)
            ? [[$a->narrowest, $b->narrowest], [$a->widest, $b->widest]]
            : [[$a->narrowest, $b->widest]];
        if ($from['space'] > 0) {
            $ratios[] = [$from['space'], $to['space']];
        }
        $maximum = $other->minimum;
        foreach ($from['joins'] as $kind => $spaces) {
            $remaining = max(0, $high - $this->base) - $spaces * $from['space'];
            if ($remaining < 0) {
                continue;
            }
            $one = intdiv($remaining, $from['copies']);
            $extra = 0;
            foreach ($ratios as [$width, $advance]) {
                $extra = max($extra, intdiv($one * $advance, $width));
            }
            if ($extra >= $other->maximum - $other->base) {
                return $other->maximum;
            }
            $maximum = max($maximum, $other->base + $to['joins'][$kind] * $to['space']
                + $to['copies'] * $extra + max($to['endings']));
        }

        return $maximum;
    }

    private function scaledAdvance(self $other, int $width): int
    {
        // Each label's font determines the width of the shared passage.
        $a = $this->advances;
        $b = $other->advances;
        $space = $this->pattern['space'];
        $otherSpace = $other->pattern['space'];
        $widest = max($a->widest, $space);
        $characters = intdiv($width + $widest - 1, $widest);
        $minimum = $characters * min($b->narrowest, $otherSpace);
        $ratios = [[$a->widest, $b->narrowest]];
        if ($this->sharesGlyphs($other)) {
            $ratios = [[$a->narrowest, $b->narrowest], [$a->widest, $b->widest]];
        }
        if ($space > 0) {
            $ratios[] = [$space, $otherSpace];
        }
        $scaled = PHP_INT_MAX;
        foreach ($ratios as [$from, $to]) {
            $scaled = min($scaled, intdiv($width * $to + $from - 1, $from));
        }

        return max($minimum, $scaled);
    }

    public function requiredOuterWidth(int $weight): ?int
    {
        if ($this->indent === null) {
            return $weight;
        }
        $edges = $this->edges * 1000;
        $content = $this->indent->minimumLabelWidth(max(0, $weight - $edges));

        return $content === null ? null : max(0, $content + $edges);
    }

    private function endings(self $other): array
    {
        $left = $this->pattern['endings'];
        $right = $other->pattern['endings'];
        $pairs = [];
        if ($this->pattern['start'] !== $other->pattern['start']) {
            foreach ($left as $width) {
                foreach ($right as $otherWidth) {
                    $pairs[] = [$width, $otherWidth];
                }
            }

            return $pairs;
        }
        foreach ($left + $right as $ending => $_) {
            if (($ending !== 0 || ($left === [0] && $right === [0]))
                && ($left === [0] || isset($left[$ending])) && ($right === [0] || isset($right[$ending]))) {
                $pairs[$ending] = [$left[$ending] ?? 0, $right[$ending] ?? 0];
            }
        }

        return $pairs;
    }

    private function commonText(self $other, int $a, int $b, ?int $minimum = null): bool
    {
        if (($a === $this->minimum && $a !== $this->base) || ($b === $other->minimum && $b !== $other->base)) {
            return true;
        }
        $left = $this->pattern;
        $right = $other->pattern;
        $minimum ??= $b;
        // Different word spacing can require an exact number of spaces to satisfy both widths.
        $pairs = $this->advances->pairs($other->advances, $left, $right);
        $endings = $this->endings($other);
        $checked = [];
        foreach ($left['joins'] as $i => $spaces) {
            $before = match ($i) {
                'empty' => $left['start'],
                'space', 'trailing', 'both' => '',
                default => null,
            };
            foreach ($endings as $ending => [$width, $otherWidth]) {
                if ($left['start'] === $right['start'] && $ending !== 0 && $before !== null && $before !== $ending) {
                    continue;
                }
                $x = $a - $this->base - $spaces * $left['space'] - $width;
                $fixed = $other->base + $right['joins'][$i] * $right['space'] + $otherWidth;
                $y = $b - $fixed;
                if ($x < 0 || $y < 0 || $x % $left['copies'] !== 0) {
                    continue;
                }
                if ($i === 'empty' || $i === 'space') {
                    if ($x === 0 && $fixed >= $minimum) {
                        return true;
                    }
                    continue;
                }
                $x = intdiv($x, $left['copies']);
                $y = intdiv($y, $right['copies']);
                $low = $minimum === 0 ? 0 : intdiv(max(0, $minimum - $fixed) + $right['copies'] - 1, $right['copies']);
                if (isset($checked[$x][$y][$low])) {
                    continue;
                }
                $checked[$x][$y][$low] = true;
                if ($left['copies'] === 1 && $left['endings'] === [0] && $pairs->coversAllWidths($x, $low, $y)
                    && $x % $this->step === 0 && $this->advances->allows(intdiv($x, $this->step))) {
                    return true;
                }
                if ($pairs->allows($x, $y, $low)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function sharedIntervals(
        self $other, int $p, int $q, int $last, int $floor, ?self $opposite, bool $exact = true,
    ): Generator {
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
            $conditions = [[-$difference, -$change], [$a - $floor, $slopeA], [$a - $c, $slopeA - $slopeC]];
            if ($exact) {
                $conditions[] = [$difference, $change];
            }
            foreach ($conditions as [$value, $slope]) {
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
            if ($low <= $high && $this->advances->allowsBetween($start + $low, $start + $high)) {
                yield [$start + $low, $start + $high];
            }
            $start = $end;
        }
    }
}
