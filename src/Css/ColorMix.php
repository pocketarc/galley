<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final class ColorMix
{
    private const string PERCENTAGE = '/([+-]?)('.LengthScale::NUMBER.')%[ \t\r\n\f]*/A';

    private ?LengthScale $percentage = null;
    private LengthScale $sum;
    private int $omitted = 0;
    private array $items = [];

    public function __construct()
    {
        $this->sum = new LengthScale(0);
    }

    public function readPercentage(string $value, int &$offset): bool
    {
        if (!preg_match(self::PERCENTAGE, $value, $match, 0, $offset)) {
            return true;
        }
        if ($this->percentage !== null) {
            return false;
        }
        $weight = (new LengthScale())->by($match[2], $match[1] === '-', false);
        if ($weight === null || $weight->sign < 0 || $weight->compare(new LengthScale(100)) > 0) {
            return false;
        }
        $this->percentage = $weight;
        $offset += strlen($match[0]);

        return true;
    }

    public function add(string|array $color): bool
    {
        if ($this->percentage === null) {
            ++$this->omitted;
        } else {
            $sum = $this->sum->plus($this->percentage, 1);
            if ($sum === null) {
                return false;
            }
            $this->sum = $sum;
        }
        $this->items[] = [$color, $this->percentage];
        $this->percentage = null;

        return true;
    }

    public function result(): array|string|null
    {
        $hundred = new LengthScale(100);
        $comparison = $this->sum->compare($hundred);
        $share = 0;
        if ($comparison < 0 && $this->omitted > 0) {
            $remaining = $hundred->plus($this->sum, -1);
            if ($remaining === null) {
                return null;
            }
            $share = $remaining->numerator / $remaining->denominator / $this->omitted;
        }

        $channels = [0, 0, 0];
        $transparent = false;
        $total = 0;
        foreach ($this->items as [$color, $percentage]) {
            $weight = $percentage === null ? $share : $percentage->numerator / $percentage->denominator;
            if ($weight == 0) {
                continue;
            }
            if ($color === Color::TRANSPARENT) {
                $transparent = true;
                continue;
            }
            $rgb = is_array($color) ? $color : array_map(hexdec(...), str_split($color, 2));
            foreach ($rgb as $index => $channel) {
                $channels[$index] += $weight * $channel;
            }
            $total += $weight;
        }
        if ($total == 0) {
            return Color::TRANSPARENT;
        }
        if ($transparent || ($comparison < 0 && $this->omitted === 0)) {
            return null;
        }

        return array_map(static fn (float $channel): float => $channel / $total, $channels);
    }
}
