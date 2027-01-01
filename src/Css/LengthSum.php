<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
use PocketArc\Galley\Paper;

final readonly class LengthSum
{
    private const int MAX_TERMS = 32;

    private function __construct(
        public array $terms,
        public int $fixedPx = 0,
    ) {}

    public static function zero(): self
    {
        return new self([]);
    }

    public static function parse(string $value, bool $viewport): ?self
    {
        if (!str_starts_with($value, 'calc(') || !str_ends_with($value, ')')) {
            $length = Length::parse($value, percentage: true, viewport: $viewport, signed: true);

            return $length === null ? null : new self([[1, $length]]);
        }

        $expression = trim(substr($value, 5, -1));
        // CSS comments do not satisfy the whitespace required on both sides of binary `+` and `-`.
        if (preg_match('/\S\x0b++[+-](?=\s)|(?<=\s)[+-]\x0b++\S/', $expression)) {
            return null;
        }
        $parts = preg_split('~([*/]|(?<=\s)[+-](?=\s))~', $expression, self::MAX_TERMS + 1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false || count($parts) > 2 * self::MAX_TERMS - 1) {
            return null;
        }
        $terms = [];
        $sign = 1;
        $start = 0;
        for ($i = 1; $i <= count($parts); $i += 2) {
            $operator = $parts[$i] ?? null;
            if ($operator === '*' || $operator === '/') {
                continue;
            }
            $value = trim($parts[$start]);
            if ($i === $start + 1) {
                // In `calc()`, a unitless zero is a number. Each term must be a length or a percentage.
                if (!preg_match('/[a-z%]\z/i', $value)) {
                    return null;
                }
                $term = Length::parse($value, percentage: true, viewport: $viewport, signed: true);
            } else {
                $term = self::product(array_slice($parts, $start, $i - $start), $viewport);
            }
            if ($term === null) {
                return null;
            }
            $terms[] = [$sign, $term];
            $sign = $operator === '-' ? -1 : 1;
            $start = $i + 1;
        }

        return new self($terms);
    }

    private static function product(array $parts, bool $viewport): ?Length
    {
        $unit = null;
        $scale = new LengthScale();
        for ($i = 0; $i < count($parts); $i += 2) {
            $divide = ($parts[$i - 1] ?? '*') === '/';
            if (!preg_match('/\A([+-]?)(\d++|\d*+\.\d++)([a-z]++|%)?\z/', trim($parts[$i]), $matches)) {
                return null;
            }
            if (isset($matches[3])) {
                if ($unit !== null || $divide) {
                    return null;
                }
                $unit = $matches[3];
            }
            $scale = $scale->by($matches[2], $matches[1] === '-', $divide);
            if ($scale === null) {
                return null;
            }
        }

        return $unit === null ? null : Length::fromProduct($scale, $unit, $viewport);
    }

    public function computed(ComputedFont $font, ComputedFont $root, ?Paper $viewport = null): int|self
    {
        $fixed = $this->fixedPx;
        $percentages = [];
        foreach ($this->terms as $entry) {
            [$sign, $term] = $entry;
            if ($term->isZero()) {
                continue;
            }
            if ($term->isPercentage()) {
                $percentages[] = $entry;
            } else {
                $fixed += $sign * $font->pixels($term, $root, viewport: $viewport);
            }
        }

        if ($percentages !== []) {
            return count($percentages) === count($this->terms) ? $this : new self($percentages, $fixed);
        }
        self::check($fixed);

        return $fixed;
    }

    public function resolvePercentage(int $size): int
    {
        $total = $this->fixedPx;
        foreach ($this->terms as [$sign, $term]) {
            $total += $sign * $term->resolve(percentOf: $size);
        }

        self::check($total);

        return $total;
    }

    public function percentageOf(int|float $numerator, int $denominator): int|float
    {
        $total = $this->fixedPx;
        foreach ($this->terms as [$sign, $term]) {
            $total += $sign * $term->percentageOf($numerator, $denominator);
        }
        self::check($total);

        return $total;
    }

    private static function check(int|float $total): void
    {
        if (abs($total) > Length::MAX_PIXELS) {
            throw new InvalidArgumentException('The calculated length must be between -19200 and 19200 pixels, inclusive.');
        }
    }
}
