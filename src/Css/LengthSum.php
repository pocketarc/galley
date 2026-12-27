<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;

final readonly class LengthSum implements LengthCalculation
{
    public const int MAX_TERMS = 32;

    private function __construct(
        private array $terms,
        public bool $hasPercentage,
    ) {}

    public static function components(string $value, int $limit): ?array
    {
        $tokens = [];
        $offset = 0;
        $whitespace = " \t\r\n\f\v";
        while ($offset < strlen($value)) {
            if (count($tokens) === $limit) {
                return null;
            }
            $start = $offset;
            $depth = 0;
            do {
                $offset += strcspn($value, $depth === 0 ? '()'.$whitespace : '()', $offset);
                $delimiter = $value[$offset] ?? '';
                if ($delimiter === '(') {
                    ++$depth;
                } elseif ($delimiter === ')') {
                    --$depth;
                } else {
                    break;
                }
                ++$offset;
            } while ($depth > 0);

            if ($depth !== 0 || $offset === $start) {
                return null;
            }
            $tokens[] = substr($value, $start, $offset - $start);
            $spaces = strspn($value, $whitespace, $offset);
            if ($spaces === 0 && $offset < strlen($value)) {
                return null;
            }
            $offset += $spaces;
        }

        return $tokens;
    }

    public static function parse(string $value, bool $viewport, bool $percentage = true): ?self
    {
        if (!$percentage && str_contains($value, '%')) {
            return null;
        }
        if (!str_starts_with($value, 'calc(') || !str_ends_with($value, ')')) {
            $length = Length::parse($value, percentage: true, viewport: $viewport, signed: true);

            return $length === null ? null : new self([[1, $length]], $length->isPercentage() && !$length->isZero());
        }

        $remaining = self::MAX_TERMS;

        return self::expression(substr($value, 5, -1), $viewport, $remaining);
    }

    public static function expression(string $expression, bool $viewport, int &$remaining): ?self
    {
        $groups = self::groups($expression);
        if ($groups === null) {
            return null;
        }
        $terms = [];
        $hasPercentage = false;
        foreach ($groups as [$sign, $parts]) {
            $remaining -= intdiv(count($parts) + 1, 2);
            if ($remaining < 0) {
                return null;
            }
            if (count($parts) === 1) {
                $value = trim($parts[0]);
                // In `calc()`, a unitless zero is a number and cannot be added to a length.
                if (in_array($value, ['0', '+0', '-0'], true)) {
                    return null;
                }
                $term = Length::parse($value, percentage: true, viewport: $viewport, signed: true);
            } else {
                $product = self::product($parts);
                if ($product === null || $product[1] === null) {
                    return null;
                }
                $term = Length::product($product[0], $product[1], $viewport);
            }
            if ($term === null) {
                return null;
            }
            $terms[] = [$sign, $term];
            $hasPercentage = $hasPercentage || ($term->isPercentage() && !$term->isZero());
        }

        return new self($terms, $hasPercentage);
    }

    public static function lengthOrNumber(string $value, bool $viewport, bool $percentage): self|Length|null
    {
        if (!str_starts_with($value, 'calc(') || !str_ends_with($value, ')')) {
            return null;
        }
        if (preg_match('/[a-z%]/', substr($value, 5, -1))) {
            return self::parse($value, $viewport, $percentage);
        }
        $groups = self::groups(substr($value, 5, -1));
        if ($groups === null) {
            return null;
        }
        $number = new LengthScale(0);
        foreach ($groups as [$sign, $parts]) {
            $product = self::product($parts);
            if ($product === null) {
                return null;
            }
            $number = $number->plus($product[0], $sign);
            if ($number === null) {
                return null;
            }
        }

        return Length::multiplier($number);
    }

    private static function groups(string $value): ?array
    {
        $expression = trim($value);
        // CSS requires whitespace on both sides of binary `+` and `-` operators. Comments do not satisfy that requirement.
        if (preg_match('/\S\x0b++[+-](?=\s)|(?<=\s)[+-]\x0b++\S/', $expression)) {
            return null;
        }
        $parts = preg_split('~([*/]|(?<=\s)[+-](?=\s))~', $expression, self::MAX_TERMS + 1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false || count($parts) > 2 * self::MAX_TERMS - 1) {
            return null;
        }
        $groups = [];
        $sign = 1;
        $start = 0;
        for ($i = 1; $i <= count($parts); $i += 2) {
            $operator = $parts[$i] ?? null;
            if ($operator === '*' || $operator === '/') {
                continue;
            }
            $groups[] = [$sign, array_slice($parts, $start, $i - $start)];
            $sign = $operator === '-' ? -1 : 1;
            $start = $i + 1;
        }

        return $groups;
    }

    private static function product(array $parts): ?array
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

        return [$scale, $unit];
    }

    public function containsPercentage(): bool
    {
        return $this->hasPercentage || array_any($this->terms, static fn (array $term) => $term[1]->isPercentage());
    }

    public function usesPageFont(): bool
    {
        return array_any($this->terms, static fn (array $term) => $term[1]->usesPageFont());
    }

    public function usesViewport(): bool
    {
        return array_any($this->terms, static fn (array $term) => $term[1]->usesViewport());
    }

    public function compute(ComputedFont $font, ComputedFont $root, ?Paper $viewport): ComputedLength
    {
        // Resolve font and viewport lengths against the declaring element.
        // Resolve percentages against the box dimensions or the decorated text's font size.
        return new ComputedSum($this, $this->pixels($font, $root, null, $viewport));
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

    public function fontPixels(int $size, Font $face, int $lineHeight, ?ComputedFont $root): int
    {
        $total = 0;
        foreach ($this->terms as [$sign, $term]) {
            $total += $sign * $term->resolve(
                $size,
                percentOf: $size,
                lineHeightPx: $lineHeight,
                font: $face,
                rootFont: $root?->face,
                rootFontSizePx: $root?->sizePx,
                rootLineHeightPx: $root?->lineHeightPx,
            );
        }

        return self::checked($total);
    }

    public function percentageKeys(): iterable
    {
        foreach ($this->terms as [$sign, $term]) {
            if ($term->isPercentage()) {
                yield $sign;
                yield $term->key();
            }
        }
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
