<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final class PageCapacity
{
    public private(set) bool $unavailable = false;

    public function __construct(
        private int $sheets,
        private int $free,
        private int $next,
        private int $following,
    ) {}

    public function accepts(Row $row): bool
    {
        // A row can't span the unused space on separate sheets.
        // Break restrictions can only increase the minimum sheet count.
        $height = $row->bottom - $row->top;
        if ($this->next !== 0 && $height > max($this->free, $this->next, $this->following)) {
            return true;
        }
        while ($height > $this->free) {
            if ($this->next === 0) {
                $this->unavailable = true;
                return true;
            }
            if (--$this->sheets <= 0) {
                return false;
            }
            $this->free = $this->next;
            [$this->next, $this->following] = [$this->following, $this->next];
        }
        $this->free -= $height;

        return true;
    }
}
