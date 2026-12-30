<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class CounterSymbols
{
    // CSS Counter Styles allows decimal fallback when a representation exceeds 60 code points.
    private const int LIMIT = 60;

    private function __construct(
        private string $system,
        private array $symbols,
        private int $first,
        private array $pad,
        private array $negative,
    ) {}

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

    public static function create(
        string $system,
        array $symbols,
        int $first = 1,
        array $pad = [0, ''],
        array $negative = ['-', ''],
    ): ?self {
        $minimum = match ($system) {
            'cyclic', 'fixed', 'symbolic' => 1,
            'alphabetic', 'numeric' => 2,
            default => null,
        };

        return $minimum === null || count($symbols) < $minimum ? null : new self($system, $symbols, $first, $pad, $negative);
    }

    public function matches(self $other): bool
    {
        return $this->system === $other->system && $this->symbols === $other->symbols
            && $this->first === $other->first && $this->pad === $other->pad && $this->negative === $other->negative;
    }

    public function format(int $number): string
    {
        $result = $this->initial($number);
        if ($result === null || !self::fits($result)) {
            return strval($number);
        }

        [$before, $after] = $number < 0 && $this->system === 'numeric' ? $this->negative : ['', ''];
        if (!self::fits($before) || !self::fits($after)) {
            return strval($number);
        }
        [$width, $symbol] = $this->pad;
        if ($width > 0 && $symbol !== '') {
            // CSS counts both parts of the negative sign toward the minimum length and places padding between the opening symbol and the digits.
            $copies = $width - self::length($result) - self::length($before) - self::length($after);
            if ($copies > 0) {
                if (!self::fits($symbol, $copies)) {
                    return strval($number);
                }
                $result = str_repeat($symbol, $copies).$result;
            }
        }
        $result = $before.$result.$after;

        return self::fits($result) ? $result : strval($number);
    }

    private static function length(string $value): int
    {
        // CRLF is the only pair of control characters that forms a single grapheme cluster.
        return strlen(str_replace(["\r\n", "\u{00a0}", "\u{200b}"], ' ', $value));
    }

    private function initial(int $number): ?string
    {
        $base = count($this->symbols);
        if ($this->system === 'cyclic') {
            return $this->symbols[($number % $base + $base - 1) % $base];
        }
        if ($this->system === 'fixed') {
            if ($number < $this->first || $number >= $this->first + $base) {
                return null;
            }

            return $this->symbols[$number - $this->first];
        }
        if ($this->system !== 'numeric' && $number < 1) {
            return null;
        }
        if ($this->system === 'symbolic') {
            $symbol = $this->symbols[($number - 1) % $base];
            if ($symbol === '') {
                return '';
            }
            $copies = intdiv($number - 1, $base) + 1;

            return self::fits($symbol, $copies) ? str_repeat($symbol, $copies) : null;
        }

        $result = '';
        do {
            if ($this->system === 'alphabetic') {
                --$number;
            }
            $digit = $this->symbols[abs($number % $base)];
            if (!self::fits($digit) || !self::fits($digit.$result)) {
                return null;
            }
            $result = $digit.$result;
            $number = intdiv($number, $base);
        } while ($number !== 0);

        return $result;
    }

    private static function fits(string $symbol, int $copies = 1): bool
    {
        return strlen($symbol) <= 3 * self::LIMIT
            && strlen(str_replace(["\u{00a0}", "\u{200b}"], ' ', $symbol)) <= intdiv(self::LIMIT, $copies);
    }
}
