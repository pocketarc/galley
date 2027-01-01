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
        if (preg_match('/\S\x0b++\S/', $expression)) {
            return null;
        }
        $parts = preg_split('/\s++/', $expression, 2 * self::MAX_TERMS);
        if ($parts === false || count($parts) % 2 === 0) {
            return null;
        }
        $terms = [];
        foreach ($parts as $index => $part) {
            if ($index % 2 === 1) {
                if ($part !== '+' && $part !== '-') {
                    return null;
                }
                continue;
            }
            // In `calc()`, a unitless zero is a number. Each term must be a length or a percentage.
            if (!preg_match('/[a-z%]\z/i', $part)) {
                return null;
            }
            $term = Length::parse($part, percentage: true, viewport: $viewport, signed: true);
            if ($term === null) {
                return null;
            }
            $terms[] = [($parts[$index - 1] ?? '+') === '-' ? -1 : 1, $term];
        }

        return new self($terms);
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
