<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final class MarginContext
{
    private const array EMPTY_SPAN = [false, false, false, ''];

    private const int MODULUS = 2147483647;
    private const array BASES = [257, 263, 269, 271, 277, 281, 283, 293];

    private ?array $head = null;
    private array $tail = self::EMPTY_SPAN;
    private string $first;
    private array $powers = [1, 1, 1, 1, 1, 1, 1, 1];
    private array $events = [0, 0, 0, 0, 0, 0, 0, 0];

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
            $entry = ($this->tail === self::EMPTY_SPAN ? '|' : serialize($this->tail)).$event;
            $this->combine(self::BASES, array_values(unpack('N*', hash('sha256', $entry, true))));
        }
        $this->tail = self::EMPTY_SPAN;
    }

    private function combine(array $powers, array $events): void
    {
        // The cache key must stay the same across different ways of splitting a run.
        foreach ($powers as $i => $power) {
            $this->events[$i] = ($this->events[$i] * $power + $events[$i]) % self::MODULUS;
            $this->powers[$i] = $this->powers[$i] * $power % self::MODULUS;
        }
    }

    public function append(self $run): void
    {
        $this->fixed($run->head ?? $run->tail);
        if ($run->head === null) {
            return;
        }

        $this->pending($run->first);
        $this->combine($run->powers, $run->events);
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

        return hash('sha256', serialize([$language, $head, $this->first, $tail, $this->powers, $this->events]), true);
    }
}
