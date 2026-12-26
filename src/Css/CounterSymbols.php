<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class CounterSymbols
{
    // CSS Counter Styles allows decimal fallback when a representation exceeds 60 code points.
    private const int LIMIT = 60;

    private function __construct(private string $system, private array $symbols, private int $first) {}

    public static function parse(string $value, array $strings): ?self
    {
        if (!preg_match('/\Asymbols\(\s*([a-z-]*)\s*/i', $value, $match) || !str_ends_with($value, ')')) {
            return null;
        }
        $system = $match[1] === '' ? 'symbolic' : strtolower($match[1]);
        $symbols = self::parseSymbols(substr($value, strlen($match[0]), -1), $strings, false);

        return $symbols === null ? null : self::create($system, $symbols);
    }

    public static function parseSymbols(string $value, array $strings, bool $identifiers = true): ?array
    {
        $symbols = [];
        $offset = 0;
        while ($offset < strlen($value)) {
            if (preg_match('/\x1f(\d+)\x1f\s*/A', $value, $token, 0, $offset) && isset($strings[$token[1]])) {
                $symbols[] = $strings[$token[1]];
            } elseif ($identifiers && preg_match('/([a-z0-9_-]++)\s*/Ai', $value, $token, 0, $offset)
                && Declarations::isCustomIdentifier($token[1])) {
                $symbols[] = $token[1];
            } else {
                return null;
            }
            $offset += strlen($token[0]);
        }

        return $symbols;
    }

    public static function create(string $system, array $symbols, int $first = 1): ?self
    {
        $minimum = match ($system) {
            'cyclic', 'fixed', 'symbolic' => 1,
            'alphabetic', 'numeric' => 2,
            default => null,
        };

        return $minimum === null || count($symbols) < $minimum ? null : new self($system, $symbols, $first);
    }

    public function matches(self $other): bool
    {
        return $this->system === $other->system && $this->symbols === $other->symbols && $this->first === $other->first;
    }

    public function format(int $number): string
    {
        $base = count($this->symbols);
        if ($this->system === 'cyclic') {
            $index = ($number % $base + $base - 1) % $base;
            $symbol = $this->symbols[$index];

            return self::fits($symbol) ? $symbol : strval($number);
        }
        if ($this->system === 'fixed') {
            if ($number < $this->first || $number >= $this->first + $base) {
                return strval($number);
            }
            $symbol = $this->symbols[$number - $this->first];

            return self::fits($symbol) ? $symbol : strval($number);
        }
        if ($this->system !== 'numeric' && $number < 1) {
            return strval($number);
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
