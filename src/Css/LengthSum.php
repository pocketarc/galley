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
        $signs = $this->fontSigns();
        if ($signs === null || count($signs) !== 1) {
            return null;
        }

        return new LengthScale(abs($signs[1]), 1, $signs[1] < 0 ? -1 : 1);
    }

    public function fontSigns(): ?array
    {
        $terms = $this->linearTerms();
        if ($terms === null) {
            return null;
        }
        [$relative, $absolute] = $terms;
        $threshold = $absolute->multiply(1, 1, true);
        if ($threshold === null) {
            return null;
        }
        $first = $relative->compare($threshold);
        $last = $relative->multiply(Length::MAX_PIXELS, 1)?->compare($threshold);
        if ($last === null) {
            return null;
        }
        if ($first === $last) {
            return [1 => $first];
        }

        // A linear sum can cross zero at most once. An exact zero at a whole-pixel font size is a distinct
        // result.
        $low = 1;
        $high = Length::MAX_PIXELS;
        $next = $last;
        while ($high - $low > 1) {
            $middle = intdiv($low + $high, 2);
            $sign = $relative->multiply($middle, 1)?->compare($threshold);
            if ($sign === null) {
                return null;
            }
            if ($sign === $first) {
                $low = $middle;
            } else {
                $high = $middle;
                $next = $sign;
            }
        }

        return $next === $last ? [1 => $first, $high => $last] : [1 => $first, $high => 0, $high + 1 => $last];
    }

    private function linearTerms(): ?array
    {
        $zero = new LengthScale(0);
        $sum = [$zero, $zero];
        foreach ($this->terms as [$sign, $term]) {
            if ($term instanceof self) {
                $parts = $term->linearTerms();
                if ($parts === null) {
                    return null;
                }
            } elseif ($term instanceof Length && in_array($term->calculationUnit(), ['px', 'em'], true)) {
                $value = $term->fraction(1, Font::Courier, 1, null, null);
                $parts = $term->calculationUnit() === 'em' ? [$value, $zero] : [$zero, $value];
            } else {
                return null;
            }
            foreach ($parts as $index => $part) {
                $sum[$index] = $sum[$index]->plus($part, $sign);
                if ($sum[$index] === null) {
                    return null;
                }
            }
        }
        if ($this->scale !== null) {
            foreach ($sum as $index => $value) {
                $sum[$index] = $value->multiply($this->scale->numerator, $this->scale->denominator, $this->scale->sign < 0);
                if ($sum[$index] === null) {
                    return null;
                }
            }
        }

        return $sum;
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

    public function fractions(
        int $size, Font $face, int $lineHeight, ?ComputedFont $root, Paper|ExactViewport|null $viewport,
        bool $coefficient = false,
    ): ComputedFraction {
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
