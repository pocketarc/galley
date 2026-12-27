<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
use PocketArc\Galley\Paper;

final readonly class LengthSum
{
    private const int MAX_TERMS = 32;

    private function __construct(
        private array $terms,
        public bool $hasPercentage,
    ) {}

    public static function parse(string $value, bool $viewport): ?self
    {
        if (!str_starts_with($value, 'calc(') || !str_ends_with($value, ')')) {
            $length = Length::parse($value, percentage: true, viewport: $viewport, signed: true);

            return $length === null ? null : new self([[1, $length]], $length->isPercentage() && !$length->isZero());
        }

        $expression = trim(substr($value, 5, -1));
        // CSS requires whitespace on both sides of binary `+` and `-` operators. Comments do not satisfy that requirement.
        if (preg_match('/\S\x0b++[+-](?=\s)|(?<=\s)[+-]\x0b++\S/', $expression)) {
            return null;
        }
        $parts = preg_split('~([*/]|(?<=\s)[+-](?=\s))~', $expression, self::MAX_TERMS + 1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false || count($parts) > 2 * self::MAX_TERMS - 1) {
            return null;
        }
        $terms = [];
        $hasPercentage = false;
        $sign = 1;
        $start = 0;
        for ($i = 1; $i <= count($parts); $i += 2) {
            $operator = $parts[$i] ?? null;
            if ($operator === '*' || $operator === '/') {
                continue;
            }
            $value = trim($parts[$start]);
            if ($i === $start + 1) {
                // In `calc()`, a unitless zero is a number and cannot be added to a length.
                if (in_array($value, ['0', '+0', '-0'], true)) {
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
            $hasPercentage = $hasPercentage || ($term->isPercentage() && !$term->isZero());
            $sign = $operator === '-' ? -1 : 1;
            $start = $i + 1;
        }

        return new self($terms, $hasPercentage);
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

        return $unit === null ? null : Length::product($scale, $unit, $viewport);
    }

    public function pixels(ComputedFont $font, ComputedFont $root, ?int $percentOf, ?Paper $viewport): int
    {
        $total = 0;
        foreach ($this->terms as [$sign, $term]) {
            if ($percentOf !== null || !$term->isPercentage()) {
                $total += $sign * $font->pixels($term, $root, $percentOf, $viewport);
            }
        }

        return $percentOf === null && $this->hasPercentage ? $total : self::checked($total);
    }

    public function withPercentages(int $fixed, int $numerator, int $denominator): int
    {
        foreach ($this->terms as [$sign, $term]) {
            if ($term->isPercentage()) {
                $fixed += $sign * $term->percentageOf($numerator, $denominator);
            }
        }

        return self::checked($fixed);
    }

    private static function checked(int $total): int
    {
        if (abs($total) > Length::MAX_PIXELS) {
            throw new InvalidArgumentException('The calculation must stay between -19200 and 19200 pixels.');
        }

        return $total;
    }
}
