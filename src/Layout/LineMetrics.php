<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use InvalidArgumentException;

final class LineMetrics
{
    private int $above;
    private int $below;
    private array $subtrees = [];

    public function __construct(InlineBox $base)
    {
        $this->above = $base->above;
        $this->below = $base->below;
    }

    public function include(InlineBox $box): void
    {
        while ($box->subtree !== null) {
            $group = $box->subtree;
            $id = spl_object_id($group);
            if (isset($this->subtrees[$id])) {
                [$edge, $above, $below] = $this->subtrees[$id];
                $this->subtrees[$id] = [$edge, max($above, $box->above), max($below, $box->below)];

                return;
            }
            $this->subtrees[$id] = [$group->edge, $box->above, $box->below];
            if ($group->parent === null) {
                return;
            }
            // Include the parent bounds because a child can be the only part of its parent on a line, even
            // when the child is positioned independently.
            $box = $group->parent;
        }

        $this->above = max($this->above, $box->above);
        $this->below = max($this->below, $box->below);
    }

    private function shifts(): array
    {
        $height = $this->above + $this->below;
        $edge = null;
        foreach ($this->subtrees as [$alignment, $above, $below]) {
            if ($above + $below > $height) {
                $height = $above + $below;
                $edge = $alignment;
            } elseif ($above + $below === $height && $edge !== $alignment) {
                $edge = null;
            }
        }

        // When several positions have the same minimum height, CSS specifies only that minimum height. Galley
        // splits the remaining space between the edges for centered spans and ties between different edges.
        $extra = $height - $this->above - $this->below;
        $before = match ($edge) {
            'top' => 0,
            'bottom' => $extra,
            default => intdiv($extra, 2),
        };
        $this->above += $before;
        $this->below += $extra - $before;

        $shifts = [];
        foreach ($this->subtrees as $id => [$alignment, $above, $below]) {
            $top = $this->above - $above;
            $bottom = $below - $this->below;
            $shifts[$id] = match ($alignment) {
                'top' => $top,
                'bottom' => $bottom,
                'center' => ($top + $bottom) / 2,
                default => throw new InvalidArgumentException($alignment),
            };
        }

        return $shifts;
    }

    public function place(array $boxes, array $decorations): array
    {
        foreach ($boxes as $box) {
            $this->include($box);
        }
        $shifts = $this->subtrees === [] ? [] : $this->shifts();
        $rises = [];
        $previous = 0;
        foreach ($boxes as $at => $box) {
            $rise = $box->rise;
            if ($box->subtree !== null) {
                $rise += $shifts[spl_object_id($box->subtree)];
            }
            if ($rise !== $previous) {
                $rises[$at] = $previous = $rise;
            }
        }
        if ($shifts !== []) {
            foreach ($decorations as $at => $active) {
                foreach ($active as $depth => $paint) {
                    $decorations[$at][$depth] = $paint->onLine($shifts);
                }
            }
        }

        return [$this->above, $this->below, $rises, $decorations];
    }
}
