<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class CounterSymbols
{
    // CSS Counter Styles allows decimal fallback when a representation exceeds 60 code points.
    private const int LIMIT = 60;

    private function __construct(private string $system, private array $symbols) {}

    public static function parse(string $value, array $strings): ?self
    {
        if (!preg_match('/\Asymbols\(\s*([a-z-]*)\s*/i', $value, $match) || !str_ends_with($value, ')')) {
            return null;
        }
        $system = $match[1] === '' ? 'symbolic' : strtolower($match[1]);
        if (!in_array($system, ['cyclic', 'fixed', 'symbolic', 'numeric', 'alphabetic'], true)) {
            return null;
        }
        $offset = strlen($match[0]);
        $symbols = [];
        while (preg_match('/\x1f(\d+)\x1f\s*/A', $value, $token, 0, $offset)) {
            if (!isset($strings[$token[1]])) {
                return null;
            }
            $symbols[] = $strings[$token[1]];
            $offset += strlen($token[0]);
        }
        $minimum = $system === 'alphabetic' || $system === 'numeric' ? 2 : 1;

        return $offset === strlen($value) - 1 && count($symbols) >= $minimum ? new self($system, $symbols) : null;
    }

    public function matches(self $other): bool
    {
        return $this->system === $other->system && $this->symbols === $other->symbols;
    }

    public function format(int $number): string
    {
        $base = count($this->symbols);
        if ($this->system === 'cyclic') {
            $index = ($number % $base + $base - 1) % $base;
            $symbol = $this->symbols[$index];

            return self::fits($symbol) ? $symbol : strval($number);
        }
        if ($this->system !== 'numeric' && $number < 1) {
            return strval($number);
        }
        if ($this->system === 'fixed') {
            $symbol = $this->symbols[$number - 1] ?? null;

            return $symbol !== null && self::fits($symbol) ? $symbol : strval($number);
        }
        if ($this->system === 'symbolic') {
            $symbol = $this->symbols[($number - 1) % $base];
            if ($symbol === '') {
                return '';
            }
            $copies = intdiv($number - 1, $base) + 1;

            return self::fits($symbol, $copies) ? str_repeat($symbol, $copies) : strval($number);
        }

        $result = '';
        $value = $number;
        do {
            if ($this->system === 'alphabetic') {
                --$value;
            }
            $digit = $this->symbols[abs($value % $base)];
            if (!self::fits($digit) || !self::fits($digit.$result)) {
                return strval($number);
            }
            $result = $digit.$result;
            $value = intdiv($value, $base);
        } while ($value !== 0);
        if ($number < 0) {
            $result = '-'.$result;
        }

        return self::fits($result) ? $result : strval($number);
    }

    private static function fits(string $symbol, int $copies = 1): bool
    {
        return strlen($symbol) <= 3 * self::LIMIT
            && strlen(str_replace(["\u{00a0}", "\u{200b}"], ' ', $symbol)) <= intdiv(self::LIMIT, $copies);
    }
}
