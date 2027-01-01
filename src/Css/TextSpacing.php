<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
use PocketArc\Galley\Paper;

final readonly class TextSpacing
{
    private const int MAX_TERMS = 32;

    private function __construct(
        private array $terms,
        private int $fixedPx = 0,
    ) {}

    public static function normal(): self
    {
        return new self([]);
    }

    public static function parse(string $value, bool $viewport): ?self
    {
        if ($value === 'normal') {
            return self::normal();
        }
        if (!str_starts_with($value, 'calc(') || !str_ends_with($value, ')')) {
            $length = Length::parse($value, percentage: true, viewport: $viewport, signed: true);

            return $length === null ? null : new self([[1, $length]]);
        }

        $expression = trim(substr($value, 5, -1));
        // CSS comments cannot replace the whitespace required on both sides of binary `+` and `-`.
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
            // In `calc()`, a unitless zero is a number. Each spacing term must be a length or a percentage.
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
        foreach ($this->terms as [$sign, $term]) {
            if ($term->isPercentage()) {
                $percentages[] = [$sign, $term];
            } else {
                $fixed += $sign * $font->pixels($term, $root, viewport: $viewport);
            }
        }

        return $percentages === [] ? self::checked($fixed) : new self($percentages, $fixed);
    }

    public function resolvePercentage(int $size): int
    {
        $total = $this->fixedPx;
        foreach ($this->terms as [$sign, $term]) {
            $total += $sign * $term->resolve(percentOf: $size);
        }

        return self::checked($total);
    }

    private static function checked(int $total): int
    {
        if (abs($total) > Length::MAX_PIXELS) {
            throw new InvalidArgumentException('The calculated spacing must be between -19200 and 19200 pixels, inclusive.');
        }

        return $total;
    }
}
