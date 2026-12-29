<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\WinAnsi;

final readonly class CounterValue
{
    private array $values;

    public function __construct(private CounterReference $reference, array $values)
    {
        $this->values = $reference->separator === null ? [$values[array_key_last($values)]] : $values;
    }

    public function printedFragments(bool &$unprintablePage): iterable
    {
        if (!$this->reference->isPageCounter() || !$this->reference->style instanceof CounterSymbols) {
            return $this->fragments();
        }

        // A custom counter style can use different symbols for the estimated and final page numbers.
        $number = $this->values[0];
        $label = $this->reference->style->format($number);
        if (preg_match(WinAnsi::UNSUPPORTED_TEXT, WinAnsi::compose($label)) !== 0) {
            $unprintablePage = true;

            return [strval($number)];
        }

        return [$label];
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
