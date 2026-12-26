<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final class ReversedCounter
{
    private int $total = 0;
    private int $lastStep = 0;
    private bool $finished = false;

    public function visit(int $step, ?int $set): void
    {
        if ($this->finished) {
            return;
        }
        // The box where counter-set ends the calculation can also supply the last nonzero step.
        if ($step !== 0) {
            $this->lastStep = $step;
        }
        $this->total += $set ?? -$step;
        $this->finished = $set !== null;
    }

    public function start(): int
    {
        return min(2147483647, max(-2147483648, $this->total - $this->lastStep));
    }
}
