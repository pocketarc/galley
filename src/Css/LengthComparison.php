<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use LogicException;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;

final readonly class LengthComparison implements LengthCalculation
{
    public bool $hasPercentage;

    public function __construct(public string $operator, public array $arguments)
    {
        $this->hasPercentage = array_any($arguments, static fn (LengthCalculation $arg) => $arg->hasPercentage);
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

    public function fractions(int $size, Font $face, int $lineHeight, ?ComputedFont $root, ?Paper $viewport): ComputedFraction
    {
        $terms = array_map(
            static fn (LengthCalculation $arg) => [1, $arg->fractions($size, $face, $lineHeight, $root, $viewport)],
            $this->arguments,
        );

        return new ComputedFraction($this->operator, $terms, percentageStep: $this->arguments[1]->hasPercentage ?? false);
    }

    private function isStepped(): bool
    {
        return in_array($this->operator, ['nearest', 'up', 'down', 'to-zero', 'mod', 'rem'], true);
    }

    public function compute(ComputedFont $font, ComputedFont $root, ?Paper $viewport): ComputedLength
    {
        if ($this->isStepped()) {
            return $this->fractions($font->sizePx, $font->face, $font->lineHeightPx, $root, $viewport);
        }

        // Defer comparison evaluation until the destination box establishes whether percentages use its width or height.
        $arguments = array_map(
            static fn (LengthCalculation $arg) => $arg->compute($font, $root, $viewport),
            $this->arguments,
        );

        return new ComputedComparison($this, $arguments);
    }

    public function choose(array $pixels): int
    {
        return match ($this->operator) {
            'abs' => abs($pixels[0]),
            'min' => min($pixels),
            'max' => max($pixels),
            'clamp' => max($pixels[0], min($pixels[1], $pixels[2])),
            default => throw new LogicException($this->operator),
        };
    }

    public function fontPixels(int $size, Font $face, int $lineHeight, ?ComputedFont $root): int
    {
        if ($this->isStepped()) {
            return $this->fractions($size, $face, $lineHeight, $root, null)->pixels($size);
        }

        return $this->choose(array_map(
            static fn (LengthCalculation $arg) => $arg->fontPixels($size, $face, $lineHeight, $root),
            $this->arguments,
        ));
    }

    public function pixels(ComputedFont $font, ComputedFont $root, ?int $percentOf, ?Paper $viewport): int
    {
        if ($this->isStepped()) {
            return $this->compute($font, $root, $viewport)->pixels($percentOf);
        }

        return $this->choose(array_map(
            static fn (LengthCalculation $arg) => $arg->pixels($font, $root, $percentOf, $viewport),
            $this->arguments,
        ));
    }
}
