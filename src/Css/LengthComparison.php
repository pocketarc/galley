<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;

final readonly class LengthComparison implements LengthCalculation
{
    private const int MAX_DEPTH = 32;

    public bool $hasPercentage;

    private function __construct(public string $operator, public array $arguments)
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
            return LengthSum::parse($value, $viewport, $percentage);
        }

        $remaining = LengthSum::MAX_TERMS;
        $offset = 0;
        $result = self::comparison($value, $viewport, $offset, 1, $remaining);
        if ($offset !== strlen($value)) {
            return null;
        }

        return $result instanceof LengthScale ? Length::multiplier($result) : $result;
    }

    private static function comparison(
        string $value, bool $viewport, int &$offset, int $depth, int &$remaining,
    ): LengthCalculation|LengthScale|null {
        if ($depth > self::MAX_DEPTH || !preg_match('/\G(min|max|clamp|calc)\(/', $value, $match, 0, $offset)) {
            return null;
        }
        $offset += strlen($match[0]);
        $operator = $match[1];
        $arguments = [];
        do {
            $offset += strspn($value, " \t\r\n\f\v", $offset);
            $size = strcspn($value, '(),', $offset);
            if (($value[$offset + $size] ?? '') === '(') {
                $length = self::comparison($value, $viewport, $offset, $depth + 1, $remaining);
            } else {
                $arg = trim(substr($value, $offset, $size));
                $offset += $size;
                $length = match (true) {
                    $operator === 'clamp' && $arg === 'none' && in_array(count($arguments), [0, 2], true) => 'none',
                    !preg_match('/[a-z%]/', $arg) => LengthSum::number($arg, $remaining),
                    default => LengthSum::expression($arg, $viewport, $remaining),
                };
            }
            if ($length === null) {
                return null;
            }
            $arguments[] = $length;
            $offset += strspn($value, " \t\r\n\f\v", $offset);
            $separator = $value[$offset] ?? '';
            ++$offset;
        } while ($separator === ',');

        if ($separator !== ')' || ($operator === 'calc' && count($arguments) !== 1)) {
            return null;
        }
        if ($operator === 'clamp') {
            if (count($arguments) !== 3) {
                return null;
            }
            if ($arguments[0] === 'none' || $arguments[2] === 'none') {
                $operator = $arguments[0] === 'none' ? 'min' : 'max';
                $arguments = array_values(array_filter($arguments, static fn ($arg) => $arg !== 'none'));
            }
        }

        if (count($arguments) === 1) {
            return $arguments[0];
        }
        if (array_any($arguments, static fn ($arg) => $arg instanceof LengthScale)) {
            return array_all($arguments, static fn ($arg) => $arg instanceof LengthScale)
                ? LengthScale::choose($operator, $arguments) : null;
        }

        return new self($operator, $arguments);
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

    public function choose(array $pixels): int
    {
        return match ($this->operator) {
            'min' => min($pixels),
            'max' => max($pixels),
            default => max($pixels[0], min($pixels[1], $pixels[2])),
        };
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
        ));
    }
}
