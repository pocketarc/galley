<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Generator;

final class SectionPlan
{
    public readonly bool $hasCoverMinimum;
    public readonly bool $hasRemainingMinimum;
    public readonly bool $feasible;
    public readonly bool $overLimit;
    private int $state = 0;
    private array $steps = [];

    public function __construct(Generator $right, Generator $left)
    {
        $states = [$right->current()];
        $this->hasCoverMinimum = $states[0] !== [];
        $this->hasRemainingMinimum = array_any($states[0], static fn (int $height) => $height > 0);
        $right->next();
        $left->next();
        $paths = [];
        $reachable = [[true, true]];
        $overLimit = false;
        $id = 0;
        while ($right->valid() && $states !== []) {
            $overLimit = false;
            $next = $keys = [];
            foreach ($states as $state => $minimums) {
                $paths[$state] = [];
                foreach ([$right->current(), $left->current()] as $side => $measure) {
                    $previous = 1 - $side;
                    if (!isset($reachable[$state][$previous])) {
                        continue;
                    }
                    $result = $measure($minimums);
                    if ($result === null) {
                        $overLimit = true;
                        continue;
                    }
                    [$ends, $remaining] = $result;
                    if ($ends === []) {
                        continue;
                    }
                    $key = implode(',', $remaining);
                    $target = $keys[$key] ??= ++$id;
                    $next[$target] = $remaining;
                    foreach ($ends as $end) {
                        $reachable[$target][$end] = true;
                    }
                    $paths[$state][$previous] = [$target, $ends];
                }
                unset($reachable[$state]);
            }
            $states = $next;
            $right->next();
            $left->next();
        }

        $terminal = count($paths);
        for ($state = $terminal - 1; $state >= 0; --$state) {
            foreach ($paths[$state] as $side => [$target, $ends]) {
                if ($target >= $terminal || array_intersect($ends, array_keys($this->steps[$target] ?? [])) !== []) {
                    $this->steps[$state][$side] = $target;
                }
            }
            unset($paths[$state]);
        }
        $this->feasible = $terminal === 0 || isset($this->steps[0]);
        $this->overLimit = !$this->feasible && $overLimit;
    }

    public function endSide(): ?int
    {
        $steps = $this->steps[$this->state] ?? [];

        return count($steps) === 1 ? array_key_first($steps) : null;
    }

    public function advance(int $side): void
    {
        $this->state = $this->steps[$this->state][$side] ?? -1;
    }
}
