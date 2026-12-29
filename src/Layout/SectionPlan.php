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
                        [$this->steps[$state], $this->failures[$state]] = $solved[$section][$name];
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
                    if (!is_array($result)) {
                        $this->failures[$state][$previous] = $result;
                        continue;
                    }
                    [$ends, $remaining] = $result;
                    if ($ends === []) {
                        $this->failures[$state][$previous] = SectionFailure::Block;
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
            if ($states === []) {
                break;
            }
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
                } else {
                    $this->failures[$state][$side] = self::preferredFailure(
                        array_intersect_key($this->failures[$target], array_flip($ends)),
                    );
                }
            }
            if (isset($names[$state])) {
                [$section, $name] = $names[$state];
                $latest[$section][$name] = [$this->steps[$state] ?? null, $this->failures[$state] ?? []];
            }
        }
        foreach ($latest as $section => $outcomes) {
            $solved[$section] = $outcomes;
        }
    }

    private static function preferredFailure(array $failures): SectionFailure|string
    {
        if (in_array(SectionFailure::PageLimit, $failures, true)) {
            return SectionFailure::PageLimit;
        }

        return array_find($failures, static fn ($failure) => is_string($failure))
            ?? $failures[array_key_first($failures)] ?? SectionFailure::Block;
    }

    public static function trials(Generator $right, Generator $left): Closure
    {
        $outcomes = $measures = $solved = [];
        $runs = self::runs($right, $left);

        return static function (array $minimums) use ($runs, &$measures, &$outcomes, &$solved): array {
            $key = implode(',', $minimums);
            if (!isset($outcomes[$key])) {
                $plan = new self(
                    self::replay($minimums, $runs, $measures, 0),
                    self::replay($minimums, $runs, $measures, 1),
                    $solved,
                );
                $outcomes[$key] = [$plan->failure(), $plan->endSide()];
            }

            return $outcomes[$key];
        };
    }

    private static function runs(Generator $right, Generator $left): Generator
    {
        // Cover trials need only the ending side, but the final layout needs every forced break.
        $pending = null;
        $right->next();
        $left->next();
        while ($right->valid()) {
            $rightSection = $right->current();
            $leftSection = $left->current();
            if (!$rightSection instanceof SectionSpan || !$leftSection instanceof SectionSpan) {
                if ($pending !== null) {
                    yield $pending;
                    $pending = null;
                }
                yield [$rightSection, $leftSection];
            } elseif ($pending === null) {
                $pending = [$rightSection, $leftSection];
            } else {
                $fromRight = $pending[0]->followedBy($rightSection, $leftSection);
                $fromLeft = $pending[1]->followedBy($rightSection, $leftSection);
                if ($fromRight === null || $fromLeft === null) {
                    yield $pending;
                    $pending = [$rightSection, $leftSection];
                } else {
                    $pending = [$fromRight, $fromLeft];
                }
            }
            $right->next();
            $left->next();
        }
        if ($pending !== null) {
            yield $pending;
        }
    }

    private static function replay(array $minimums, Generator $source, array &$measures, int $side): Generator
    {
        yield $minimums;
        for ($index = 0; ; ++$index) {
            if (!isset($measures[$index])) {
                if ($index > 0) {
                    $source->next();
                }
                if (!$source->valid()) {
                    return;
                }
                $measures[] = $source->current();
            }
            yield $measures[$index][$side];
        }
    }

    public function failure(): SectionFailure|string|null
    {
        return isset($this->steps[$this->state]) || !isset($this->failures[$this->state])
            ? null
            : self::preferredFailure($this->failures[$this->state]);
    }

    public function failureForEnd(int $side): SectionFailure|string|null
    {
        return $this->failures[$this->state][$side] ?? null;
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
