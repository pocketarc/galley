<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class RgbCalculation
{
    private function __construct(private LengthScale $value, private bool $percent) {}

    public static function split(string $arguments): ?array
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
                $channels[$index] = self::parse($channel);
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

    private static function parse(string $expression): ?self
    {
        $offset = 0;
        $result = CalculationParser::colorComponent($expression, $offset);
        if ($result !== null && $offset === strlen($expression)) {
            return $result instanceof LengthScale
                ? new self($result, false)
                : new self($result->value, true);
        }

        // Positive infinity maps to the channel maximum for CSS channels. Negative infinity and NaN map to
        // zero. A quotient with a zero denominator uses the same limits.
        if (preg_match('/\Acalc\(\s*(infinity|-infinity|nan)\s*\)\z/', $expression, $match)) {
            return new self(new LengthScale($match[1] === 'infinity' ? 255 : 0), false);
        }
        $quotient = '/\Acalc\(\s*([+-]?)('.LengthScale::NUMBER.')(%?)\s*\/\s*[+-]?('.LengthScale::NUMBER.')\s*\)\z/';
        if (preg_match($quotient, $expression, $match)) {
            $denominator = (new LengthScale())->by($match[4], false, false);
            $numerator = (new LengthScale())->by($match[2], $match[1] === '-', false);
            if ($denominator?->numerator === 0 && $numerator !== null) {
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

    public function component(bool $mixing, bool $alpha = false, bool $partial = true): int|float|null
    {
        $maximum = $this->percent ? 100 : ($alpha ? 1 : 255);
        if ($this->value->sign < 0 || $this->value->numerator === 0) {
            return 0;
        }
        if ($this->value->compare(new LengthScale($maximum)) >= 0) {
            return 255;
        }
        if ($alpha && !$partial) {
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
