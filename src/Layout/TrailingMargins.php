<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use InvalidArgumentException;
use PocketArc\Galley\Html\Block;
use PocketArc\Galley\Paper;

final class TrailingMargins
{
    private int $fixed = 0;
    private array $percentages = [];

    public function add(Block $block, BlockWidth $parent): void
    {
        foreach ([$block->marginTop, $block->marginBottom] as $margin) {
            if (is_int($margin)) {
                $this->fixed = max($this->fixed, $margin);
            } else {
                // The width of each containing block can change on the next sheet.
                $this->percentages[] = [$parent, $margin];
            }
        }
    }

    public function pixels(Paper $paper): int
    {
        $margin = $this->fixed;
        foreach ($this->percentages as [$parent, $length]) {
            try {
                $margin = max($margin, $parent->childMargin($length, $paper->printableWidthPx));
            } catch (InvalidArgumentException) {
                // Percentage margins resolve to whole pixels using the parent's width on the sheet that contains
                // the row.
            }
        }

        return $margin;
    }
}
