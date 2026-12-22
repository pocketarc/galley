<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
use PocketArc\Galley\Paper;

final class Length
{
    public const int MAX_PIXELS = Paper::MAX_DIMENSION_PX;
    public const int INITIAL_FONT_SIZE = 16;

    private ?int $cachedBasis = null;
    private int $cachedPixels;
    private ?string $key = null;

    private function __construct(
        private readonly int $whole,
        private readonly string $fraction,
        private readonly string $unit,
    ) {}

    public static function parse(string $value, bool $percentage = false, bool $viewport = false): ?self
    {
        if ($value === '0') {
            return new self(0, '', 'px');
        }
        if (!preg_match('/\A(\d+|\d*\.\d+)(px|in|em|rem|vw|vh|%)\z/', $value, $parts)) {
            return null;
        }

        [, $number, $unit] = $parts;
        if (($unit === '%' && !$percentage) || (($unit === 'vw' || $unit === 'vh') && !$viewport)) {
            return null;
        }
        $parts = explode('.', $number, 2);
        $length = new self(intval($parts[0]), rtrim($parts[1] ?? '', '0'), $unit);
        if ($unit === 'px' || $unit === 'in') {
            $length->resolve();
        }

        return $length;
    }

    public function isZero(): bool
    {
        return $this->whole === 0 && $this->fraction === '';
    }

    public function isPercentage(): bool
    {
        return $this->unit === '%';
    }

    public function key(): string
    {
        return $this->key ??= $this->whole.'.'.$this->fraction.$this->unit;
    }

    public function resolve(int $fontSizePx = self::INITIAL_FONT_SIZE, ?int $percentOf = null, ?Paper $paper = null): int
    {
        $basis = match ($this->unit) {
            'px' => 1,
            'in' => 96,
            'em', 'rem' => $fontSizePx,
            '%' => $percentOf,
            'vw' => $paper?->printableWidthPx,
            'vh' => $paper?->printableHeightPx,
            default => null,
        };
        // The same page margin percentage can resolve against the sheet's width or height.
        if ($basis !== null && $basis === $this->cachedBasis) {
            return $this->cachedPixels;
        }

        $divisor = in_array($this->unit, ['%', 'vw', 'vh'], true) ? 100 : 1;
        $error = 'Each CSS length must resolve to a whole number of pixels between 0 and 19200.';
        if ($basis === null || $basis <= 0 || $basis > intdiv(PHP_INT_MAX, 10)
            || $this->whole > intdiv(self::MAX_PIXELS * $divisor, $basis)) {
            throw new InvalidArgumentException($error);
        }

        // Rounding could hide a fraction of a pixel and let an invalid length pass validation.
        $scaled = 0;
        for ($index = strlen($this->fraction) - 1; $index >= 0; --$index) {
            $scaled += intval($this->fraction[$index]) * $basis;
            if ($scaled % 10 !== 0) {
                throw new InvalidArgumentException($error);
            }
            $scaled = intdiv($scaled, 10);
        }
        $scaled += $this->whole * $basis;
        if ($scaled % $divisor !== 0 || $scaled > self::MAX_PIXELS * $divisor) {
            throw new InvalidArgumentException($error);
        }

        $this->cachedPixels = intdiv($scaled, $divisor);
        $this->cachedBasis = $basis;

        return $this->cachedPixels;
    }
}
