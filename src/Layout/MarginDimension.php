<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use InvalidArgumentException;

final readonly class MarginDimension
{
    private int $required;
    private ?int $borderBoxPx;
    private ?int $outerPx;

    public function __construct(
        ?int $contentPx,
        int $measuredThousandths,
        int $insetsPx,
        private ?int $beforePx,
        private ?int $afterPx,
        string $error,
    ) {
        if ($contentPx !== null && $contentPx * 1000 < $measuredThousandths) {
            throw new InvalidArgumentException($error);
        }
        $margins = ($beforePx ?? 0) + ($afterPx ?? 0);
        $this->borderBoxPx = $contentPx === null ? null : $contentPx + $insetsPx;
        $this->outerPx = $contentPx === null ? null : $contentPx + $insetsPx + $margins;
        $this->required = ($contentPx === null ? $measuredThousandths : $contentPx * 1000) + ($insetsPx + $margins) * 1000;
    }

    public function across(int $origin, int $available, bool $startsAtSheetEdge, string $error): array
    {
        $before = $this->beforePx;
        $after = $this->afterPx;
        if ($this->borderBoxPx === null) {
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
        if ($offset < 0 || $offset > $free) {
            throw new InvalidArgumentException($error);
        }

        return [$origin + $offset, $this->borderBoxPx];
    }

    public static function along(array $dimensions, array $names, int $origin, int $available, string $error): array
    {
        [$a, $b, $c] = $names;
        $first = $dimensions[$a] ?? null;
        $middle = $dimensions[$b] ?? null;
        $last = $dimensions[$c] ?? null;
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

        $bounds = [];
        if ($first !== null) {
            $bounds[$a] = $first->bounds($origin, $start);
        }
        if ($middle !== null) {
            $bounds[$b] = $middle->bounds($origin + ($available - $center) / 2, $center);
        }
        if ($last !== null) {
            $bounds[$c] = $last->bounds($origin + $available - $end, $end);
        }

        return $bounds;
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
