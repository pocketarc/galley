<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use WeakMap;
use WeakReference;

final readonly class CounterSymbols
{
    // CSS Counter Styles allows decimal fallback when a representation exceeds 60 code points.
    private const int LIMIT = 60;

    private function __construct(
        private string $system,
        private array $symbols,
        private int $first = 1,
        private array $pad = [0, ''],
        private array $negative = ['-', ''],
        private array $ranges = [],
        private string $fallback = 'decimal',
        private array $affixes = [],
        private array $styles = [],
    ) {}

    public static function fromStyle(CounterStyle|self $style): self
    {
        if ($style instanceof self) {
            return $style;
        }

        static $predefined = [];

        return $predefined[$style->value] ??= match ($style) {
            CounterStyle::UpperRoman => new self('additive', CounterStyle::ROMAN, ranges: [[1, 3999]]),
            CounterStyle::LowerRoman => new self('additive', array_map(strtolower(...), CounterStyle::ROMAN), ranges: [[1, 3999]]),
            CounterStyle::UpperAlpha => new self('alphabetic', range('A', 'Z')),
            CounterStyle::LowerAlpha => new self('alphabetic', range('a', 'z')),
            CounterStyle::LeadingZero => new self('numeric', str_split('0123456789'), pad: [2, '0']),
            CounterStyle::Decimal => new self('numeric', str_split('0123456789')),
        };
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
        if ($system === 'additive') {
            $maximum = 2147483647;
            foreach ($symbols as $weight => $symbol) {
                if (!is_int($weight) || $weight < 0 || $weight > $maximum || !is_string($symbol)) {
                    return null;
                }
                $maximum = $weight - 1;
            }
        }

        return new self($system, $symbols, $first, $pad, $negative, $ranges, $fallback, $affixes);
    }

    public function matches(self $other): bool
    {
        return $this->system === $other->system && $this->symbols === $other->symbols
            && $this->first === $other->first && $this->pad === $other->pad && $this->negative === $other->negative
            && $this->ranges === $other->ranges && $this->fallback === $other->fallback;
    }

    public function formatKey(): string
    {
        static $keys = new WeakMap();

        // Each fallback name refers to the same style throughout the sheet.
        return $keys[$this] ??= hash('sha256', serialize([$this->system, $this->symbols, $this->first, $this->pad,
            $this->negative, $this->ranges, $this->fallback]), true);
    }

    public function withFallbacks(array $styles): self
    {
        if (!(CounterStyle::parse($this->fallback, $styles) instanceof self)) {
            return $this;
        }

        static $bound = new WeakMap();
        $cached = ($bound[$this] ?? null)?->get();
        if ($cached !== null && $cached->styles === $styles) {
            return $cached;
        }
        $style = new self($this->system, $this->symbols, $this->first, $this->pad, $this->negative,
            $this->ranges, $this->fallback, $this->affixes, $styles);
        $bound[$this] = WeakReference::create($style);

        return $style;
    }

    public function marker(int $number): GeneratedText
    {
        // The fallback style formats only the number, leaving the chosen style's prefix and suffix intact.
        return GeneratedText::literal($this->affixes['prefix'] ?? '', $this->format($number), $this->affixes['suffix'] ?? '. ');
    }

    public function decimalFrom(): ?int
    {
        if ($this->fallback !== 'decimal' || $this->styles !== []) {
            return null;
        }

        return match (true) {
            $this->system === 'fixed' => $this->first + count($this->symbols),
            $this->system === 'symbolic' && !in_array('', $this->symbols, true) => self::LIMIT * count($this->symbols) + 1,
            default => null,
        };
    }

    public function isConstantCycle(): bool
    {
        return count($this->symbols) === 1 && $this->period() === 1;
    }

    public function period(): ?int
    {
        if ($this->system !== 'cyclic' || $this->ranges !== []) {
            return null;
        }
        $period = count($this->symbols);
        for ($i = 1; $i <= $period; ++$i) {
            if ($this->representation($i) === null) {
                return null;
            }
        }

        return $period;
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
            $seen[$name] = true;
            $style = CounterStyle::parse($name, $this->styles) ?? CounterStyle::Decimal;
            if ($style instanceof CounterStyle) {
                return $style->format($number);
            }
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

    private static function length(string $value): int
    {
        // CRLF is the only pair of control characters that forms a single grapheme cluster.
        return strlen(str_replace(["\r\n", "\u{00a0}", "\u{00ad}", "\u{200b}"], ' ', $value));
    }

    private function initial(int $number): ?string
    {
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
        return strlen($symbol) <= 3 * self::LIMIT
            && strlen(str_replace(["\u{00a0}", "\u{00ad}", "\u{200b}"], ' ', $symbol)) <= intdiv(self::LIMIT, $copies);
    }
}
