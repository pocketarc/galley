<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class CounterExtension
{
    public function __construct(
        private string $base,
        public ?array $pad,
        public ?array $negative,
        public ?array $ranges,
        public ?string $fallback,
        public array $affixes,
    ) {}

    public static function resolve(array $styles): array
    {
        foreach (array_keys($styles) as $name) {
            if ($styles[$name] instanceof CounterSymbols) {
                continue;
            }

            $chain = [];
            while (($styles[$name] ?? null) instanceof self && !isset($chain[$name])) {
                $chain[$name] = $styles[$name];
                $name = CounterStyle::resolveName($styles[$name]->base, $styles);
            }

            // CSS breaks an extends cycle by resetting the direct base to decimal only for styles in the cycle.
            $cycle = isset($chain[$name]);
            $style = $cycle ? CounterStyle::Decimal : ($styles[$name] ?? CounterStyle::tryFrom($name));
            $base = CounterSymbols::fromStyle($style ?? CounterStyle::Decimal);
            foreach (array_reverse($chain, true) as $key => $extension) {
                $styles[$key] = $base->extend($extension);
                if ($key === $name) {
                    $cycle = false;
                }
                if (!$cycle) {
                    $base = $styles[$key];
                }
            }
        }

        return $styles;
    }
}
