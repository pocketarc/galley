<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Font;

final class CalculationParser
{
    private const string SPACE = " \t\r\n\f\v";
    private const int MAX_DEPTH = 32;

    private int $offset = 0;
    private int $remaining = 32;
    private bool $space = false;
    private bool $absolute = true;
    private ?string $signUnit = null;

    private function __construct(
        private readonly string $value,
        private readonly bool $viewport,
        private readonly ?Font $mediaFont = null,
        private readonly bool $angles = false,
    ) {}

    public static function parse(string $value, bool $viewport): LengthCalculation|LengthScale|null
    {
        $parser = new self($value, $viewport);
        $result = $parser->group(1);

        if ($parser->offset !== strlen($value) || $result instanceof CalculatedDimension) {
            return null;
        }
        // Parse the entire expression before validating an absolute calculation, including inactive rules.
        if ($parser->absolute && $result instanceof LengthCalculation) {
            $size = Length::INITIAL_FONT_SIZE;
            $result->fontPixels($size, Font::Courier, Length::normalLineHeight($size), null);
        }

        return $result;
    }

    public static function angle(string $value): ?LengthScale
    {
        $parser = new self($value, false, angles: true);
        $result = $parser->group(1);

        return $parser->offset === strlen($value) && $result instanceof CalculatedDimension ? $result->value : null;
    }

    public static function integer(string $value, ?Font $mediaFont = null): ?int
    {
        $result = $mediaFont === null ? self::parse($value, false) : self::media($value, $mediaFont);
        if (!$result instanceof LengthScale) {
            return null;
        }

        // The final result is rounded to the nearest integer. Halfway values round toward positive infinity.
        $rounded = $result->stepped('nearest', new LengthScale());

        return $rounded === null ? null : $rounded->sign * $rounded->numerator;
    }

    public static function media(string $value, Font $font): LengthCalculation|LengthScale|CalculatedDimension|null
    {
        if (str_contains($value, '%')) {
            return null;
        }
        $parser = new self($value, false, $font);
        $result = $parser->group(1);

        return $parser->offset === strlen($value) ? $result : null;
    }

    public static function mediaLength(string $value, Font $font): ?LengthScale
    {
        if (strpbrk($value, '*/(%') === false) {
            $parser = new self($value, false, $font);
            $length = $parser->product(1);
            if ($parser->offset !== strlen($value)) {
                return null;
            }
            if ($length instanceof LengthScale && $length->numerator === 0) {
                return $length;
            }
        } else {
            $length = self::media($value, $font);
        }

        return $length instanceof LengthCalculation ? self::pixels($length, $font) : null;
    }

    private static function pixels(LengthCalculation $length, Font $font): LengthScale
    {
        $size = Length::INITIAL_FONT_SIZE;

        return $length->fractions($size, $font, Length::normalLineHeight($size), null, null)->evaluate(null, 1);
    }

    private function sign(LengthCalculation|LengthScale|CalculatedDimension $argument): LengthScale
    {
        $value = match (true) {
            $argument instanceof LengthCalculation => self::pixels($argument, $this->mediaFont ?? Font::Courier),
            $argument instanceof CalculatedDimension => $argument->value,
            default => $argument,
        };

        return new LengthScale($value->numerator === 0 ? 0 : 1, 1, $value->sign);
    }

    private function group(int $depth): LengthCalculation|LengthScale|CalculatedDimension|null
    {
        if ($depth > self::MAX_DEPTH || !preg_match('/\G(min|max|clamp|calc|abs|sign|round|mod|rem)?\(/', $this->value, $match, 0, $this->offset)) {
            return null;
        }
        if ($depth === 1 && !isset($match[1])) {
            return null;
        }
        $this->offset += strlen($match[0]);
        $operator = $match[1] ?? 'calc';
        if (in_array($operator, ['calc', 'abs', 'sign'], true)) {
            $this->skipSpaces();
            if ($operator === 'sign' && $this->mediaFont === null) {
                // Each nested `sign()` resolves its own unit before its result multiplies a length in another unit.
                $outerUnit = $this->signUnit;
                $this->signUnit = '';
                $argument = $this->sum($depth);
                $this->signUnit = $outerUnit;
            } else {
                $argument = $this->sum($depth);
            }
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
                'sign' => $this->sign($argument),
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
                // CSS forbids adding a number to an angle or resolution, even when the number is zero.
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
        $unit = $length = null;
        $operator = '*';
        while (true) {
            $divide = $operator === '/';
            if (preg_match('/\G([+-]?)('.LengthScale::NUMBER.')([a-z]++|%)?/', $this->value, $match, 0, $this->offset)) {
                if (--$this->remaining < 0) {
                    return null;
                }
                $this->offset += strlen($match[0]);
                $this->skipSpaces();
                if (isset($match[3])) {
                    if ($unit !== null || $length !== null || $divide) {
                        return null;
                    }
                    $unit = $match[3];
                }
                $scale = $scale->by($match[2], $match[1] === '-', $divide);
            } else {
                $group = $this->group($depth + 1);
                if ($group === null) {
                    return null;
                }
                $this->skipSpaces();
                if ($group instanceof CalculatedDimension) {
                    if ($unit !== null || $length !== null || $divide) {
                        return null;
                    }
                    $unit = $group->unit;
                    $group = $group->value;
                }
                if ($group instanceof LengthScale) {
                    if ($divide && $group->numerator === 0) {
                        return null;
                    }
                    $scale = $divide
                        ? $scale->multiply($group->denominator, $group->numerator, $group->sign < 0)
                        : $scale->multiply($group->numerator, $group->denominator, $group->sign < 0);
                } elseif ($unit === null && $length === null && !$divide) {
                    $length = $group;
                } else {
                    return null;
                }
            }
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

        if ($unit !== null) {
            $term = Length::product($scale, $unit, $this->viewport);
            if ($term === null) {
                if ($this->angles) {
                    return CalculatedDimension::angle($scale, $unit);
                }

                return $this->mediaFont === null ? null : CalculatedDimension::resolution($scale, $unit);
            }
            $basis = $term->calculationUnit();
            if ($this->signUnit === null) {
                $this->absolute = $this->absolute && $basis === 'px';
            } else {
                if ($basis === '%' || ($this->signUnit !== '' && $this->signUnit !== $basis)) {
                    return null;
                }
                $this->signUnit = $basis;
                // For shared relative units, the unit scale is positive and cancels from the sign calculation.
                if ($basis !== 'px') {
                    $term = Length::product($scale, 'px', false);
                }
            }

            return $term === null ? null : LengthSum::single($term);
        }

        // Keep the scale separate until the percentage basis is available.
        return $length === null ? $scale : LengthSum::scaled($length, $scale);
    }

    private function skipSpaces(): bool
    {
        $start = $this->offset;
        $this->offset += strspn($this->value, self::SPACE, $start);
        $this->space = $this->offset > $start && strspn($this->value, "\v", $start) < $this->offset - $start;

        return $this->space;
    }
}
