<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class CounterValue
{
    private array $values;

    public function __construct(private CounterReference $reference, array $values)
    {
        $this->values = $reference->separator === null ? [$values[array_key_last($values)]] : $values;
    }

    public function fragments(): iterable
    {
        $first = true;
        foreach ($this->values as $value) {
            if (!$first) {
                yield $this->reference->separator;
            }
            yield $this->reference->style->format($value);
            $first = false;
        }
    }
}
