<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;

final readonly class LengthSum
{
    private const int MAX_TERMS = 32;

    private function __construct(
        public array $terms,
        public int $fixedPx = 0,
        private array $selectionTotals = [],
    ) {}

    public static function zero(): self
    {
        return new self([]);
    }

    public static function components(string $value, int $limit): ?array
    {
        $tokens = [];
        $offset = 0;
        while ($offset < strlen($value)) {
            if (count($tokens) === $limit
                || !preg_match('/\G(calc\([^()]*+\)|\S++)(?:\s++|\z)/', $value, $matches, 0, $offset)) {
                return null;
            }
            $offset += strlen($matches[0]);
            $tokens[] = $matches[1];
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

            return $length === null ? null : new self([[1, $length]]);
        }

        $groups = self::groups($value);
        if ($groups === null) {
            return null;
        }
        $terms = [];
        foreach ($groups as [$sign, $parts]) {
            if (count($parts) === 1) {
                $value = trim($parts[0]);
                // In `calc()`, a unitless zero is a number. Each term must be a length or a percentage.
                if (!preg_match('/[a-z%]\z/i', $value)) {
                    return null;
                }
                $term = Length::parse($value, percentage: true, viewport: $viewport, signed: true);
            } else {
                $product = self::product($parts);
                if ($product === null || $product[1] === null) {
                    return null;
                }
                $term = Length::fromProduct($product[0], $product[1], $viewport);
            }
            if ($term === null) {
                return null;
            }
            $terms[] = [$sign, $term];
        }

        return new self($terms);
    }

    public static function lengthOrNumber(string $value, bool $viewport, bool $percentage): self|Length|null
    {
        if (!str_starts_with($value, 'calc(') || !str_ends_with($value, ')')) {
            return null;
        }
        if (preg_match('/[a-z%]/', substr($value, 5, -1))) {
            return self::parse($value, $viewport, $percentage);
        }
        $groups = self::groups($value);
        if ($groups === null) {
            return null;
        }
        // Rounding fractions before the font size or space width is known can change the final pixel value.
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
        $expression = trim(substr($value, 5, -1));
        // CSS comments do not satisfy the whitespace required on both sides of binary `+` and `-`.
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

    public function usesPageFont(): bool
    {
        return array_any($this->terms, static fn (array $term) => $term[1]->usesPageFont());
    }

    public function usesViewport(): bool
    {
        return $this->viewportAxes() !== 0;
    }

    public function viewportAxes(): int
    {
        $axes = 0;
        if ($this->selectionTotals !== []) {
            foreach (array_keys($this->selectionTotals) as $unit) {
                $axes |= Length::unitAxes($unit);
            }

            return $axes;
        }
        foreach ($this->terms as [, $term]) {
            $axes |= $term->viewportAxes();
        }

        return $axes;
    }

    public function forBorderSelection(ComputedFont $font, ComputedFont $root): self
    {
        $totals = $this->viewportTotals();
        if ($totals === null) {
            return $this;
        }
        $terms = [];
        $fixed = $this->fixedPx;
        foreach ($this->terms as [$sign, $term]) {
            if ($term->usesViewport()) {
                $terms[] = [$sign, $term];
            } elseif (!$term->isZero()) {
                try {
                    $fixed += $sign * $font->pixels($term, $root);
                } catch (InvalidArgumentException) {
                    return $this;
                }
            }
        }
        if ($totals === []) {
            return new self([], max(0, $fixed));
        }

        return self::withinViewportRange($fixed, $totals, null, 0) ? self::zero() : new self($terms, $fixed, $totals);
    }

    private function viewportTotals(): ?array
    {
        $totals = [];
        foreach ($this->terms as [$sign, $term]) {
            $viewport = $term->viewportTerm();
            if ($viewport === null) {
                continue;
            }
            [$unit, $scale] = $viewport;
            $total = $totals[$unit] ?? new LengthScale(0);
            if ($scale === null || ($totals[$unit] = $total->plus($scale, $sign)) === null) {
                return null;
            }
        }
        if ($totals === []) {
            return null;
        }

        // 1vmin + 1vmax equals 1vw + 1vh in either orientation.
        if (isset($totals['vmin'], $totals['vmax']) && $totals['vmin'] == $totals['vmax']) {
            foreach (['vw', 'vh'] as $unit) {
                $totals[$unit] = $totals['vmin']->plus($totals[$unit] ?? new LengthScale(0), 1);
                if ($totals[$unit] === null) {
                    return null;
                }
            }
            unset($totals['vmin'], $totals['vmax']);
        }

        return array_filter($totals, static fn (LengthScale $scale) => $scale->numerator !== 0);
    }

    public function viewportFraction(Paper $paper): ?LengthScale
    {
        if ($this->selectionTotals === []) {
            return null;
        }

        return self::viewportSum($this->fixedPx, $this->selectionTotals,
            $paper->printableWidthPx, $paper->printableHeightPx);
    }

    private static function viewportSum(int $fixed, array $totals, int $width, int $height): ?LengthScale
    {
        $sum = new LengthScale(abs($fixed), 1, $fixed < 0 ? -1 : 1);
        foreach ($totals as $unit => $coefficient) {
            $pixels = $coefficient->multiply(Length::unitBasis($unit, $width, $height), 100);
            if ($pixels === null || ($sum = $sum->plus($pixels, 1)) === null) {
                return null;
            }
        }

        return $sum;
    }

    public function withinPixelLimit(int $fixed): bool
    {
        $totals = $this->viewportTotals();

        return $totals !== null && self::withinViewportRange($fixed, $totals, -Length::MAX_PIXELS, Length::MAX_PIXELS);
    }

    private static function withinViewportRange(int $fixed, array $totals, ?int $minimum, int $maximum): bool
    {
        // The sum peaks at a corner because it's linear on either side of the diagonal where width equals height.
        $limit = Paper::MAX_DIMENSION_PX;
        foreach ([[1, 1], [1, $limit], [$limit, 1], [$limit, $limit]] as [$width, $height]) {
            $sum = self::viewportSum($fixed, $totals, $width, $height);
            if ($sum === null || $sum->sign * $sum->numerator > $maximum * $sum->denominator
                || ($minimum !== null && $sum->sign * $sum->numerator < $minimum * $sum->denominator)) {
                return false;
            }
        }

        return true;
    }

    public function fontPixels(int $size, Font $face, int $lineHeight, ?ComputedFont $root): int
    {
        $total = $this->fixedPx;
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

        self::check($total);

        return $total;
    }

    public function computed(ComputedFont $font, ComputedFont $root, ?Paper $viewport = null): int|self
    {
        $fixed = $this->fixedPx;
        if ($this->selectionTotals !== [] && $viewport !== null) {
            $sum = $this->viewportFraction($viewport);
            if ($sum?->denominator === 1) {
                self::check($sum->numerator);

                return $sum->sign * $sum->numerator;
            }
        }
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
