<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Closure;
use Generator;
use InvalidArgumentException;
use PocketArc\Galley\Css\LengthScale;

final readonly class MarginDimension
{
    private int $requiredPx;
    private ?int $weight;
    private ?MarginWeight $weightBounds;
    private ?int $borderBoxPx;
    private ?int $outerPx;
    private ?int $minimumOuterPx;
    private ?int $maximumOuterPx;

    public function __construct(
        ?int $contentPx,
        private ?int $measuredThousandths,
        private int $insetsPx,
        private ?int $beforePx,
        private ?int $afterPx,
        ?int $minimumPx = null,
        ?int $maximumPx = null,
        private int $minimumThousandths = 0,
        private ?array $intrinsic = null,
        ?MarginWeight $measurementBounds = null,
    ) {
        $margins = ($beforePx ?? 0) + ($afterPx ?? 0);
        if ($maximumPx !== null) {
            $maximumPx = max($minimumPx ?? 0, $maximumPx);
            // An automatically sized box's share of the row or column is never negative.
            if ($maximumPx === ($minimumPx ?? 0) || $maximumPx + $insetsPx + $margins < 0) {
                $contentPx ??= $maximumPx;
            }
        }
        if ($contentPx !== null) {
            $contentPx = max($minimumPx ?? 0, min($maximumPx ?? $contentPx, $contentPx));
        }
        $this->minimumOuterPx = $minimumPx === null || $contentPx !== null ? null : $minimumPx + $insetsPx + $margins;
        $this->maximumOuterPx = $maximumPx === null || $contentPx !== null ? null : $maximumPx + $insetsPx + $margins;
        $this->borderBoxPx = $contentPx === null ? null : $contentPx + $insetsPx;
        $this->outerPx = $contentPx === null ? null : $contentPx + $insetsPx + $margins;
        // A negative percentage indent can make the text fit once the box reaches its final width.
        $this->requiredPx = $this->outerPx ?? max(0, $insetsPx + $margins);
        $extra = ($insetsPx + $margins) * 1000;
        $this->weight = $measuredThousandths === null ? null : max(0, $measuredThousandths + $extra);
        $this->weightBounds = $measurementBounds?->withEdges($extra);
    }

    public function across(int $origin, int $available, bool $startsAtSheetEdge, string $error): array
    {
        $before = $this->beforePx;
        $after = $this->afterPx;
        if ($this->borderBoxPx === null) {
            // Margins calculated for an automatic size may no longer apply once a minimum or maximum fixes that size.
            $outer = max($this->minimumOuterPx ?? 0, min($this->maximumOuterPx ?? $available, $available));
            if ($outer !== $available) {
                return $this->fixed($outer)->across($origin, $available, $startsAtSheetEdge, $error);
            }
            if ($this->requiredPx > $available) {
                throw new InvalidArgumentException($error);
            }

            $size = $available - ($before ?? 0) - ($after ?? 0);

            return [$origin + ($before ?? 0), $size, $size, 1];
        }

        $free = $available - $this->borderBoxPx;
        // When the size across the page margin and both box margins are explicit, CSS Page ignores the margin nearest the sheet edge to preserve the box's offset from the page area.
        $offset = match (true) {
            $before === null && $after === null => $free / 2,
            $before === null || ($after !== null && $startsAtSheetEdge) => $free - $after,
            default => $before,
        };
        if ($offset < min(0, $before ?? 0) || $free - $offset < min(0, $after ?? 0)) {
            throw new InvalidArgumentException($error);
        }

        return [$origin + $offset, $this->borderBoxPx, $this->borderBoxPx, 1];
    }

    public static function checkSheet(?array $bounds, int $limit): void
    {
        if (isset($bounds[1]) && ($bounds[0] < 0 || round($bounds[0] + $bounds[1], 9) > $limit)) {
            throw new InvalidArgumentException('The border of a page margin box must stay within the sheet.');
        }
    }

    public static function along(
        array $dimensions, array $names, int $origin, int $available, string $error, int $sheet = PHP_INT_MAX,
        array $indents = [],
    ): array {
        [$bounds, $choices] = self::edge($dimensions, $names, $origin, $available, $error, $sheet, $indents);
        if ($choices !== null && !$choices()->valid()) {
            throw new InvalidArgumentException($error);
        }

        return $bounds;
    }

    public static function rows(
        array $dimensions, array $bounds, int $origin, int $available, int $sheet, array $indents,
        ?Closure $place = null,
    ): array {
        $choices = [];
        foreach (['top', 'bottom'] as $edge) {
            [$row, $splits] = self::edge($dimensions, [$edge.'-left', $edge.'-center', $edge.'-right'],
                $origin, $available, MarginLayout::WIDTH_ERROR, $sheet, $indents);
            $bounds += $row;
            if ($splits !== null) {
                $choices[] = $splits;
            }
        }
        if ($choices === []) {
            return $bounds;
        }
        $limits = $positions = [];
        foreach ($bounds as $name => [$left, , $size, $scale]) {
            $box = $dimensions[$name];
            $weight = $box->weightBounds;
            if ($weight !== null) {
                $outer = $size + (($box->beforePx ?? 0) + ($box->afterPx ?? 0)) * $scale;
                $start = $left + ($indents[$name][1] ?? 0);
                $limit = $weight->positionLimit($outer, $scale, $start, $indents[$name][3] ?? 0);
                $positions[spl_object_id($weight)] = $limit;
                $limits[] = [$weight, $weight->minimum, max($weight->minimum, $limit)];
            }
        }
        // Even without a percentage indent, neighboring labels limit the title's width.
        $titles = MarginWeight::unfinishedTitles(array_map(static fn (self $box) => $box->weightBounds, $dimensions), $positions);
        $fits = static fn (array $split, bool $complete = true) => self::fits($dimensions, $limits, $split, $available,
            $complete ? $titles : null, $place);
        do {
            if (MarginSplitIndex::compatible($choices[0](), isset($choices[1]) ? $choices[1]() : null, $fits)) {
                return $bounds;
            }
        } while ($titles?->retryDeferredSplits());

        throw new InvalidArgumentException(MarginLayout::WIDTH_ERROR);
    }

    private static function fits(
        array $dimensions, array $limits, array $constraints, int $available, ?MarginTitle $titles, ?Closure $place,
    ): bool {
        $ranges = [];
        $constraints = self::constrainRatios([...$constraints, ...$limits]);
        if ($constraints === null) {
            return false;
        }
        foreach ($dimensions as $box) {
            $weight = $box->weightBounds;
            if ($weight !== null) {
                $range = $weight->feasibleRange($constraints);
                if ($range === null) {
                    return false;
                }
                $ranges[spl_object_id($weight)] = $range;
            }
        }
        $fits = static fn (array $widths, array $labels = []) => self::hasSpace($dimensions, $available, $ranges, $widths)
            && ($labels === [] || $place === null || $place($labels));

        return $fits([]) && ($titles === null || $titles->fits($ranges, $constraints, $fits));
    }

    private static function hasSpace(array $dimensions, int $available, array $ranges, array $widths): bool
    {
        $needed = [];
        foreach ($dimensions as $name => $box) {
            if ($box->outerPx !== null) {
                $needed[$name] = $box->outerPx * 1000;
                continue;
            }
            $width = $box->minimumOuterSize();
            $weight = $box->weightBounds;
            if ($weight !== null) {
                $id = spl_object_id($weight);
                $required = $weight->requiredOuterWidth($widths[$id] ?? $ranges[$id][0]);
                if ($required === null) {
                    return false;
                }
                $width = max($width, $required);
            }
            if ($box->maximumOuterPx !== null && $width > $box->maximumOuterPx * 1000) {
                return false;
            }
            $needed[$name] = $width;
        }
        foreach (['top', 'bottom'] as $edge) {
            if (self::requiredSpace($needed[$edge.'-left'] ?? 0, $needed[$edge.'-center'] ?? null,
                $needed[$edge.'-right'] ?? 0) > $available * 1000) {
                return false;
            }
        }

        return true;
    }

    private static function constrainRatios(array $constraints): ?array
    {
        $ratios = array_filter($constraints, static fn (array $constraint) => isset($constraint[3]));
        if ($ratios === []) {
            return $constraints;
        }
        // Narrowing one title can tighten the width ratio on the opposite edge.
        $bounds = [];
        do {
            $changed = false;
            foreach ($ratios as $constraint) {
                $first = $constraint[0];
                [$second, $x, $y] = $constraint[3];
                $current = [...$constraints, ...$bounds];
                $a = $first->feasibleRange($current);
                $b = $second->feasibleRange($current);
                if ($a === null || $b === null || $a[0] * $y > $b[1] * $x) {
                    return null;
                }
                if ($x > 0 && $a[0] * $y > $b[0] * $x) {
                    $bounds[spl_object_id($second)] = [$second, intdiv($a[0] * $y + $x - 1, $x), $b[1]];
                    $changed = true;
                }
                if ($y > 0 && $a[1] * $y > $b[1] * $x) {
                    $bounds[spl_object_id($first)] = [$first, $a[0], intdiv($b[1] * $x, $y)];
                    $changed = true;
                }
            }
        } while ($changed);

        return [...$constraints, ...$bounds];
    }

    private function minimumOuterSize(): int
    {
        $edges = $this->insetsPx + ($this->beforePx ?? 0) + ($this->afterPx ?? 0);

        return max(0, ($this->minimumOuterPx ?? 0) * 1000, $edges * 1000 + $this->minimumThousandths);
    }

    private static function edge(
        array $dimensions, array $names, int $origin, int $available, string $error, int $sheet, array $indents,
    ): array {
        $boxes = [];
        foreach ($names as $i => $name) {
            if (isset($dimensions[$name])) {
                $boxes[$i] = $dimensions[$name];
            }
        }
        if ($boxes === []) {
            return [[], null];
        }
        $auto = array_filter($boxes, static fn (self $box) => $box->outerPx === null);
        if (count($auto) > 1 && !isset($boxes[1]->outerPx) && array_any($auto, static fn (self $box) => $box->weight === null)) {
            // Equal intrinsic widths imply equal shares even before the final text is known.
            $first = reset($auto);
            if ($first->intrinsic === null || !array_all($auto, $first->sameWeight(...))) {
                return self::partialBounds($boxes, $names, $origin, $available, $sheet, $error, $indents);
            }
        }
        do {
            // Each minimum can leave an adjacent box too little room to reach its maximum, so the maximums need recalculating.
            [$sizes, $scale] = self::applyMaximums($boxes, $available, $error);
            $changed = false;
            foreach ($boxes as $i => $box) {
                if ($box->minimumOuterPx !== null && $sizes[$i] < $box->minimumOuterPx * $scale) {
                    $boxes[$i] = $box->fixed($box->minimumOuterPx);
                    $changed = true;
                }
            }
        } while ($changed);

        $offsets = [0, ($available - $sizes[1] / $scale) / 2, $available - $sizes[2] / $scale];
        $bounds = [];
        foreach ($boxes as $i => $box) {
            if ($sizes[$i] < $box->requiredPx * $scale) {
                throw new InvalidArgumentException($error);
            }
            $bounds[$names[$i]] = $box->bounds($origin + $offsets[$i], $sizes[$i], $scale);
        }

        return [$bounds, null];
    }

    private function sameWeight(self $box): bool
    {
        return $this->intrinsic === $box->intrinsic
            && $this->insetsPx + $this->beforePx + $this->afterPx === $box->insetsPx + $box->beforePx + $box->afterPx;
    }

    private function proportionalRange(self $other, int $available, int $copies): array
    {
        // Matching labels carry equal weight regardless of the third box's weight.
        if ($this->intrinsic !== null && $this->sameWeight($other)) {
            $equal = $available / (1 + $copies);

            return [$equal, $equal];
        }
        $bounds = $this->weights();
        $otherBounds = $other->weights();
        if ($bounds === null || $otherBounds === null) {
            return [0, $available / $copies];
        }

        return $bounds->range($otherBounds, $available, $copies);
    }

    private function weights(): ?MarginWeight
    {
        return $this->weight === null ? $this->weightBounds : new MarginWeight($this->weight, $this->weight);
    }

    private function splits(self $other, LengthScale $width, int $available, int $copies, ?self $opposite = null): Generator
    {
        $a = $this->weights();
        $b = $other->weights();

        if ($a === null || $b === null) {
            yield [];
            return;
        }

        yield from $a->splits($b, $width, $available, $copies, $opposite?->weights());
    }

    private static function partialBounds(
        array $boxes, array $names, int $origin, int $available, int $sheet, string $error, array $indents,
    ): array {
        $bounds = [];
        $required = $ranges = [];
        foreach ($boxes as $i => $box) {
            if ($box->outerPx !== null) {
                $offset = ($available - $box->outerPx) * $i / 2;
                $bounds[$names[$i]] = $box->bounds($origin + $offset, $box->outerPx, 1);
                $required[$i] = $box->outerPx * 1000;
                continue;
            }
            $required[$i] = $box->minimumOuterSize();
            if ($box->maximumOuterPx !== null && $required[$i] > $box->maximumOuterPx * 1000) {
                throw new InvalidArgumentException($error);
            }
        }
        self::checkRequired($required[0] ?? 0, $required[1] ?? null, $required[2] ?? 0, $available * 1000, $error);
        foreach ([0, 1, 2] as $i) {
            $box = $boxes[$i] ?? null;
            if ($box === null || $box->outerPx !== null) {
                continue;
            }
            // An auto-sized box that extends past a sheet edge will still overflow with a larger share.
            $anchor = $i / 2;
            $offset = $i === 0 ? 0 : ($available - $required[$i] / 1000) * $anchor;
            $minimum = $box->bounds($origin + $offset, $required[$i], 1000);
            self::checkSheet($minimum, $sheet);
            // A centered box leaves equal space on both sides.
            $maximum = match (true) {
                $i === 1 => $available * 1000 - 2 * max($required[0] ?? 0, $required[2] ?? 0),
                isset($required[1]) => intdiv($available * 1000 - $required[1] + 1, 2),
                default => $available * 1000 - ($required[2 - $i] ?? 0),
            };
            if ($box->maximumOuterPx !== null) {
                $maximum = min($maximum, $box->maximumOuterPx * 1000);
            }
            $before = $box->beforePx ?? 0;
            $after = $box->afterPx ?? 0;
            $left = $origin + $before;
            $right = $sheet === PHP_INT_MAX ? PHP_INT_MAX : $sheet - $origin - $available + $after;
            $extra = match ($i) {
                0 => $right,
                1 => 2 * min($left, $right),
                2 => $left,
            };
            if ($extra !== PHP_INT_MAX) {
                $maximum = min($maximum, ($available + $extra) * 1000);
            }
            if ($maximum === $required[$i]) {
                $bounds[$names[$i]] = $minimum;
            }
            $ranges[$i] = new MarginRange($required[$i] / 1000, $maximum / 1000);
            if (isset($indents[$names[$i]])) {
                [$indent, $inset, $advance, $shift] = $indents[$names[$i]];
                $edges = $box->insetsPx + $before + $after;
                [$low, $high, $step] = $indent->labelWidths($minimum[0] + $inset, $advance, $shift,
                    $required[$i] - $edges * 1000, $maximum - $edges * 1000, $anchor)
                    ?? throw new InvalidArgumentException($error);
                $ranges[$i] = new MarginRange($low + $edges, $high + $edges, $step, -$edges);
            }
        }
        // Neighboring boxes must fit side by side with each percentage indent at a whole number of pixels.
        return [$bounds, static fn () => self::shareEdge($boxes, $ranges, $available)];
    }

    private static function shareEdge(array $boxes, array $ranges, int $available): Generator
    {
        if (!isset($boxes[1])) {
            // Two boxes with automatic widths fill the edge unless their maximum widths add up to less than its length.
            $total = min($available, ($boxes[0]->maximumOuterPx ?? $available) + ($boxes[2]->maximumOuterPx ?? $available));

            $least = max(0, $boxes[0]->minimumOuterPx ?? 0, $total - ($boxes[2]->maximumOuterPx ?? $total));
            $most = min($total, $boxes[0]->maximumOuterPx ?? $total, $total - ($boxes[2]->minimumOuterPx ?? 0));
            [$low, $high] = $boxes[0]->proportionalRange($boxes[2], $available, 1);
            $share = new MarginRange(max($least, min($most, $low)), max($least, min($most, $high)));

            // A minimum or maximum width can force a split that label widths alone rule out.
            foreach (MarginRange::intersections([$ranges[0], $ranges[2]->remaining($total), $share]) as $width) {
                if ($width instanceof MarginRange) {
                    [$start, $end, $units] = $width->limits($total);
                    // A box at its minimum or maximum width can have an intrinsic share outside this range.
                    $lower = $start <= $least * MarginRange::UNITS ? []
                        : self::ratio($boxes[2], $boxes[0], $units - $start, $start);
                    $upper = $end >= $most * MarginRange::UNITS ? []
                        : self::ratio($boxes[0], $boxes[2], $end, $units - $end);
                    if ($lower !== null && $upper !== null) {
                        yield [...$lower, ...$upper];
                    }
                    return;
                }
                if ($width->denominator === 1) {
                    $x = $width->numerator;
                    $y = $total - $x;
                    $floor = $x === $least && $low <= $least;
                    $cap = $x === $most && $high >= $most;
                    if ($floor || $cap) {
                        $limits = match (true) {
                            $floor && $cap => self::widthLimits($boxes, [0 => $x, 2 => $y]),
                            $floor => self::ratio($boxes[0], $boxes[2], $x, $y, fixed: true),
                            default => self::ratio($boxes[2], $boxes[0], $y, $x, fixed: true),
                        };
                        if ($limits !== null) {
                            yield $limits;
                        }
                        continue;
                    }
                }
                yield from $boxes[0]->splits($boxes[2], $width, $available, 1);
            }
            return;
        }

        yield from self::centerSplits($boxes, $ranges, $available);
    }

    private static function widthLimits(array $boxes, array $widths): array
    {
        $limits = [];
        foreach ($widths as $i => $size) {
            $weight = $boxes[$i]->weightBounds ?? null;
            if ($weight !== null) {
                $limits[] = [$weight, $weight->minimum, $weight->limit($size, 1)];
            }
        }

        return $limits;
    }

    private static function ratio(self $first, self $second, int $x, int $y, bool $fixed = false): ?array
    {
        $a = $first->weights();
        $b = $second->weights();
        if ($a === null || $b === null) {
            return [];
        }

        return $a->ratio($b, $x, $y, $fixed);
    }

    private static function centerLimits(array $boxes, array $fixed, array $changes, int $available, bool $maximum): Generator
    {
        if (isset($fixed[1])) {
            yield [];
            return;
        }
        // Centering the middle box requires room on each side for the wider neighbor.
        $low = 0;
        $high = $available;
        foreach ($changes as $i => $value) {
            $sides = $i === 1 ? $available - $value : 2 * $value;
            if (($i === 1) === $maximum) {
                $high = min($high, $sides);
            } else {
                $low = max($low, $sides);
            }
        }
        yield from self::centerRatios($boxes, $fixed, $low, $high, $available);
    }

    private static function centerRatios(
        array $boxes, array $fixed, int $low, int $high, int $available, int $scale = 1,
    ): Generator {
        // Both sides must stay within the upper limit, but only one needs to reach the lower limit.
        $limits = [];
        $sides = [];
        foreach ([0, 2] as $i) {
            if (!isset($boxes[$i]) || isset($fixed[$i])) {
                continue;
            }
            $sides[] = $boxes[$i];
            if ($high < $available) {
                $upper = self::ratio($boxes[$i], $boxes[1], $high, 2 * ($available - $high));
                if ($upper === null) {
                    return;
                }
                $limits = [...$limits, ...$upper];
            }
        }
        if ($low <= 2 * $scale * max(0, $fixed[0] ?? 0, $fixed[2] ?? 0)) {
            yield $limits;
            return;
        }
        foreach ($sides as $side) {
            $lower = self::ratio($boxes[1], $side, 2 * ($available - $low), $low);
            if ($lower !== null) {
                yield [...$limits, ...$lower];
            }
        }
    }

    private static function centerSplits(
        array $boxes, array $ranges, int $available, array $minimums = [], array $maximums = [], array $prior = [],
    ): Generator {
        $fixed = $minimums + $maximums;
        foreach ($boxes as $i => $box) {
            if ($box->outerPx !== null) {
                $fixed[$i] = $box->outerPx;
            }
        }
        if (isset($fixed[1])) {
            $low = $high = ($available - $fixed[1]) / 2;
        } else {
            // Keeping the middle box centered requires room on both sides for the larger share.
            $low = $high = 0;
            foreach ([0, 2] as $i) {
                if (!isset($boxes[$i])) {
                    continue;
                }
                [$least, $most] = isset($fixed[$i]) ? [$fixed[$i], $fixed[$i]]
                    : $boxes[$i]->proportionalRange($boxes[1], $available, 2);
                $low = max($low, $least);
                $high = max($high, $most);
            }
        }
        if ($low < 0 || $high * 2 > $available) {
            return;
        }
        foreach (self::limits($boxes, $fixed, $available, $low, $high, true) as [$start, $end, $caps]) {
            if ($caps !== []) {
                foreach (self::centerLimits($boxes, $fixed, $caps, $available, true) as $limits) {
                    yield from self::centerSplits($boxes, $ranges, $available, $minimums, $maximums + $caps, [...$prior, ...$limits]);
                }
                continue;
            }
            foreach (self::limits($boxes, $fixed, $available, $start, $end, false) as [$least, $most, $floors]) {
                if ($floors !== []) {
                    foreach (self::centerLimits($boxes, $fixed, $floors, $available, false) as $limits) {
                        yield from self::centerSplits($boxes, $ranges, $available, $minimums + $floors, [], [...$prior, ...$limits]);
                    }
                    continue;
                }
                $constraints = [new MarginRange(max($least, $fixed[0] ?? 0, $fixed[2] ?? 0), $most)];
                foreach ($ranges as $i => $range) {
                    if (isset($fixed[$i])) {
                        if (!$range->allows($fixed[$i])) {
                            continue 2;
                        }
                    } else {
                        $constraints[] = $i === 1 ? $range->remaining($available, 2) : $range;
                    }
                }
                foreach (MarginRange::intersections($constraints) as $width) {
                    $limits = [...$prior, ...self::widthLimits($boxes, $fixed)];
                    if (isset($fixed[1])) {
                        yield $limits;
                        continue;
                    }
                    if ($width instanceof MarginRange) {
                        [$min, $max, $units] = $width->limits($available);
                        $splits = self::centerRatios($boxes, $fixed, 2 * $min, 2 * $max, $units, MarginRange::UNITS);
                    } else {
                        $splits = self::centerShare($boxes, $fixed, $width, $available);
                    }
                    foreach ($splits as $split) {
                        yield [...$limits, ...$split];
                    }
                }
            }
        }
    }

    private static function centerShare(array $boxes, array $fixed, LengthScale $width, int $available): Generator
    {
        foreach ([0, 2] as $side) {
            if (isset($fixed[$side])) {
                if ($width->denominator === 1 && $width->numerator === $fixed[$side]) {
                    $x = $fixed[$side];
                    $other = 2 - $side;
                    $limits = isset($boxes[$other]) && !isset($fixed[$other])
                        ? self::ratio($boxes[$other], $boxes[1], $x, $available - 2 * $x, fixed: true)
                        : [];
                    if ($limits !== null) {
                        yield $limits;
                    }
                    return;
                }
            } elseif (isset($boxes[$side])) {
                // The side that determines the center width must weigh at least as much as the other.
                $opposite = isset($fixed[2 - $side]) ? null : ($boxes[2 - $side] ?? null);
                $weight = $opposite?->weightBounds;
                $driver = $boxes[$side]->weights();
                $limit = $weight?->limit($width->numerator, $width->denominator);
                foreach ($boxes[$side]->splits($boxes[1], $width, $available, 2, $opposite) as $split) {
                    if ($weight !== null && $driver !== null) {
                        $split[] = [$weight, $weight->minimum, $limit, [$driver, 1, 1]];
                    }
                    yield $split;
                }
            }
        }
    }

    private static function limits(
        array $boxes, array $fixed, int $available, int|float $low, int|float $high, bool $maximum,
    ): array {
        $cases = [[$low, $high, []]];
        foreach ($boxes as $i => $box) {
            $limit = $maximum ? $box->maximumOuterPx : $box->minimumOuterPx;
            if (isset($fixed[$i]) || $limit === null) {
                continue;
            }
            $boundary = $i === 1 ? ($available - $limit) / 2 : $limit;
            $above = ($i !== 1) === $maximum;
            $next = [];
            foreach ($cases as [$start, $end, $changes]) {
                if ($above ? $end > $boundary : $start < $boundary) {
                    $next[] = [$above ? max($start, $boundary) : $start, $above ? $end : min($end, $boundary),
                        $changes + [$i => $limit]];
                }
                if ($above ? $start <= $boundary : $end >= $boundary) {
                    $next[] = [$above ? $start : max($start, $boundary), $above ? min($end, $boundary) : $end, $changes];
                }
            }
            $cases = $next;
        }

        return $cases;
    }

    private static function applyMaximums(array $boxes, int $available, string $error): array
    {
        do {
            [$sizes, $scale] = self::sizes($boxes[0] ?? null, $boxes[1] ?? null, $boxes[2] ?? null, $available, $error);
            $changed = false;
            foreach ($boxes as $i => $box) {
                if ($box->maximumOuterPx !== null && $sizes[$i] > $box->maximumOuterPx * $scale) {
                    $boxes[$i] = $box->fixed($box->maximumOuterPx);
                    $changed = true;
                }
            }
        } while ($changed);

        return [$sizes, $scale];
    }

    private function fixed(int $outer): self
    {
        $content = $outer - $this->insetsPx - ($this->beforePx ?? 0) - ($this->afterPx ?? 0);

        return new self($content, $this->measuredThousandths, $this->insetsPx, $this->beforePx, $this->afterPx);
    }

    private static function checkRequired(int $left, ?int $middle, int $right, int $available, string $error): void
    {
        if (self::requiredSpace($left, $middle, $right) > $available) {
            throw new InvalidArgumentException($error);
        }
    }

    private static function requiredSpace(int $left, ?int $middle, int $right): int
    {
        // An empty label still requires a centered middle box.
        return $middle === null ? $left + $right : 2 * max($left, $right) + $middle;
    }

    private static function sizes(?self $first, ?self $middle, ?self $last, int $available, string $error): array
    {
        self::checkRequired($first->requiredPx ?? 0, $middle?->requiredPx, $last->requiredPx ?? 0, $available, $error);
        // A fractional box width can yield a whole-pixel indent if the ratio stays exact.
        if ($middle === null) {
            if ($first !== null && $last !== null && $first->outerPx === null && $last->outerPx === null) {
                $total = ($first->weight ?? 0) + ($last->weight ?? 0);
                [$start, $scale] = $total === 0 ? [$available, 2] : self::proportion($available, $first->weight, $total);

                return [[$start, 0, $available * $scale - $start], $scale];
            }
            $start = $first === null ? 0 : ($first->outerPx ?? $available - ($last->outerPx ?? 0));

            return [[$start, 0, $last->outerPx ?? ($available - $start)], 1];
        }

        // An auto-sized box needs equal space on both sides to stay centered, even when only one adjacent box has a fixed size.
        if ($middle->outerPx === null) {
            [$center, $scale] = $middle->share($first, $available);
            [$other, $otherScale] = $middle->share($last, $available);
            // Cross products of valid shares can overflow even 64-bit integers.
            if ($other / $otherScale < $center / $scale) {
                [$center, $scale] = [$other, $otherScale];
            }
        } else {
            [$center, $scale] = [$middle->outerPx, 1];
        }
        $remaining = $available * $scale - $center;
        $scale *= 2;
        $start = $first?->outerPx === null ? $remaining : $first->outerPx * $scale;
        $end = $last?->outerPx === null ? $remaining : $last->outerPx * $scale;

        return [[$start, $center * 2, $end], $scale];
    }

    private function share(?self $side, int $available): array
    {
        if ($side === null) {
            return [$available, 1];
        }
        if ($side->outerPx !== null) {
            return [$available - 2 * $side->outerPx, 1];
        }
        $total = ($this->weight ?? 0) + 2 * ($side->weight ?? 0);

        // In WPT dimensions-010, each position occupies one third of the available space when all three labels are empty.
        return $total === 0 ? [$available, 3] : self::proportion($available, $this->weight, $total);
    }

    private static function proportion(int $available, int $weight, int $total): array
    {
        $gcd = $total;
        $remainder = $weight;
        while ($remainder !== 0) {
            [$gcd, $remainder] = [$remainder, $gcd % $remainder];
        }

        return [$available * intdiv($weight, $gcd), intdiv($total, $gcd)];
    }

    private function bounds(int|float $origin, int|float $size, int $scale): array
    {
        $before = $this->beforePx ?? 0;
        $size -= ($before + ($this->afterPx ?? 0)) * $scale;

        return [$origin + $before, $size / $scale, $size, $scale];
    }
}
