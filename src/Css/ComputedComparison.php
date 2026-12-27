<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class ComputedComparison implements ComputedLength
{
    public function __construct(private LengthComparison $comparison, private array $arguments) {}

    public function keys(): iterable
    {
        yield $this->comparison->operator;
        foreach ($this->arguments as $argument) {
            yield from $argument->keys();
            yield ',';
        }
        yield ')';
    }

    public function pixels(int $basis): int
    {
        return $this->comparison->choose(array_map(static fn (ComputedLength $arg) => $arg->pixels($basis), $this->arguments));
    }
}
