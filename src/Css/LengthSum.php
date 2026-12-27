<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;

final readonly class LengthSum implements LengthCalculation
{
    public bool $hasPercentage;

    private function __construct(private array $terms, private ?LengthScale $scale = null)
    {
        $this->hasPercentage = array_any($terms, static fn (array $term) => $term[1] instanceof Length
            ? $term[1]->isPercentage() && !$term[1]->isZero() : $term[1]->hasPercentage);
    }

    public static function literal(string $value, bool $viewport): ?self
    {
        $length = Length::parse($value, percentage: true, viewport: $viewport, signed: true);

        return $length === null ? null : self::single($length);
    }

    public static function single(Length $length): self
    {
        return new self([[1, $length]]);
    }

    public static function fromTerms(array $terms): LengthCalculation
    {
        return count($terms) === 1 ? $terms[0][1] : new self($terms);
    }

    public static function scaled(LengthCalculation $value, LengthScale $scale): LengthCalculation
    {
        return $scale->numerator === $scale->denominator && $scale->sign === 1 ? $value : new self([[1, $value]], $scale);
    }

    public function containsPercentage(): bool
    {
        return array_any($this->terms, static fn (array $term) => $term[1] instanceof Length
            ? $term[1]->isPercentage() : $term[1]->containsPercentage());
    }

    public function usesPageFont(): bool
    {
        return array_any($this->terms, static fn (array $term) => $term[1]->usesPageFont());
    }

    public function usesViewport(): bool
    {
        return array_any($this->terms, static fn (array $term) => $term[1]->usesViewport());
    }

    public function fractions(int $size, Font $face, int $lineHeight, ?ComputedFont $root, ?Paper $viewport): ComputedFraction
    {
        // Resolve font and viewport units before percentages. The percentage basis can change on the next sheet.
        $terms = [];
        foreach ($this->terms as [$sign, $term]) {
            $terms[] = [$sign, match (true) {
                $term instanceof LengthCalculation => $term->fractions($size, $face, $lineHeight, $root, $viewport),
                $term->isPercentage() => $term,
                default => $term->fraction($size, $face, $lineHeight, $root, $viewport),
            }];
        }

        return new ComputedFraction('sum', $terms, $this->scale);
    }

    public function compute(ComputedFont $font, ComputedFont $root, ?Paper $viewport): ComputedLength
    {
        // Resolve font and viewport lengths against the declaring element.
        // Resolve percentages against the box dimensions or the decorated text's font size.
        $fixed = 0;
        $pending = [];
        foreach ($this->terms as [$sign, $term]) {
            if ($term instanceof Length && $term->isPercentage()) {
                $pending[] = [$sign, $term];
            } elseif ($term instanceof LengthCalculation && $term->hasPercentage) {
                $pending[] = [$sign, $term->compute($font, $root, $viewport)];
            } else {
                $fixed += $sign * ($term instanceof Length
                    ? $font->pixels($term, $root, null, $viewport)
                    : $term->pixels($font, $root, null, $viewport));
            }
        }

        return $pending === []
            ? new ComputedSum(self::checked($fixed, $this->scale))
            : new ComputedSum($fixed, $pending, $this->scale);
    }

    public function pixels(ComputedFont $font, ComputedFont $root, ?int $percentOf, ?Paper $viewport): int
    {
        $total = 0;
        foreach ($this->terms as [$sign, $term]) {
            if ($term instanceof LengthCalculation) {
                $total += $sign * $term->pixels($font, $root, $percentOf, $viewport);
            } elseif ($percentOf !== null || !$term->isPercentage()) {
                $total += $sign * $font->pixels($term, $root, $percentOf, $viewport);
            }
        }

        return self::checked($total, $this->scale, $percentOf === null && $this->hasPercentage);
    }

    public function fontPixels(int $size, Font $face, int $lineHeight, ?ComputedFont $root): int
    {
        $total = 0;
        foreach ($this->terms as [$sign, $term]) {
            if ($term instanceof LengthCalculation) {
                $total += $sign * $term->fontPixels($size, $face, $lineHeight, $root);
                continue;
            }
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

        return self::checked($total, $this->scale);
    }

    public static function checked(int $total, ?LengthScale $scale, bool $intrinsic = false): int
    {
        if ($scale !== null) {
            $result = $scale->multiply(abs($total), 1, $total < 0);
            if ($result === null || $result->denominator !== 1) {
                throw new InvalidArgumentException(Length::PIXEL_ERROR);
            }
            $total = $result->sign * $result->numerator;
        }
        if ((!$intrinsic || $scale !== null) && abs($total) > Length::MAX_PIXELS) {
            throw new InvalidArgumentException('The calculation must stay between -19200 and 19200 pixels.');
        }

        return $total;
    }
}
