<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use InvalidArgumentException;
use PocketArc\Galley\Css\Length;

final readonly class MarginDimension
{
    private int $requiredPx;
    private ?int $weight;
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
        $this->weight = $measuredThousandths === null ? null : max(0, $measuredThousandths + ($insetsPx + $margins) * 1000);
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
        $boxes = [];
        foreach ($names as $i => $name) {
            if (isset($dimensions[$name])) {
                $boxes[$i] = $dimensions[$name];
            }
        }
        if ($boxes === []) {
            return [];
        }
        $auto = array_filter($boxes, static fn (self $box) => $box->outerPx === null);
        if (count($auto) > 1 && !isset($boxes[1]->outerPx) && array_any($auto, static fn (self $box) => $box->weight === null)) {
            return self::partialBounds($boxes, $names, $origin, $available, $sheet, $error, $indents);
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

        return $bounds;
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
            $edges = $box->insetsPx + ($box->beforePx ?? 0) + ($box->afterPx ?? 0);
            $required[$i] = max(0, ($box->minimumOuterPx ?? 0) * 1000, $edges * 1000 + $box->minimumThousandths);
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
            $ranges[$i] = [$required[$i] / 1000, $maximum / 1000, 0];
            if (isset($indents[$names[$i]])) {
                [$indent, $inset, $advance, $shift] = $indents[$names[$i]];
                $edges = $box->insetsPx + $before + $after;
                [$low, $high, $step] = $indent->labelWidths($minimum[0] + $inset, $advance, $shift,
                    $required[$i] - $edges * 1000, $maximum - $edges * 1000, $anchor)
                    ?? throw new InvalidArgumentException($error);
                $ranges[$i] = [$low + $edges, $high + $edges, $step];
            }
        }
        // Neighboring boxes must fit side by side with each percentage indent at a whole number of pixels.
        if (!self::shareEdge($boxes, $ranges, $available)) {
            throw new InvalidArgumentException($error);
        }

        return $bounds;
    }

    private static function shareEdge(array $boxes, array $ranges, int $available): bool
    {
        if (!isset($boxes[1])) {
            // Two boxes with automatic widths fill the edge unless their maximum widths add up to less than its length.
            $total = min($available, ($boxes[0]->maximumOuterPx ?? $available) + ($boxes[2]->maximumOuterPx ?? $available));
            [$low, $high, $step] = $ranges[2];

            return self::intersect([$ranges[0], [$total - $high, $total - $low, $step]]);
        }

        [$low, $high, $step] = $ranges[1];
        $options = [[[($available - $high) / 2, ($available - $low) / 2, $step / 2]]];
        foreach ([0, 2] as $i) {
            if (!isset($ranges[$i])) {
                continue;
            }
            [$low, $high] = $ranges[$i];
            $box = $boxes[$i];
            $next = [];
            foreach ($options as $rangesSoFar) {
                $next[] = [...$rangesSoFar, $ranges[$i]];
                if ($box->maximumOuterPx !== null && round($high, 9) >= $box->maximumOuterPx) {
                    $next[] = [...$rangesSoFar, [$box->maximumOuterPx, $available, 0]];
                }
                if (isset($boxes[2 - $i]->minimumOuterPx) && $box->minimumOuterPx !== null
                    && round($low, 9) <= $box->minimumOuterPx) {
                    $next[] = [...$rangesSoFar, [$box->minimumOuterPx, $available, 0]];
                }
            }
            $options = $next;
        }

        return array_any($options, self::intersect(...));
    }

    private static function intersect(array $ranges): bool
    {
        $lower = max(array_column($ranges, 0));
        $upper = min(array_column($ranges, 1));
        if (round($lower - $upper, 8) > 0) {
            return false;
        }
        $steps = array_column($ranges, 2);
        $step = max($steps);
        if ($step == 0) {
            return true;
        }
        $origin = $ranges[array_search($step, $steps, true)][0];
        $first = max(0, ceil(($lower - $origin - 1e-8) / $step));
        $last = min(Length::MAX_PIXELS, floor(($upper - $origin + 1e-8) / $step));
        for ($i = $first; $i <= $last; ++$i) {
            $candidate = $origin + $i * $step;
            foreach ($ranges as [$minimum, , $interval]) {
                if ($interval > 0) {
                    $offset = $candidate - $minimum;
                    if (abs($offset - round($offset / $interval) * $interval) > 1e-8) {
                        continue 2;
                    }
                }
            }

            return true;
        }

        return false;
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
        // An empty label still requires a centered middle box.
        $required = $middle === null ? $left + $right : 2 * max($left, $right) + $middle;
        if ($required > $available) {
            throw new InvalidArgumentException($error);
        }
    }

    private static function sizes(?self $first, ?self $middle, ?self $last, int $available, string $error): array
    {
        self::checkRequired($first->requiredPx ?? 0, $middle?->requiredPx, $last->requiredPx ?? 0, $available, $error);
        // A fractional box width can yield a whole-pixel indent if the ratio stays exact.
        if ($middle === null) {
            if ($first !== null && $last !== null && $first->outerPx === null && $last->outerPx === null) {
                $total = $first->weight + $last->weight;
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
        $total = $this->weight + 2 * $side->weight;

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
