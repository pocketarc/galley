<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final class PageCapacity
{
    public function __construct(
        private int $sheets,
        private int $free,
        private int $next,
        private int $following,
    ) {}

    public function add(Row $row): SectionFailure|string|null
    {
        // A row can't span the unused space on separate sheets.
        // Break restrictions can only increase the minimum sheet count.
        $required = $row->requiredBottom() - $row->top;
        if ($this->next !== 0 && $required > max($this->free, $this->next, $this->following)) {
            return SectionFailure::Block;
        }
        while ($required > $this->free) {
            if ($this->next === 0) {
                return SectionFailure::Width;
            }
            if (--$this->sheets <= 0) {
                return SectionFailure::PageLimit;
            }
            $this->free = $this->next;
            [$this->next, $this->following] = [$this->following, $this->next];
        }
        $this->free -= $row->bottom - $row->top;

        return $this->next !== 0 && $this->following !== 0 ? $row->error : null;
    }
}
