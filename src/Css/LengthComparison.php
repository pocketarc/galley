<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;

final readonly class LengthComparison extends LengthCalculation
{
    public function __construct(public string $operator, public array $arguments)
    {
        parent::__construct(array_any($arguments, static fn (LengthCalculation $arg) => $arg->hasPercentage));
    }

    public static function parse(string $value, bool $viewport, bool $percentage = true): ?LengthCalculation
    {
        $result = self::lengthOrNumber($value, $viewport, $percentage);

        return $result instanceof LengthCalculation ? $result : null;
    }

    public static function lengthOrNumber(string $value, bool $viewport, bool $percentage): LengthCalculation|Length|null
    {
        if (!$percentage && str_contains($value, '%')) {
            return null;
        }
        if (!str_contains($value, '(')) {
            return LengthSum::literal($value, $viewport);
        }

        $result = CalculationParser::parse($value, $viewport);

        return $result instanceof LengthScale ? Length::multiplier($result) : $result;
    }

    public function calculationUnit(): ?string
    {
        return self::commonUnit($this->arguments);
    }

    public function containsPercentage(): bool
    {
        return array_any($this->arguments, static fn (LengthCalculation $arg) => $arg->containsPercentage());
    }

    public function usesPageFont(): bool
    {
        return array_any($this->arguments, static fn (LengthCalculation $arg) => $arg->usesPageFont());
    }

    public function usesViewport(): bool
    {
        return array_any($this->arguments, static fn (LengthCalculation $arg) => $arg->usesViewport());
    }

    public function fractions(
        int $size, Font $face, int $lineHeight, ?ComputedFont $root, Paper|ExactViewport|null $viewport,
        bool $coefficient = false,
    ): ComputedFraction {
        $terms = array_map(
            static fn (LengthCalculation $arg) => [1, $arg->fractions($size, $face, $lineHeight, $root, $viewport, $coefficient)],
            $this->arguments,
        );

        return new ComputedFraction($this->operator, $terms, percentageStep: $this->arguments[1]->hasPercentage ?? false);
    }
}
