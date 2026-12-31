<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use InvalidArgumentException;

final class HeightLimits
{
    private int $used = 0;
    private array $limits = [];

    public function check(array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $offset = $this->used - $rows[0]->top;
        foreach ($rows as $row) {
            // A block's width can change between layout passes, but its nesting order stays the same.
            foreach ($row->openingLimits() as $limit) {
                $this->limits[] = $offset + $limit;
            }
            foreach ($row->closingBottoms() as $bottom) {
                if ($offset + $bottom > array_pop($this->limits)) {
                    throw new InvalidArgumentException("Content exceeds the block's maximum height.");
                }
            }
            $offset += array_sum($row->extensions);
        }
        $this->used = $offset + $rows[array_key_last($rows)]->bottom;
    }
}
