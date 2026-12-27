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
        public bool $hasPercentage,
        private ?ComputedFont $source = null,
    ) {}

    public static function normal(): self
    {
        return new self([], false);
    }

    public static function parse(string $value, bool $viewport): ?self
    {
        if ($value === 'normal') {
            return self::normal();
        }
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

    public function declaredOn(ComputedFont $font): self
    {
        return new self($this->terms, $this->hasPercentage, $font);
    }

    public function pixels(ComputedFont $root, int $size, ?Paper $viewport): int
    {
        $font = $this->source ?? $root;
        $total = 0;
        foreach ($this->terms as [$sign, $term]) {
            $total += $sign * $font->pixels($term, $root, $size, $viewport);
        }
        if (abs($total) > Length::MAX_PIXELS) {
            throw new InvalidArgumentException('The spacing calculation result must be between -19200 and 19200 pixels.');
        }

        return $total;
    }
}
