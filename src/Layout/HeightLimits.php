<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use InvalidArgumentException;
use WeakMap;

final class HeightLimits
{
    public const string FIXED = "The content exceeds the block's fixed height.";
    public const string MAXIMUM = "Content exceeds the block's maximum height.";

    private int $used = 0;
    private array $limits = [];
    private readonly WeakMap $rows;

    public function __construct()
    {
        $this->rows = new WeakMap();
    }

    public function open(Row $row, int $bottom): void
    {
        $this->rows[$row] ??= [];
        $this->rows[$row]['starts'][] = $bottom;
    }

    public function close(Row $row, int $bottom): void
    {
        $this->rows[$row] ??= [];
        $this->rows[$row]['ends'][] = [$bottom, array_key_last($row->minimumEnds)];
    }

    public function checkOpeningRows(array $rows): void
    {
        $this->check($rows);
        if ($this->limits !== [] && $this->used > min($this->limits)) {
            throw new InvalidArgumentException(self::MAXIMUM);
        }
    }

    public function check(array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $offset = $this->used - $rows[0]->top;
        foreach ($rows as $row) {
            $events = $this->rows[$row] ?? [];
            // A block's width can change between layout passes, but its nesting order stays the same.
            foreach (array_reverse($events['starts'] ?? []) as $limit) {
                $this->limits[] = $offset + $limit;
            }
            foreach ($events['ends'] ?? [] as [$bottom, $minimum]) {
                $bottom += $row->restoredHeight($minimum);
                if ($offset + $bottom > array_pop($this->limits)) {
                    throw new InvalidArgumentException(self::MAXIMUM);
                }
            }
            $offset += array_sum($row->extensions);
        }
        $this->used = $offset + $rows[array_key_last($rows)]->bottom;
    }
}
