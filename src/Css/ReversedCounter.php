<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final class ReversedCounter
{
    private CounterSum $total;
    private ?CounterSum $lastStep = null;
    private bool $finished = false;

    public function __construct()
    {
        $this->total = new CounterSum();
    }

    public function visit(?CounterSum $step, ?int $set): void
    {
        if ($this->finished) {
            return;
        }
        // The last nonzero step can occur on the same box where counter-set ends the calculation.
        if ($step !== null && !$step->isZero()) {
            $this->lastStep = $step;
        }
        if ($set !== null) {
            $this->total->add($set);
            $this->finished = true;
        } elseif ($step !== null) {
            $this->total->subtract($step);
        }
    }

    public function start(): int
    {
        // Clamp only the final starting value because later increments can bring the sum back into range.
        $start = clone $this->total;
        if ($this->lastStep !== null) {
            $start->subtract($this->lastStep);
        }

        return $start->clamped();
    }
}
