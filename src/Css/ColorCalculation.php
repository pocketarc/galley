<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class ColorCalculation
{
    private function __construct(public LengthScale $value, public bool $percent) {}

    public static function split(string $model, string $arguments): ?array
    {
        if (str_contains($arguments, "\0")) {
            return null;
        }
        $arguments = str_replace("\f", ' ', $arguments);
        // Nested calculations may contain commas or slashes. Separators outside a calculation divide the
        // channels.
        $channels = self::parts($arguments, ',', 4);
        if ($channels === null) {
            return null;
        }
        $legacy = count($channels) > 1;
        if ($legacy) {
            if ($model !== 'rgb' && $model !== 'hsl') {
                return null;
            }
            $alpha = count($channels) === 4 ? array_pop($channels) : null;
        } else {
            $parts = self::parts($arguments, '/', 2);
            if ($parts === null) {
                return null;
            }
            $channels = Tokenizer::components($parts[0], 3);
            $alpha = $parts[1] ?? null;
        }
        if ($channels === null || count($channels) !== 3) {
            return null;
        }
        foreach ($channels as $index => $channel) {
            if (str_contains($channel, '(')) {
                $channels[$index] = match (true) {
                    $model === 'rgb' => self::parse($channel),
                    $index === 0 && ($model === 'hsl' || $model === 'hwb'),
                    $index === 2 && ($model === 'lch' || $model === 'oklch') => self::hue($channel),
                    default => self::parse($channel,
                        bounded: $index === 0 && !in_array($model, Color::PREDEFINED, true)),
                };
                if ($channels[$index] === null) {
                    return null;
                }
            }
        }
        if ($alpha !== null && str_contains($alpha, '(')) {
            $alpha = self::parse($alpha);
            if ($alpha === null) {
                return null;
            }
        }

        return [$channels, $legacy, $alpha];
    }

    private static function parts(string $arguments, string $separator, int $limit): ?array
    {
        $parts = [];
        foreach (Tokenizer::splitList($arguments, $separator) as $part) {
            if (count($parts) === $limit || $part === '') {
                return null;
            }
            $parts[] = $part;
        }

        return $parts;
    }

    private static function hue(string $expression): LengthScale|string|null
    {
        $offset = 0;
        $result = CalculationParser::colorComponent($expression, $offset);
        if ($result === null) {
            $limit = self::nonfinite($expression);

            return $limit !== null && !$limit->percent ? '0' : null;
        }
        if ($offset !== strlen($expression)) {
            return null;
        }
        if ($result instanceof CalculatedDimension) {
            $angle = $result->value;
            if ($result->unit === 'rad') {
                return sprintf('%.17h', $angle->sign * $angle->numerator / $angle->denominator).'rad';
            }
            if ($result->unit !== 'deg') {
                return null;
            }
        } else {
            $angle = $result;
        }

        // Reduce angles in whole degrees before multiplying by 360 to prevent denominator overflow below one
        // turn.
        $turns = intdiv(intdiv($angle->numerator, $angle->denominator), 360);
        $remainder = $angle->numerator - $turns * 360 * $angle->denominator;

        return new LengthScale($remainder, $angle->denominator, $angle->sign);
    }

    private static function parse(string $expression, bool $bounded = true): ?self
    {
        $offset = 0;
        $result = CalculationParser::colorComponent($expression, $offset);
        if ($result === null) {
            return self::nonfinite($expression, $bounded);
        }
        if ($offset !== strlen($expression)) {
            return null;
        }
        if ($result instanceof LengthScale) {
            return new self($result, false);
        }

        return $result->unit === '%' ? new self($result->value, true) : null;
    }

    private static function nonfinite(string $expression, bool $bounded = true): ?self
    {
        // Galley maps infinite hues to zero degrees. In RGB and alpha channels, positive infinity maps to the
        // channel maximum. Negative infinity and NaN map to zero.
        if (preg_match('/\Acalc\(\s*(infinity|-infinity|nan)\s*\)\z/', $expression, $match)) {
            if (!$bounded && $match[1] !== 'nan') {
                return null;
            }

            return new self(new LengthScale($match[1] === 'infinity' ? 255 : 0), false);
        }
        $quotient = '/\Acalc\(\s*([+-]?)('.LengthScale::NUMBER.')(%?)\s*\/\s*[+-]?('.LengthScale::NUMBER.')\s*\)\z/';
        if (preg_match($quotient, $expression, $match)) {
            $denominator = (new LengthScale())->by($match[4], false, false);
            $numerator = (new LengthScale())->by($match[2], $match[1] === '-', false);
            if ($denominator?->numerator === 0 && $numerator !== null && ($bounded || $numerator->numerator === 0)) {
                $positive = $numerator->numerator > 0 && $numerator->sign > 0;

                return new self(new LengthScale($positive ? 255 : 0), $match[3] === '%');
            }
        }

        return null;
    }

    public static function isPercentage(self|string $channel): bool
    {
        return $channel instanceof self ? $channel->percent : str_ends_with($channel, '%');
    }

    public function asPercentage(): self
    {
        return new self($this->value, true);
    }

    public function component(bool $mixing, bool $normalized = false, bool $partial = true): int|float|null
    {
        $maximum = $this->percent ? 100 : ($normalized ? 1 : 255);
        if ($this->value->sign < 0 || $this->value->numerator === 0) {
            return 0;
        }
        if ($this->value->compare(new LengthScale($maximum)) >= 0) {
            return 255;
        }
        if (!$partial) {
            return null;
        }
        if ($mixing) {
            return $this->value->numerator / $this->value->denominator / $maximum * 255;
        }

        // Floating-point conversion can round a value just below a midpoint to that midpoint. Compare the
        // original fraction with exact half steps before printing a byte.
        $low = 0;
        $high = 255;
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            $threshold = new LengthScale((2 * $middle + 1) * $maximum, 510);
            if ($this->value->compare($threshold) < 0) {
                $high = $middle;
            } else {
                $low = $middle + 1;
            }
        }

        return $low;
    }
}
