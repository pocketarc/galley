<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
use PocketArc\Galley\Paper;

final readonly class Length
{
    public const int MAX_PIXELS = 19200;
    public const int INITIAL_FONT_SIZE = 16;

    private function __construct(private string $number, private string $unit) {}

    public static function parse(string $value, bool $percentage = false, bool $viewport = false): ?self
    {
        if ($value === '0') {
            return new self('0', 'px');
        }
        if (!preg_match('/\A(\d+|\d*\.\d+)(px|in|em|rem|vw|vh|%)\z/', $value, $parts)) {
            return null;
        }

        [, $number, $unit] = $parts;
        if (($unit === '%' && !$percentage) || (($unit === 'vw' || $unit === 'vh') && !$viewport)) {
            return null;
        }
        $length = new self($number, $unit);
        if ($unit === 'px' || $unit === 'in') {
            $length->resolve();
        }

        return $length;
    }

    public function isZero(): bool
    {
        return trim($this->number, '0.') === '';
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
        $divisor = in_array($this->unit, ['%', 'vw', 'vh'], true) ? 100 : 1;
        $parts = explode('.', $this->number);
        $whole = intval($parts[0]);
        $fraction = $parts[1] ?? '';
        $error = 'Each CSS length must resolve to a whole number of pixels between 0 and 19200.';
        if ($basis === null || $basis <= 0 || $basis > intdiv(PHP_INT_MAX, 10)
            || $whole > intdiv(self::MAX_PIXELS * $divisor, $basis)) {
            throw new InvalidArgumentException($error);
        }

        // Rounding could hide a fraction of a pixel and let an invalid length pass validation.
        $scaled = 0;
        for ($index = strlen($fraction) - 1; $index >= 0; --$index) {
            $scaled += intval($fraction[$index]) * $basis;
            if ($scaled % 10 !== 0) {
                throw new InvalidArgumentException($error);
            }
            $scaled = intdiv($scaled, 10);
        }
        $scaled += $whole * $basis;
        if ($scaled % $divisor !== 0 || $scaled > self::MAX_PIXELS * $divisor) {
            throw new InvalidArgumentException($error);
        }

        return intdiv($scaled, $divisor);
    }
}
