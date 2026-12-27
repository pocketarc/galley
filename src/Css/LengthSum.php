<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;

final readonly class LengthSum extends LengthCalculation
{
    private function __construct(private array $terms, private ?LengthScale $scale = null)
    {
        parent::__construct(array_any($terms, static fn (array $term) => $term[1] instanceof Length
            ? $term[1]->isPercentage() && !$term[1]->isZero() : $term[1]->hasPercentage));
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

    public function calculationUnit(): ?string
    {
        return self::commonUnit(array_column($this->terms, 1));
    }

    public function constantSign(): ?LengthScale
    {
        // For a linear sum of em and absolute lengths, the sign is constant when both ends of the supported
        // font size range have matching signs. The sign can change between the endpoints if a comparison or
        // rounding step occurs.
        $small = $this->atFontSize(1);
        $large = $this->atFontSize(Length::MAX_PIXELS);
        if ($small === null || $large === null) {
            return null;
        }
        $zero = new LengthScale(0);
        $sign = $small->compare($zero);

        return $sign === $large->compare($zero) ? new LengthScale(abs($sign), 1, $sign < 0 ? -1 : 1) : null;
    }

    private function atFontSize(int $size): ?LengthScale
    {
        $sum = new LengthScale(0);
        foreach ($this->terms as [$sign, $term]) {
            $value = match (true) {
                $term instanceof self => $term->atFontSize($size),
                $term instanceof Length && in_array($term->calculationUnit(), ['px', 'em'], true)
                    => $term->fraction($size, Font::Courier, 1, null, null),
                default => null,
            };
            if ($value === null || ($sum = $sum->plus($value, $sign)) === null) {
                return null;
            }
        }

        return $this->scale === null ? $sum
            : $sum->multiply($this->scale->numerator, $this->scale->denominator, $this->scale->sign < 0);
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

    public function fractions(int $size, Font $face, int $lineHeight, ?ComputedFont $root, ?Paper $viewport, bool $coefficient = false): ComputedFraction
    {
        // Resolve font and viewport units before percentages. The percentage basis can change on the next sheet.
        $terms = [];
        foreach ($this->terms as [$sign, $term]) {
            $terms[] = [$sign, match (true) {
                $term instanceof LengthCalculation => $term->fractions($size, $face, $lineHeight, $root, $viewport, $coefficient),
                $coefficient => $term->fractionOf(1, 1),
                $term->isPercentage() => $term,
                default => $term->fraction($size, $face, $lineHeight, $root, $viewport),
            }];
        }

        return new ComputedFraction('sum', $terms, $this->scale, percentageSum: $this->hasPercentage);
    }
}
