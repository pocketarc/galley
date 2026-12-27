<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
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

    public function compute(ComputedFont $font, ComputedFont $root, ?Paper $viewport): ComputedLength
    {
        // Defer comparison evaluation until the destination box establishes whether percentages use its width or height.
        $arguments = array_map(
            static fn (LengthCalculation $arg) => $arg->compute($font, $root, $viewport),
            $this->arguments,
        );

        return new ComputedComparison($this, $arguments);
    }

    public function choose(array $pixels, bool $intrinsic = false): int
    {
        return match ($this->operator) {
            'abs' => abs($pixels[0]),
            'nearest', 'up', 'down', 'to-zero', 'mod', 'rem' => $this->stepped($pixels[0], $pixels[1], $intrinsic),
            'min' => min($pixels),
            'max' => max($pixels),
            'clamp' => max($pixels[0], min($pixels[1], $pixels[2])),
            default => throw new LogicException($this->operator),
        };
    }

    private function stepped(int $value, int $step, bool $intrinsic): int
    {
        if ($step === 0) {
            // Before the label's width is known, a percentage step can evaluate to zero. Recalculate the step when the final width is known.
            if ($intrinsic && $this->arguments[1]->hasPercentage) {
                return 0;
            }
            throw new InvalidArgumentException('The step in a CSS calculation must be nonzero.');
        }
        $input = new LengthScale(abs($value), 1, $value < 0 ? -1 : 1);
        $interval = new LengthScale(abs($step), 1, $step < 0 ? -1 : 1);
        $result = $input->stepped($this->operator, $interval) ?? throw new InvalidArgumentException(Length::PIXEL_ERROR);

        return LengthSum::checked(1, $result);
    }

    public function fontPixels(int $size, Font $face, int $lineHeight, ?ComputedFont $root): int
    {
        return $this->choose(array_map(
            static fn (LengthCalculation $arg) => $arg->fontPixels($size, $face, $lineHeight, $root),
            $this->arguments,
        ));
    }

    public function pixels(ComputedFont $font, ComputedFont $root, ?int $percentOf, ?Paper $viewport): int
    {
        return $this->choose(array_map(
            static fn (LengthCalculation $arg) => $arg->pixels($font, $root, $percentOf, $viewport),
            $this->arguments,
        ), $percentOf === null);
    }
}
