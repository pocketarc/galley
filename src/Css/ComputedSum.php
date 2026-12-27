<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class ComputedSum implements ComputedLength
{
    public function __construct(
        private int $fixed,
        private array $pending = [],
        private ?LengthScale $scale = null,
    ) {}

    public function keys(): iterable
    {
        yield 'sum';
        yield $this->fixed;
        if ($this->scale !== null) {
            yield '*';
            yield $this->scale->numerator * $this->scale->sign;
            yield $this->scale->denominator;
        }
        foreach ($this->pending as [$sign, $term]) {
            yield $sign;
            if ($term instanceof Length) {
                yield $term->key();
            } else {
                yield from $term->keys();
            }
        }
        yield ')';
    }

    public function pixels(?int $basis, int $denominator = 1): int
    {
        $total = $this->fixed;
        foreach ($this->pending as [$sign, $term]) {
            if ($term instanceof Length) {
                if ($basis !== null) {
                    $total += $sign * $term->percentageOf($basis, $denominator);
                }
            } else {
                $total += $sign * $term->pixels($basis, $denominator);
            }
        }

        return LengthSum::checked($total, $this->scale, $basis === null);
    }
}
