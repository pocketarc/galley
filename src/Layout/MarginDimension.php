<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use InvalidArgumentException;
use PocketArc\Galley\Css\LengthScale;

final readonly class MarginDimension
{
    // Sizes are in thousandths of a pixel.
    private int $required;
    private ?int $borderBox;
    private ?int $outer;
    private ?int $minimumOuter;
    private ?int $maximumOuter;

    public function __construct(
        ?int $content,
        private int $measured,
        private int $insets,
        private ?int $before,
        private ?int $after,
        ?int $minimum = null,
        ?int $maximum = null,
    ) {
        if ($maximum !== null) {
            $maximum = max($minimum ?? 0, $maximum);
        }
        if ($content !== null) {
            $content = max($minimum ?? 0, min($maximum ?? $content, $content));
        }
        $margins = ($before ?? 0) + ($after ?? 0);
        $this->minimumOuter = $minimum === null || $content !== null ? null : $minimum + $insets + $margins;
        $this->maximumOuter = $maximum === null || $content !== null ? null : $maximum + $insets + $margins;
        $this->borderBox = $content === null ? null : $content + $insets;
        $this->outer = $content === null ? null : $content + $insets + $margins;
        $this->required = $this->outer ?? max(0, $measured + $insets + $margins);
    }

    public function across(int $origin, int $availablePx, bool $startsAtSheetEdge, string $error): array
    {
        $available = $availablePx * 1000;
        $before = $this->before;
        $after = $this->after;
        if ($this->borderBox === null) {
            // Margins calculated for an automatic size may no longer apply once a minimum or maximum fixes that size.
            $outer = min($this->maximumOuter ?? $available, $available);
            $outer = max($this->minimumOuter ?? $outer, $outer);
            if ($outer !== $available) {
                return $this->fixed($outer)->across($origin, $availablePx, $startsAtSheetEdge, $error);
            }
            if ($this->required > $available) {
                throw new InvalidArgumentException($error);
            }

            $size = $available - ($before ?? 0) - ($after ?? 0);

            return [$origin + ($before ?? 0) / 1000, $size / 1000, $size, 1];
        }

        // CSS Page gives the margin next to the page area precedence when both margins cannot fit.
        if ($this->outer > $available) {
            $before ??= 0;
            $after ??= 0;
        }
        $free = $available - $this->borderBox;
        $offset = match (true) {
            $before === null && $after === null => $free / 2,
            $before === null || ($after !== null && $startsAtSheetEdge) => $free - $after,
            default => $before,
        };
        if ($offset < min(0, $before ?? 0) || $free - $offset < min(0, $after ?? 0)) {
            throw new InvalidArgumentException($error);
        }

        return [$origin + $offset / 1000, $this->borderBox / 1000, $this->borderBox, 1];
    }

    public static function along(array $dimensions, array $names, int $origin, int $availablePx, string $error): array
    {
        $available = $availablePx * 1000;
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
                if ($box->minimumOuter !== null && $sizes[$i] < $box->minimumOuter * $scale) {
                    $boxes[$i] = $box->fixed($box->minimumOuter);
                    $changed = true;
                }
            }
        } while ($changed);

        $offsets = [0, ($available * $scale - $sizes[1]) / (2000 * $scale), ($available * $scale - $sizes[2]) / (1000 * $scale)];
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
                if ($box->maximumOuter !== null && $sizes[$i] > $box->maximumOuter * $scale) {
                    $boxes[$i] = $box->fixed($box->maximumOuter);
                    $changed = true;
                }
            }
        } while ($changed);

        return [$sizes, $scale];
    }

    private function fixed(int $outer): self
    {
        $content = $outer - $this->insets - ($this->before ?? 0) - ($this->after ?? 0);

        return new self($content, $this->measured, $this->insets, $this->before, $this->after);
    }

    private static function sizes(?self $first, ?self $middle, ?self $last, int $available, string $error): array
    {
        $left = $first->required ?? 0;
        $right = $last->required ?? 0;
        // An empty label still requires a centered middle box.
        $total = $middle === null ? $left + $right : 2 * max($left, $right) + $middle->required;
        if ($total > $available) {
            throw new InvalidArgumentException($error);
        }
        // A fractional box width can yield a whole-pixel indent if the ratio stays exact.
        if ($middle === null) {
            if ($first !== null && $last !== null && $first->outer === null && $last->outer === null) {
                return $total === 0 ? [[$available, 0, $available], 2]
                    : [[$available * $left, 0, $available * $right], $total];
            }
            $start = $first === null ? 0 : ($first->outer ?? $available - ($last->outer ?? 0));

            return [[$start, 0, $last->outer ?? ($available - $start)], 1];
        }

        // An auto-sized box needs equal space on both sides to stay centered, even when only one adjacent box has a fixed size.
        if ($middle->outer === null) {
            $share = LengthScale::choose('min', [$middle->share($first, $available), $middle->share($last, $available)]);
            [$center, $scale] = [$share->numerator, $share->denominator];
        } else {
            [$center, $scale] = [$middle->outer, 1];
        }
        $remaining = $available * $scale - $center;
        $scale *= 2;
        $start = $first?->outer === null ? $remaining : $first->outer * $scale;
        $end = $last?->outer === null ? $remaining : $last->outer * $scale;

        return [[$start, $center * 2, $end], $scale];
    }

    private function share(?self $side, int $available): LengthScale
    {
        if ($side === null) {
            return new LengthScale($available);
        }
        if ($side->outer !== null) {
            return new LengthScale($available - 2 * $side->outer);
        }
        $total = $this->required + 2 * $side->required;

        // In WPT dimensions-010, each position occupies one third of the available space when all three labels are empty.
        return $total === 0 ? new LengthScale($available, 3) : new LengthScale($available * $this->required, $total);
    }

    private function bounds(int|float $origin, int $size, int $scale): array
    {
        $before = $this->before ?? 0;
        $size -= ($before + ($this->after ?? 0)) * $scale;

        return [$origin + $before / 1000, $size / ($scale * 1000), $size, $scale];
    }
}
