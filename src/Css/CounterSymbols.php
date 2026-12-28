<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\WinAnsi;

final readonly class CounterSymbols
{
    // CSS Counter Styles allows decimal fallback when a representation exceeds 60 code points.
    private const int LIMIT = 60;

    private function __construct(
        private string|ComplexCounterStyle $system,
        private array $symbols,
        private int $first = 1,
        private array $pad = [0, ''],
        private array $negative = ['-', ''],
        private array $ranges = [],
        private string $fallback = 'decimal',
        private array $affixes = [],
        private array $styles = [],
    ) {}

    public static function predefined(string $name): self
    {
        return match (CounterStyle::parse($name)) {
            CounterStyle::UpperRoman => new self('additive', CounterStyle::ROMAN, ranges: [[1, 3999]]),
            CounterStyle::LowerRoman => new self('additive', array_map(strtolower(...), CounterStyle::ROMAN), ranges: [[1, 3999]]),
            CounterStyle::UpperAlpha => new self('alphabetic', range('A', 'Z')),
            CounterStyle::LowerAlpha => new self('alphabetic', range('a', 'z')),
            CounterStyle::LeadingZero => new self('numeric', str_split('0123456789'), pad: [2, '0']),
            default => new self('numeric', str_split('0123456789')),
        };
    }

    public static function complex(ComplexCounterStyle $style): self
    {
        return new self($style, [], negative: [$style->negative(), ''], fallback: $style->fallback());
    }

    public function extend(CounterExtension $rule): self
    {
        return new self($this->system, $this->symbols, $this->first,
            $rule->pad ?? $this->pad, $rule->negative ?? $this->negative,
            $rule->ranges ?? $this->ranges, $rule->fallback ?? $this->fallback,
            $rule->affixes + $this->affixes);
    }

    public static function parse(string $value, array $strings): ?self
    {
        if (!preg_match('/\Asymbols\(\s*([a-z-]*)\s*/i', $value, $match) || !str_ends_with($value, ')')) {
            return null;
        }
        $system = $match[1] === '' ? 'symbolic' : strtolower($match[1]);
        $symbols = self::parseSymbols(substr($value, strlen($match[0]), -1), $strings, false);

        return $symbols === null || $system === 'additive' ? null : self::create($system, $symbols, affixes: ['suffix' => ' ']);
    }

    public static function parseSymbols(string $value, array $strings, bool $identifiers = true): ?array
    {
        $symbols = [];
        $offset = 0;
        while ($offset < strlen($value)) {
            if (preg_match('/\x1f(\d+)\x1f\s*/A', $value, $token, 0, $offset) && isset($strings[$token[1]])) {
                $symbols[] = $strings[$token[1]];
            } elseif ($identifiers && preg_match(Tokenizer::ESCAPABLE_IDENTIFIER_TOKEN, $value, $token, 0, $offset)) {
                $symbol = Declarations::customIdentifier($token[1], $strings);
                if ($symbol === null || preg_match(WinAnsi::UNSUPPORTED_TEXT, WinAnsi::compose($symbol)) !== 0) {
                    return null;
                }
                $symbols[] = $symbol;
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
        array $ranges = [],
        string $fallback = 'decimal',
        array $affixes = [],
    ): ?self {
        $minimum = match ($system) {
            'cyclic', 'fixed', 'symbolic', 'additive' => 1,
            'alphabetic', 'numeric' => 2,
            default => null,
        };

        if ($minimum === null || count($symbols) < $minimum) {
            return null;
        }

        return new self($system, $symbols, $first, $pad, $negative, $ranges, $fallback, $affixes);
    }

    public function matches(self $other): bool
    {
        return $this->system === $other->system && $this->symbols === $other->symbols
            && $this->first === $other->first && $this->pad === $other->pad && $this->negative === $other->negative
            && $this->ranges === $other->ranges && $this->fallback === $other->fallback;
    }

    public function withFallbacks(array $styles): self
    {
        if (!isset($styles[$this->fallback])) {
            return $this;
        }

        return new self($this->system, $this->symbols, $this->first, $this->pad, $this->negative,
            $this->ranges, $this->fallback, $this->affixes, $styles);
    }

    public function marker(int $number): string
    {
        // CSS list markers keep the chosen style's prefix and suffix even when a fallback style formats the number.
        return ($this->affixes['prefix'] ?? '').$this->format($number).($this->affixes['suffix'] ?? '. ');
    }

    public function format(int $number): string
    {
        $style = $this;
        $seen = [];
        while (true) {
            $label = $style->representation($number);
            if ($label !== null) {
                return $label;
            }
            $name = $style->fallback;
            // Styles can fall back to each other across different ranges. A cycle occurs only when a lookup revisits a style for the same value.
            if (isset($seen[$name])) {
                return strval($number);
            }
            if (!isset($this->styles[$name])) {
                return (CounterStyle::parse($name) ?? CounterStyle::Decimal)->format($number);
            }
            $seen[$name] = true;
            $style = $this->styles[$name];
        }
    }

    private function representation(int $number): ?string
    {
        if ($this->ranges !== [] && !array_any($this->ranges, static fn (array $range) =>
            $number >= $range[0] && $number <= $range[1])) {
            return null;
        }
        $result = $this->initial($number);
        if ($result === null || !self::fits($result)) {
            return null;
        }

        [$before, $after] = $number < 0 && $this->system !== 'fixed' && $this->system !== 'cyclic'
            ? $this->negative : ['', ''];
        if (!self::fits($before) || !self::fits($after)) {
            return null;
        }
        [$width, $symbol] = $this->pad;
        if ($width > 0 && $symbol !== '') {
            // CSS counts both parts of the negative sign toward the minimum length and places padding between the opening symbol and the digits.
            $copies = $width - self::length($result) - self::length($before) - self::length($after);
            if ($copies > 0) {
                if (!self::fits($symbol, $copies)) {
                    return null;
                }
                $result = str_repeat($symbol, $copies).$result;
            }
        }
        $result = $before.$result.$after;

        return self::fits($result) ? $result : null;
    }

    private static function length(string $value, bool $graphemes = true): int
    {
        $length = preg_match_all($graphemes ? '/\X/u' : '/./us', $value);

        return $length === false ? self::LIMIT + 1 : $length;
    }

    private function initial(int $number): ?string
    {
        if ($this->system instanceof ComplexCounterStyle) {
            return $this->system->initial($number);
        }
        if ($this->system === 'additive') {
            return $this->additive($number);
        }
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
        if ($this->system !== 'numeric' && ($number === 0 || ($number < 0 && $this->ranges === []))) {
            return null;
        }
        if ($this->system === 'symbolic') {
            $index = $number < 0 ? -($number + 1) : $number - 1;
            $symbol = $this->symbols[$index % $base];
            if ($symbol === '') {
                return '';
            }
            $repeats = intdiv($index, $base);
            if ($repeats >= self::LIMIT) {
                return null;
            }
            $copies = $repeats + 1;

            return self::fits($symbol, $copies) ? str_repeat($symbol, $copies) : null;
        }

        $result = '';
        do {
            if ($this->system === 'alphabetic') {
                $number += $number < 0 ? 1 : -1;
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

    private function additive(int $number): ?string
    {
        if ($number === 0) {
            return $this->symbols[0] ?? null;
        }
        if ($number < 0 && $this->ranges === []) {
            return null;
        }

        // CSS additive counters use a greedy algorithm without backtracking.
        $result = '';
        foreach ($this->symbols as $weight => $symbol) {
            if ($weight === 0) {
                break;
            }
            $count = intdiv($number, $weight);
            if ($count === 0) {
                continue;
            }
            if ($symbol !== '') {
                if ($count > self::LIMIT || $count < -self::LIMIT || !self::fits($symbol, abs($count))) {
                    return null;
                }
                $result .= str_repeat($symbol, abs($count));
                if (!self::fits($result)) {
                    return null;
                }
            }
            $number %= $weight;
            if ($number === 0) {
                return $result;
            }
        }

        return null;
    }

    private static function fits(string $symbol, int $copies = 1): bool
    {
        return strlen($symbol) <= 4 * self::LIMIT
            && self::length($symbol, graphemes: false) <= intdiv(self::LIMIT, $copies);
    }
}
