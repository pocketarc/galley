<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final class MarginContext
{
    private const array EMPTY_SPAN = [false, false, false, ''];

    private ?array $head = null;
    private array $tail = self::EMPTY_SPAN;
    private string $first;
    private array $events = [];

    public function fixed(array $span): void
    {
        // Fixed text can span several cached runs.
        $this->tail[0] = $this->tail[0] || (!$this->tail[1] && $span[0]);
        $this->tail[1] = $this->tail[1] || $span[1];
        $this->tail[2] = $span[2] || (!$span[1] && $this->tail[2]);
        $this->tail[3] .= $span[3];
    }

    public function pending(string $event): void
    {
        if ($this->head === null) {
            $this->head = $this->tail;
            $this->first = $event;
        } else {
            $this->repeat(($this->tail === self::EMPTY_SPAN ? '|' : serialize($this->tail)).$event, 1);
        }
        $this->tail = self::EMPTY_SPAN;
    }

    private function repeat(string $event, int $count): void
    {
        $last = array_key_last($this->events);
        if ($last !== null && $this->events[$last][0] === $event) {
            $this->events[$last][1] += $count;
        } else {
            $this->events[] = [$event, $count];
        }
    }

    public function append(self $run): void
    {
        $this->fixed($run->head ?? $run->tail);
        if ($run->head === null) {
            return;
        }

        // The same cached run may be appended more than once.
        $this->pending($run->first);
        foreach ($run->events as [$event, $count]) {
            $this->repeat($event, $count);
        }
        $this->tail = $run->tail;
    }

    public function key(?string $language): string
    {
        $head = $this->head;
        $tail = $this->tail;
        $head[0] = $tail[2] = false;
        if (!$head[1]) {
            $head[2] = false;
        }
        if (!$tail[1]) {
            $tail[0] = false;
        }

        $hash = hash_init('sha256');
        hash_update($hash, serialize([$language, $head, $this->first, $tail]));
        foreach ($this->events as $event) {
            hash_update($hash, serialize($event));
        }

        return hash_final($hash, true);
    }
}
