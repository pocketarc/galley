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
        string $error,
        ?int $minimumPx = null,
        ?int $maximumPx = null,
    ) {
        $margins = ($beforePx ?? 0) + ($afterPx ?? 0);
        if ($maximumPx !== null) {
            $maximumPx = max($minimumPx ?? 0, $maximumPx);
            // An automatically sized box's share of the row or column is never negative.
            if ($maximumPx + $insetsPx + $margins < 0) {
                $contentPx ??= $maximumPx;
            }
        }
        if ($contentPx !== null) {
            $contentPx = max($minimumPx ?? 0, min($maximumPx ?? $contentPx, $contentPx));
        }
        $limit = $contentPx ?? $maximumPx;
        if ($limit !== null && $limit * 1000 < $measuredThousandths) {
            throw new InvalidArgumentException($error);
        }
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
            $outer = max($this->minimumOuterPx ?? 0, min($this->maximumOuterPx ?? $available, $available));
            if ($outer !== $available) {
                return $this->fixed($outer, $error)->across($origin, $available, $startsAtSheetEdge, $error);
            }
            if ($this->required > $available * 1000) {
                throw new InvalidArgumentException($error);
            }

            return [$origin + ($before ?? 0), $available - ($before ?? 0) - ($after ?? 0)];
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

        return [$origin + $offset, $this->borderBoxPx];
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
            $sizes = self::applyMaximums($boxes, $available, $error);
            $changed = false;
            foreach ($boxes as $i => $box) {
                if ($box->minimumOuterPx !== null && $sizes[$i] < $box->minimumOuterPx) {
                    $boxes[$i] = $box->fixed($box->minimumOuterPx, $error);
                    $changed = true;
                }
            }
        } while ($changed);

        $offsets = [0, ($available - $sizes[1]) / 2, $available - $sizes[2]];
        $bounds = [];
        foreach ($boxes as $i => $box) {
            $bounds[$names[$i]] = $box->bounds($origin + $offsets[$i], $sizes[$i]);
        }

        return $bounds;
    }

    private static function applyMaximums(array $boxes, int $available, string $error): array
    {
        do {
            $sizes = self::sizes($boxes[0] ?? null, $boxes[1] ?? null, $boxes[2] ?? null, $available, $error);
            $changed = false;
            foreach ($boxes as $i => $box) {
                if ($box->maximumOuterPx !== null && $sizes[$i] > $box->maximumOuterPx) {
                    $boxes[$i] = $box->fixed($box->maximumOuterPx, $error);
                    $changed = true;
                }
            }
        } while ($changed);

        return $sizes;
    }

    private function fixed(int $outer, string $error): self
    {
        $content = $outer - $this->insetsPx - ($this->beforePx ?? 0) - ($this->afterPx ?? 0);

        return new self($content, $this->measuredThousandths, $this->insetsPx, $this->beforePx, $this->afterPx, $error);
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
        if ($middle === null) {
            $start = match (true) {
                $first === null => 0,
                $first->outerPx !== null => $first->outerPx,
                $last === null => $available,
                $last->outerPx !== null => $available - $last->outerPx,
                $total === 0 => $available / 2,
                default => $available * $left / $total,
            };
            $end = $last->outerPx ?? ($available - $start);
            $center = 0;
        } else {
            // An auto-sized box needs equal space on both sides to stay centered, even when only one adjacent box has a fixed size.
            $center = $middle->outerPx ?? min($middle->share($first, $available), $middle->share($last, $available));
            $start = $first->outerPx ?? ($available - $center) / 2;
            $end = $last->outerPx ?? ($available - $center) / 2;
        }

        return [$start, $center, $end];
    }

    private function share(?self $side, int $available): int|float
    {
        if ($side === null) {
            return $available;
        }
        if ($side->outerPx !== null) {
            return $available - 2 * $side->outerPx;
        }
        $total = $this->required + 2 * $side->required;

        // In WPT dimensions-010, each position occupies one third of the available space when all three labels are empty.
        return $total === 0 ? $available / 3 : $available * $this->required / $total;
    }

    private function bounds(int|float $origin, int|float $size): array
    {
        return [$origin + ($this->beforePx ?? 0), $size - ($this->beforePx ?? 0) - ($this->afterPx ?? 0)];
    }
}
