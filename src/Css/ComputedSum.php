<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class ComputedSum implements ComputedLength
{
    public function __construct(private LengthSum $length, private int $fixed) {}

    public function keys(): iterable
    {
        yield $this->fixed;
        yield from $this->length->percentageKeys();
    }

    public function pixels(?int $basis, int $denominator = 1): int
    {
        return $basis === null ? $this->fixed : $this->length->withPercentages($this->fixed, $basis, $denominator);
    }
}
