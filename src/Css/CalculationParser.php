<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
use PocketArc\Galley\Font;

final class CalculationParser
{
    private const string SPACE = " \t\r\n\f\v";
    private const int MAX_DEPTH = 32;
    private const int MAX_TERMS = 32;
    private const string FUNCTIONS = 'min|max|clamp|calc|abs|sign|round|mod|rem';

    private int $offset = 0;
    private int $remaining = self::MAX_TERMS;
    private bool $space = false;
    private ?array $fontSigns = null;

    private function __construct(
        private readonly string $value,
        private readonly bool $viewport,
        private readonly ?MediaValues $media = null,
        private readonly bool $independentPercentages = false,
    ) {}

    public static function parse(string $value, bool $viewport, bool $fractional = false): LengthCalculation|LengthScale|null
    {
        $parser = new self($value, $viewport);
        $result = $parser->group(1);

        if ($parser->offset !== strlen($value) || $result instanceof CalculatedDimension) {
            return null;
        }
        // Check absolute lengths after the full calculation, including inactive rules. Relative units may cancel before this check.
        if ($result instanceof LengthCalculation && $result->calculationUnit() === 'px') {
            if ($fractional) {
                self::pixels($result, Font::Courier);
            } else {
                $size = Length::INITIAL_FONT_SIZE;
                $result->fontPixels($size, Font::Courier, Length::normalLineHeight($size), null);
            }
        }

        return $result;
    }

    public static function percentage(string $value, int &$offset): ?LengthScale
    {
        $end = $offset;
        $result = self::colorComponent($value, $end);
        if (!$result instanceof CalculatedDimension || $result->unit !== '%') {
            return null;
        }
        $offset = $end;

        return $result->value;
    }

    public static function colorComponent(string $value, int &$offset): LengthScale|CalculatedDimension|null
    {
        $parser = new self($value, false, independentPercentages: true);
        $parser->offset = $offset;
        try {
            $result = $parser->group(1);
        } catch (InvalidArgumentException) {
            return null;
        }
        if (!$result instanceof LengthScale && !$result instanceof CalculatedDimension) {
            return null;
        }
        $parser->skipSpaces();
        $offset = $parser->offset;

        return $result;
    }

    public static function colorSigns(string $value): ?array
    {
        $parser = new self($value, false, independentPercentages: true);
        $parser->fontSigns = [];
        $pattern = '/(?:'.self::FUNCTIONS.')\(/';
        while (preg_match($pattern, $value, $match, PREG_OFFSET_CAPTURE, $parser->offset)) {
            $start = $match[0][1];
            $end = Tokenizer::functionEnd($value, $start + strlen($match[0][0]) - 1);
            if ($end === null) {
                return null;
            }
            if (str_contains(substr($value, $start, $end - $start), 'sign(')) {
                $parser->offset = $start;
                $parser->remaining = self::MAX_TERMS;
                if ($parser->group(1) === null || $parser->offset !== $end) {
                    return null;
                }
            }
            $parser->offset = $end;
        }

        return $parser->fontSigns;
    }

    public static function angle(string $value): ?LengthScale
    {
        $parser = new self($value, false);
        $result = $parser->group(1);

        return $parser->offset === strlen($value) && $result instanceof CalculatedDimension
            && in_array($result->unit, ['deg', 'rad'], true) ? $result->value : null;
    }

    public static function integer(string $value, ?MediaValues $media = null): ?int
    {
        $result = $media === null ? self::parse($value, false) : self::media($value, $media);
        if (!$result instanceof LengthScale) {
            return null;
        }

        // The final result is rounded to the nearest integer. Halfway values round toward positive infinity.
        $rounded = $result->stepped('nearest', new LengthScale());

        return $rounded === null ? null : $rounded->sign * $rounded->numerator;
    }

    public static function media(string $value, MediaValues $media): LengthCalculation|LengthScale|CalculatedDimension|null
    {
        if (str_contains($value, '%')) {
            return null;
        }
        $parser = new self($value, true, $media);
        $result = $parser->group(1);

        if ($parser->offset !== strlen($value) || ($result instanceof CalculatedDimension && $result->unit !== 'dpi')) {
            return null;
        }

        return $result;
    }

    public static function mediaLength(string $value, MediaValues $media): ?LengthScale
    {
        $length = self::physicalLength($value, $media);

        return $length === null ? null : self::pixels($length, $media->font);
    }

    public static function physicalLength(string $value, ?MediaValues $media = null, bool $viewport = false): ?LengthCalculation
    {
        if (strpbrk($value, '*/(%') === false) {
            $parser = new self($value, $viewport || $media !== null, $media);
            $length = $parser->product(1);
            if ($parser->offset !== strlen($value)) {
                return null;
            }
            if ($length instanceof LengthScale && $length->numerator === 0) {
                $length = $parser->dimension($length, 'px');
            }
        } elseif (str_contains($value, '%')) {
            return null;
        } else {
            $length = $media === null ? self::parse($value, $viewport, fractional: true) : self::media($value, $media);
        }

        return $length instanceof LengthCalculation ? $length : null;
    }

    private static function pixels(LengthCalculation $length, Font $font): LengthScale
    {
        $size = Length::INITIAL_FONT_SIZE;

        return $length->fractions($size, $font, Length::normalLineHeight($size), null, null)->evaluate(null, 1);
    }

    private function resolve(LengthCalculation|CalculatedDimension|null $argument): ?CalculatedDimension
    {
        if (!$argument instanceof LengthCalculation) {
            return $argument;
        }
        // Resolve media-query lengths against the initial font before comparing their pixel values.
        if ($this->media !== null) {
            return new CalculatedDimension(self::pixels($argument, $this->media->font), 'px');
        }
        $unit = $argument->calculationUnit();
        if ($unit === null || $unit === '%') {
            return null;
        }

        // A shared relative unit cancels in a ratio.
        $value = $argument->fractions(1, Font::Courier, 1, null, null, coefficient: $unit !== 'px');

        return new CalculatedDimension($value->evaluate(null, 1), $unit);
    }

    private function sign(LengthCalculation|LengthScale|CalculatedDimension $argument, int $start): ?LengthScale
    {
        if ($this->independentPercentages && $argument instanceof LengthSum && $argument->calculationUnit() === null) {
            if ($this->fontSigns === null) {
                return $argument->constantSign();
            }
            $signs = $argument->fontSigns();
            if ($signs === null) {
                return null;
            }
            if (count($signs) > 1) {
                if (count($this->fontSigns) >= self::MAX_TERMS) {
                    return null;
                }
                $this->fontSigns[$start] = [$this->offset, $signs];
            }

            return new LengthScale(abs($signs[1]), 1, $signs[1] < 0 ? -1 : 1);
        }
        $value = $argument instanceof LengthScale ? $argument : $this->resolve($argument)?->value;

        return $value === null ? null : new LengthScale($value->numerator === 0 ? 0 : 1, 1, $value->sign);
    }

    private function group(int $depth): LengthCalculation|LengthScale|CalculatedDimension|null
    {
        if ($depth > self::MAX_DEPTH || !preg_match('/\G('.self::FUNCTIONS.')?\(/', $this->value, $match, 0, $this->offset)) {
            return null;
        }
        if ($depth === 1 && !isset($match[1])) {
            return null;
        }
        $start = $this->offset;
        $this->offset += strlen($match[0]);
        $operator = $match[1] ?? 'calc';
        if (in_array($operator, ['calc', 'abs', 'sign'], true)) {
            $this->skipSpaces();
            $argument = $this->sum($depth);
            if ($argument === null || ($this->value[$this->offset] ?? '') !== ')') {
                return null;
            }
            ++$this->offset;

            return match ($operator) {
                'abs' => match (true) {
                    $argument instanceof CalculatedDimension => new CalculatedDimension($argument->value->absolute(), $argument->unit),
                    $argument instanceof LengthScale => $argument->absolute(),
                    default => new LengthComparison('abs', [$argument]),
                },
                'sign' => $this->sign($argument, $start),
                default => $argument,
            };
        }

        $stepped = in_array($operator, ['round', 'mod', 'rem'], true);
        if ($operator === 'round') {
            $this->skipSpaces();
            $strategy = 'nearest';
            if (preg_match('/\G(nearest|up|down|to-zero)\s*,/', $this->value, $match, 0, $this->offset)) {
                $strategy = $match[1];
                $this->offset += strlen($match[0]);
            }
        }

        $arguments = [];
        do {
            $this->skipSpaces();
            if ($operator === 'clamp' && count($arguments) !== 1 && substr($this->value, $this->offset, 4) === 'none') {
                $this->offset += 4;
                $this->skipSpaces();
                $arguments[] = 'none';
            } else {
                $argument = $this->sum($depth);
                if ($argument === null) {
                    return null;
                }
                $arguments[] = $argument;
            }
            $separator = $this->value[$this->offset] ?? '';
            ++$this->offset;
        } while ($separator === ',' && ($operator !== 'clamp' || count($arguments) < 3));

        if ($separator !== ')') {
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

        if (array_any($arguments, static fn ($arg) => $arg instanceof CalculatedDimension)) {
            return CalculatedDimension::combine($strategy ?? $operator, $arguments);
        }

        if ($stepped) {
            if ($operator === 'round' && count($arguments) === 1 && $arguments[0] instanceof LengthScale) {
                $arguments[] = new LengthScale();
            }
            if (count($arguments) !== 2) {
                return null;
            }
            [$value, $step] = $arguments;
            if ($value instanceof LengthScale) {
                return $step instanceof LengthScale ? $value->stepped($strategy ?? $operator, $step) : null;
            }

            return $step instanceof LengthCalculation ? new LengthComparison($strategy ?? $operator, $arguments) : null;
        }

        if (count($arguments) === 1) {
            return $arguments[0];
        }
        if (array_any($arguments, static fn ($arg) => $arg instanceof LengthScale)) {
            return array_all($arguments, static fn ($arg) => $arg instanceof LengthScale)
                ? LengthScale::choose($operator, $arguments) : null;
        }

        return new LengthComparison($operator, $arguments);
    }

    private function sum(int $depth): LengthCalculation|LengthScale|CalculatedDimension|null
    {
        $terms = [];
        $number = null;
        $unit = null;
        $sign = 1;
        while (true) {
            $product = $this->product($depth);
            if ($product === null) {
                return null;
            }
            if (!$product instanceof LengthCalculation) {
                // CSS rejects adding a unitless number to a dimension, including zero.
                $nextUnit = $product instanceof CalculatedDimension ? $product->unit : null;
                if ($terms !== [] || ($number !== null && $unit !== $nextUnit)) {
                    return null;
                }
                $unit = $nextUnit;
                $amount = $product instanceof CalculatedDimension ? $product->value : $product;
                $number = ($number ?? new LengthScale(0))->plus($amount, $sign);
                if ($number === null) {
                    return null;
                }
            } elseif ($number === null) {
                $terms[] = [$sign, $product];
            } else {
                return null;
            }
            $operator = $this->value[$this->offset] ?? '';
            if ($operator !== '+' && $operator !== '-') {
                break;
            }
            // CSS requires whitespace on both sides of binary `+` and `-` operators. Comments do not satisfy that requirement.
            $sign = $operator === '-' ? -1 : 1;
            ++$this->offset;
            if (!$this->space || !$this->skipSpaces()) {
                return null;
            }
        }

        if ($number === null) {
            return LengthSum::fromTerms($terms);
        }

        return $unit === null ? $number : new CalculatedDimension($number, $unit);
    }

    private function product(int $depth): LengthCalculation|LengthScale|CalculatedDimension|null
    {
        $scale = new LengthScale();
        $unit = null;
        $operator = '*';
        while (true) {
            $divide = $operator === '/';
            if (preg_match('/\G([+-]?)('.LengthScale::NUMBER.')([a-z]++|%)?/', $this->value, $match, 0, $this->offset)) {
                if (--$this->remaining < 0) {
                    return null;
                }
                $this->offset += strlen($match[0]);
                $factor = (new LengthScale())->by($match[2], $match[1] === '-', false);
                $next = $match[3] ?? null;
            } else {
                $group = $this->group($depth + 1);
                if ($group === null) {
                    return null;
                }
                [$factor, $next] = match (true) {
                    $group instanceof LengthScale => [$group, null],
                    $group instanceof CalculatedDimension => [$group->value, $group->unit],
                    default => [new LengthScale(), $group],
                };
            }
            if ($factor === null) {
                return null;
            }
            $this->skipSpaces();

            // Retain the unit with the product until division cancels it or a length is required.
            if ($divide && $next !== null) {
                if ($unit === null) {
                    return null;
                }
                $top = $this->resolve($this->dimension($scale, $unit));
                $bottom = $this->resolve($this->dimension($factor, $next));
                if ($top === null || $bottom === null || $top->unit !== $bottom->unit) {
                    return null;
                }
                $scale = $top->value;
                $factor = $bottom->value;
                $unit = null;
            } elseif ($next !== null) {
                if ($unit !== null) {
                    return null;
                }
                $unit = $next;
            }
            if ($divide && $factor->numerator === 0) {
                return null;
            }
            $scale = $divide
                ? $scale->multiply($factor->denominator, $factor->numerator, $factor->sign < 0)
                : $scale->multiply($factor->numerator, $factor->denominator, $factor->sign < 0);
            if ($scale === null) {
                return null;
            }
            $operator = $this->value[$this->offset] ?? '';
            if ($operator !== '*' && $operator !== '/') {
                break;
            }
            ++$this->offset;
            $this->skipSpaces();
        }

        return $unit === null ? $scale : $this->dimension($scale, $unit);
    }

    private function dimension(LengthScale $scale, string|LengthCalculation $unit): LengthCalculation|CalculatedDimension|null
    {
        if ($unit instanceof LengthCalculation) {
            return LengthSum::scaled($unit, $scale);
        }
        // A color percentage has no length basis. Keep the percent unit during arithmetic. A unitless result
        // cannot be used as a color share.
        if ($this->independentPercentages && $unit === '%') {
            return new CalculatedDimension($scale, '%');
        }
        $length = Length::product($scale, $unit, $this->viewport);
        if ($this->media !== null && $length?->usesViewport()) {
            $length = $this->media->viewportLength($scale, $length->calculationUnit());

            return $length === null ? null : LengthSum::single($length);
        }

        return $length === null ? CalculatedDimension::from($scale, $unit) : LengthSum::single($length);
    }

    private function skipSpaces(): bool
    {
        $start = $this->offset;
        $this->offset += strspn($this->value, self::SPACE, $start);
        $this->space = $this->offset > $start && strspn($this->value, "\v", $start) < $this->offset - $start;

        return $this->space;
    }
}
