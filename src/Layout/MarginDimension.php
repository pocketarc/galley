<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use InvalidArgumentException;

final readonly class MarginDimension
{
    private int $required;
    private ?int $borderBoxPx;
    private ?int $outerPx;
    private ?int $minimumOuterPx;
    private ?int $maximumOuterPx;

    public function __construct(
        ?int $contentPx,
        private int $measuredThousandths,
        private int $insetsPx,
        private ?int $beforePx,
        private ?int $afterPx,
        ?int $minimumPx = null,
        ?int $maximumPx = null,
    ) {
        if ($maximumPx !== null) {
            $maximumPx = max($minimumPx ?? 0, $maximumPx);
        }
        if ($contentPx !== null) {
            $contentPx = max($minimumPx ?? 0, min($maximumPx ?? $contentPx, $contentPx));
        }
        $margins = ($beforePx ?? 0) + ($afterPx ?? 0);
        $this->minimumOuterPx = $minimumPx === null || $contentPx !== null ? null : $minimumPx + $insetsPx + $margins;
        $this->maximumOuterPx = $maximumPx === null || $contentPx !== null ? null : $maximumPx + $insetsPx + $margins;
        $this->borderBoxPx = $contentPx === null ? null : $contentPx + $insetsPx;
        $this->outerPx = $contentPx === null ? null : $contentPx + $insetsPx + $margins;
        $this->required = $this->outerPx === null
            ? max(0, $measuredThousandths + ($insetsPx + $margins) * 1000)
            : $this->outerPx * 1000;
    }

    public function across(int $origin, int $available, bool $startsAtSheetEdge, string $error): array
    {
        $before = $this->beforePx;
        $after = $this->afterPx;
        if ($this->borderBoxPx === null) {
            // Margins calculated for an automatic size may no longer apply once a minimum or maximum fixes that size.
            $outer = min($this->maximumOuterPx ?? $available, $available);
            $outer = max($this->minimumOuterPx ?? $outer, $outer);
            if ($outer !== $available) {
                return $this->fixed($outer)->across($origin, $available, $startsAtSheetEdge, $error);
            }
            if ($this->required > $available * 1000) {
                throw new InvalidArgumentException($error);
            }

            $size = $available - ($before ?? 0) - ($after ?? 0);

            return [$origin + ($before ?? 0), $size, $size, 1];
        }

        // CSS Page gives the margin next to the page area precedence when both margins cannot fit.
        if ($this->outerPx > $available) {
            $before ??= 0;
            $after ??= 0;
        }
        $free = $available - $this->borderBoxPx;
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

    public static function along(array $dimensions, array $names, int $origin, int $available, string $error): array
    {
        $boxes = [];
        foreach ($names as $i => $name) {
            if (isset($dimensions[$name])) {
                $boxes[$i] = $dimensions[$name];
            }
        }
        if ($boxes === []) {
            return [];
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
            $bounds[$names[$i]] = $box->bounds($origin + $offsets[$i], $sizes[$i], $scale);
        }

        return $bounds;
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

    private static function sizes(?self $first, ?self $middle, ?self $last, int $available, string $error): array
    {
        $left = $first->required ?? 0;
        $right = $last->required ?? 0;
        // An empty label still requires a centered middle box.
        $total = $middle === null ? $left + $right : 2 * max($left, $right) + $middle->required;
        if ($total > $available * 1000) {
            throw new InvalidArgumentException($error);
        }
        // A fractional box width can yield a whole-pixel indent if the ratio stays exact.
        if ($middle === null) {
            if ($first !== null && $last !== null && $first->outerPx === null && $last->outerPx === null) {
                return $total === 0 ? [[$available, 0, $available], 2]
                    : [[$available * $left, 0, $available * $right], $total];
            }
            $start = $first === null ? 0 : ($first->outerPx ?? $available - ($last->outerPx ?? 0));

            return [[$start, 0, $last->outerPx ?? ($available - $start)], 1];
        }

        // An auto-sized box needs equal space on both sides to stay centered, even when only one adjacent box has a fixed size.
        if ($middle->outerPx === null) {
            [$center, $scale] = $middle->share($first, $available);
            [$other, $otherScale] = $middle->share($last, $available);
            if ($other * $scale < $center * $otherScale) {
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
        $total = $this->required + 2 * $side->required;

        // In WPT dimensions-010, each position occupies one third of the available space when all three labels are empty.
        return $total === 0 ? [$available, 3] : [$available * $this->required, $total];
    }

    private function bounds(int|float $origin, int $size, int $scale): array
    {
        $before = $this->beforePx ?? 0;
        $size -= ($before + ($this->afterPx ?? 0)) * $scale;

        return [$origin + $before, $size / $scale, $size, $scale];
    }
}
