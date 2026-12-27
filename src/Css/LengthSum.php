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
        if (preg_match('/\S\x0b++\S/', $expression)) {
            return null;
        }
        $parts = preg_split('/\s++/', $expression, 2 * self::MAX_TERMS);
        if ($parts === false || count($parts) % 2 === 0) {
            return null;
        }
        $terms = [];
        $hasPercentage = false;
        foreach ($parts as $index => $part) {
            if ($index % 2 === 1) {
                if ($part !== '+' && $part !== '-') {
                    return null;
                }
                continue;
            }
            // In `calc()`, a unitless zero is a number and cannot be added to a length.
            if (in_array($part, ['0', '+0', '-0'], true)) {
                return null;
            }
            $term = Length::parse($part, percentage: true, viewport: $viewport, signed: true);
            if ($term === null) {
                return null;
            }
            $terms[] = [($parts[$index - 1] ?? '+') === '-' ? -1 : 1, $term];
            $hasPercentage = $hasPercentage || ($term->isPercentage() && !$term->isZero());
        }

        return new self($terms, $hasPercentage);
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
