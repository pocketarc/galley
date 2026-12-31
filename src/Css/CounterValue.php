<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class CounterValue
{
    public function __construct(private CounterReference $reference, private array $values) {}

    public function fragments(): iterable
    {
        return $this->reference->fragments($this->values);
    }
}
