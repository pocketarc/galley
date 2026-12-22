<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Closure;
use Generator;

final class SectionPlan
{
    public readonly bool $hasCoverMinimum;
    private int $state = 0;
    private array $steps = [];
    private array $failures = [];

    public function __construct(Generator $right, Generator $left, ?array &$solved = null)
    {
        $states = [$right->current()];
        $this->hasCoverMinimum = $states[0] !== [];
        $right->next();
        $left->next();
        $paths = $names = $latest = [];
        $reachable = [[true, true]];
        $id = 0;
        for ($section = 0; $right->valid() && $states !== []; ++$section) {
            $next = $keys = [];
            foreach ($states as $state => $minimums) {
                if ($solved !== null) {
                    $name = implode(',', [...array_keys($reachable[$state]), '', ...$minimums]);
                    if (isset($solved[$section][$name])) {
                        $outcome = $solved[$section][$name];
                        if ($outcome instanceof SectionFailure) {
                            $this->failures[$state] = $outcome;
                        } else {
                            $this->steps[$state] = $outcome;
                        }
                        continue;
                    }
                    $names[$state] = [$section, $name];
                }
                $paths[$state] = [];
                foreach ([$right->current(), $left->current()] as $side => $measure) {
                    $previous = 1 - $side;
                    if (!isset($reachable[$state][$previous])) {
                        continue;
                    }
                    $result = $measure($minimums);
                    if ($result instanceof SectionFailure) {
                        $this->rememberFailure($state, $result);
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
                if ($paths[$state] !== []) {
                    unset($this->failures[$state]);
                }
                unset($reachable[$state]);
            }
            $states = $next;
            $right->next();
            $left->next();
        }

        foreach (array_keys($states) as $state) {
            $this->steps[$state] = [-1, -1];
        }
        while ($paths !== []) {
            $state = array_key_last($paths);
            foreach (array_pop($paths) as $side => [$target, $ends]) {
                if (array_intersect($ends, array_keys($this->steps[$target] ?? [])) !== []) {
                    $this->steps[$state][$side] = $target;
                } elseif (isset($this->failures[$target])) {
                    $this->rememberFailure($state, $this->failures[$target]);
                }
            }
            if (isset($this->steps[$state])) {
                unset($this->failures[$state]);
            } else {
                $this->failures[$state] ??= SectionFailure::Block;
            }
            if (isset($names[$state])) {
                [$section, $name] = $names[$state];
                $latest[$section][$name] = $this->steps[$state] ?? $this->failures[$state];
            }
        }
        foreach ($latest as $section => $outcomes) {
            $solved[$section] = $outcomes;
        }
    }

    private function rememberFailure(int $state, SectionFailure $error): void
    {
        if ($error === SectionFailure::PageLimit || !isset($this->failures[$state])) {
            $this->failures[$state] = $error;
        }
    }

    public static function trials(Generator $right, Generator $left): Closure
    {
        $outcomes = $rightSections = $leftSections = $solved = [];

        return static function (array $minimums) use (
            $right, $left, &$rightSections, &$leftSections, &$outcomes, &$solved,
        ): array {
            $key = implode(',', $minimums);
            if (!isset($outcomes[$key])) {
                $plan = new self(
                    self::replay($minimums, $right, $rightSections),
                    self::replay($minimums, $left, $leftSections),
                    $solved,
                );
                $outcomes[$key] = [$plan->failure(), $plan->endSide()];
            }

            return $outcomes[$key];
        };
    }

    private static function replay(array $minimums, Generator $source, array &$measures): Generator
    {
        yield $minimums;
        yield from $measures;
        while ($source->valid()) {
            $source->next();
            if ($source->valid()) {
                $measures[] = $source->current();
                yield $source->current();
            }
        }
    }

    public function failure(): ?SectionFailure
    {
        return $this->failures[$this->state] ?? null;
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
