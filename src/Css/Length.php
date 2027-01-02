<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
use PocketArc\Galley\Font;
use PocketArc\Galley\GlyphWidths;
use PocketArc\Galley\Paper;

final class Length
{
    public const int MAX_PIXELS = Paper::MAX_DIMENSION_PX;
    public const int INITIAL_FONT_SIZE = 16;
    public const int VIEWPORT_WIDTH = 1;
    public const int VIEWPORT_HEIGHT = 2;

    private const string PIXEL_ERROR = 'Each CSS length must resolve to a whole number of pixels with an absolute value of at most 19,200.';

    private const array PIXELS_PER_UNIT = [
        'px' => [1, 1],
        'in' => [96, 1],
        'cm' => [4800, 127],
        'mm' => [480, 127],
        'q' => [120, 127],
        'pt' => [4, 3],
        'pc' => [16, 1],
    ];

    private ?int $cachedBasis = null;
    private int $cachedPixels;
    private ?string $key = null;

    private function __construct(
        private readonly string $whole,
        private readonly string $fraction,
        private readonly string $unit,
        private readonly int $sign = 1,
        private readonly int $denominator = 1,
    ) {}

    public static function parse(
        string $value,
        bool $percentage = false,
        bool $viewport = false,
        bool $unitless = false,
        bool $signed = false,
    ): ?self {
        $sign = 1;
        if ($signed && (str_starts_with($value, '-') || str_starts_with($value, '+'))) {
            $sign = $value[0] === '-' ? -1 : 1;
            $value = substr($value, 1);
        }
        if (preg_match('/\A(?:0*+\.)?0++\z/', $value)) {
            return new self('0', '', 'px');
        }
        if (!preg_match('/\A(\d+|\d*\.\d+)([a-z]+|%)?\z/i', $value, $parts)) {
            return null;
        }

        $unit = self::unit(strtolower($parts[2] ?? ''), $percentage, $viewport, $unitless);
        if ($unit === null) {
            return null;
        }
        $number = explode('.', $parts[1], 2);
        $length = new self(ltrim($number[0], '0') ?: '0', rtrim($number[1] ?? '', '0'), $unit, $sign);
        if (isset(self::PIXELS_PER_UNIT[$unit])) {
            $length->resolve();
        }

        return $length;
    }

    public static function fromProduct(LengthScale $scale, string $unit, bool $viewport): ?self
    {
        $unit = self::unit($unit, true, $viewport, false);
        if ($unit === null) {
            return null;
        }
        // Check the complete product before adding it to the sum. Multiplying a fractional length can yield a whole number of pixels.
        $length = new self("{$scale->numerator}", '', $unit, $scale->sign, $scale->denominator);
        if (isset(self::PIXELS_PER_UNIT[$unit])) {
            $length->resolve();
        }

        return $length;
    }

    private static function unit(string $unit, bool $percentage, bool $viewport, bool $unitless): ?string
    {
        return match (true) {
            isset(self::PIXELS_PER_UNIT[$unit]), in_array($unit, [
                'em', 'rem', 'lh', 'rlh', 'ch', 'rch', 'ex', 'rex', 'cap', 'rcap', 'ic', 'ric',
            ], true) => $unit,
            $unitless && $unit === '' => 'number',
            $percentage && $unit === '%' => '%',
            $viewport => self::viewportUnit($unit),
            default => null,
        };
    }

    private static function viewportUnit(string $unit): ?string
    {
        // Galley uses a fixed print viewport and horizontal writing mode.
        return match ($unit) {
            'vw', 'svw', 'lvw', 'dvw', 'vi', 'svi', 'lvi', 'dvi' => 'vw',
            'vh', 'svh', 'lvh', 'dvh', 'vb', 'svb', 'lvb', 'dvb' => 'vh',
            'vmin', 'svmin', 'lvmin', 'dvmin' => 'vmin',
            'vmax', 'svmax', 'lvmax', 'dvmax' => 'vmax',
            default => null,
        };
    }

    public function isZero(): bool
    {
        return $this->whole === '0' && $this->fraction === '';
    }

    public function isNumber(): bool
    {
        return $this->unit === 'number';
    }

    public function usesPageFont(): bool
    {
        return !$this->isZero() && in_array($this->unit, ['em', 'ic', 'ch', 'ex', 'cap', 'lh'], true);
    }

    public function isPercentage(): bool
    {
        return $this->unit === '%';
    }

    public function isFullPercentage(): bool
    {
        return $this->isPercentage() && $this->whole === '100' && $this->fraction === ''
            && $this->denominator === 1 && $this->sign > 0;
    }

    public function usesViewport(): bool
    {
        return $this->viewportAxes() !== 0;
    }

    public function viewportTerm(): ?array
    {
        if (!$this->usesViewport()) {
            return null;
        }

        return [$this->unit, $this->coefficient()];
    }

    private function coefficient(): ?LengthScale
    {
        $scale = new LengthScale(1, $this->denominator, $this->sign);

        return $scale->by($this->whole.'.'.$this->fraction, false, false);
    }

    public function percentageScale(): LengthScale
    {
        return $this->coefficient()?->multiply(1, 100) ?? throw new InvalidArgumentException(self::PIXEL_ERROR);
    }

    public function labelPercentageScale(): ?LengthScale
    {
        try {
            return $this->percentageScale();
        } catch (InvalidArgumentException) {
            // A whole-pixel indent requires the reduced percentage's denominator to divide the box width's numerator.
            $whole = (new LengthScale())->by($this->whole, false, false);
            if ($whole === null || $this->fraction === '') {
                return null;
            }
            $fraction = new LengthScale(0);
            for ($i = strlen($this->fraction) - 1; $i >= 0; --$i) {
                $digit = (new LengthScale())->by($this->fraction[$i], false, false);
                $fraction = $fraction->plus($digit, 1)?->multiply(1, 10);
                if ($fraction === null) {
                    return null;
                }
            }

            return $whole->plus($fraction, 1)?->multiply(1, 100, $this->sign < 0);
        }
    }

    public function viewportAxes(): int
    {
        return $this->isZero() ? 0 : self::unitAxes($this->unit);
    }

    public static function unitAxes(string $unit): int
    {
        return match ($unit) {
            'vw' => self::VIEWPORT_WIDTH,
            'vh' => self::VIEWPORT_HEIGHT,
            'vmin', 'vmax' => self::VIEWPORT_WIDTH | self::VIEWPORT_HEIGHT,
            default => 0,
        };
    }

    public function alwaysAtMost(self $other, ComputedFont $font, ComputedFont $root): bool
    {
        if ($this->isPercentage() || $other->isPercentage() || $this->usesViewport() || $other->usesViewport()) {
            $ordered = $this->unit === $other->unit || ($this->usesViewport() && $other->usesViewport()
                && ($this->unit === 'vmin' || $other->unit === 'vmax'));
            if (!$ordered || $this->denominator !== $other->denominator || $this->sign < 0 || $other->sign < 0) {
                return false;
            }
            $order = (strlen($this->whole) <=> strlen($other->whole))
                ?: strcmp($this->whole, $other->whole)
                ?: strcmp($this->fraction, $other->fraction);

            return $order <= 0;
        }

        try {
            return $font->pixels($this, $root) <= $font->pixels($other, $root);
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    public function viewportBasis(int $width, int $height): int
    {
        return self::unitBasis($this->unit, $width, $height);
    }

    public function viewportFraction(Paper $paper): ?LengthScale
    {
        $basis = $this->viewportBasis($paper->printableWidthPx, $paper->printableHeightPx);

        return $this->coefficient()?->multiply($basis, 100);
    }

    public static function unitBasis(string $unit, int $width, int $height): int
    {
        return match ($unit) {
            'vw' => $width,
            'vh' => $height,
            'vmin' => min($width, $height),
            'vmax' => max($width, $height),
            default => throw new InvalidArgumentException(self::PIXEL_ERROR),
        };
    }

    public function key(): string
    {
        return $this->key ??= ($this->sign < 0 && !$this->isZero() ? '-' : '').$this->whole.'.'.$this->fraction
            .$this->unit.($this->denominator === 1 ? '' : '/'.$this->denominator);
    }

    public static function checkFontSize(int $fontSizePx): void
    {
        if ($fontSizePx < 1 || $fontSizePx > self::MAX_PIXELS) {
            throw new InvalidArgumentException('The font size must be between 1 and 19200 pixels.');
        }
    }

    private static function scaledMetric(int $metric, int $fontSizePx): int
    {
        self::checkFontSize($fontSizePx);

        return $metric * $fontSizePx;
    }

    public static function normalLineHeight(int $fontSizePx): int
    {
        self::checkFontSize($fontSizePx);

        return intdiv(5 * $fontSizePx + 3, 4);
    }

    public function resolve(
        int $fontSizePx = self::INITIAL_FONT_SIZE,
        ?int $percentOf = null,
        ?Paper $paper = null,
        ?int $lineHeightPx = null,
        Font $font = Font::Courier,
        ?Font $rootFont = null,
        ?int $rootFontSizePx = null,
        ?int $rootLineHeightPx = null,
    ): int {
        if (in_array($this->unit, ['rem', 'ric', 'rch', 'rex', 'rcap'], true)) {
            $font = $rootFont ?? $font;
            $fontSizePx = $rootFontSizePx ?? $fontSizePx;
        } elseif ($this->unit === 'rlh') {
            $lineHeightPx = $rootLineHeightPx ?? $lineHeightPx;
        }
        [$basis, $divisor] = match ($this->unit) {
            // The built-in fonts lack a glyph for U+6C34, so the CSS fallback for the ideographic advance is 1em.
            'number', 'em', 'rem', 'ic', 'ric' => [$fontSizePx, 1],
            'lh', 'rlh' => [$lineHeightPx ?? self::normalLineHeight($fontSizePx), 1],
            'ch', 'rch' => [self::scaledMetric(GlyphWidths::advance($font, '0'), $fontSizePx), 1000],
            'ex', 'rex' => [self::scaledMetric($font->xHeight(), $fontSizePx), 1000],
            'cap', 'rcap' => [self::scaledMetric($font->capHeight(), $fontSizePx), 1000],
            '%' => [$percentOf, 100],
            'vw', 'vh', 'vmin', 'vmax' => [
                $paper === null ? null : $this->viewportBasis($paper->printableWidthPx, $paper->printableHeightPx), 100,
            ],
            default => self::PIXELS_PER_UNIT[$this->unit],
        };
        // The same page margin percentage can resolve against the sheet's width or height.
        if ($basis !== null && $basis === $this->cachedBasis) {
            return $this->cachedPixels;
        }

        $pixels = $this->scaled($basis, $divisor, self::MAX_PIXELS, self::PIXEL_ERROR);
        $this->cachedBasis = $basis;

        return $this->cachedPixels = $this->sign * $pixels;
    }

    public function percentageOf(int|float $numerator, int $denominator): int|float
    {
        if ($numerator == 0) {
            return 0;
        }
        // The sheet limits keep these products below 2^53, so doubles represent them exactly.
        $divisor = 100 * $denominator;
        $scaled = $this->product($numerator, self::MAX_PIXELS * $divisor, self::PIXEL_ERROR);
        if (fmod($scaled, $divisor) !== 0.0) {
            throw new InvalidArgumentException(self::PIXEL_ERROR);
        }

        return $this->sign * ($scaled / $divisor);
    }

    public static function multiplier(LengthScale $scale): self
    {
        return $scale->sign < 0 ? new self('0', '', 'number')
            : new self("{$scale->numerator}", '', 'number', denominator: $scale->denominator);
    }

    public function tabInterval(int $spaceAdvance): int
    {
        return $spaceAdvance === 0 ? 0 : $this->scaled($spaceAdvance, 1, self::MAX_PIXELS * 1000,
            'The tab interval must be between 0 and 19200 pixels, inclusive. Use a multiple of 0.001 pixels.');
    }

    private function scaled(?int $basis, int $divisor, int $limit, string $error): int
    {
        if ($basis === null || $basis > intdiv(PHP_INT_MAX, 10)) {
            throw new InvalidArgumentException($error);
        }

        $scaled = $this->product($basis, $limit * $divisor, $error);
        if (!is_int($scaled) || $scaled % $divisor !== 0) {
            throw new InvalidArgumentException($error);
        }

        return intdiv($scaled, $divisor);
    }

    private function product(int|float $basis, int|float $limit, string $error): int|float
    {
        if ($this->denominator !== 1) {
            // A reduced fraction yields a whole number of pixels only if the basis is divisible by its denominator.
            if (is_int($basis) ? $basis % $this->denominator !== 0 : fmod($basis, $this->denominator) !== 0.0) {
                throw new InvalidArgumentException($error);
            }
            $basis /= $this->denominator;
        }
        if ($basis <= 0 || !is_numeric($this->whole) || $this->whole > $limit / $basis) {
            throw new InvalidArgumentException($error);
        }

        // Rounding could hide a fraction of a pixel and let an invalid length pass validation.
        $scaled = 0;
        for ($index = strlen($this->fraction) - 1; $index >= 0; --$index) {
            $scaled += intval($this->fraction[$index]) * $basis;
            if (is_int($scaled) ? $scaled % 10 !== 0 : fmod($scaled, 10) !== 0.0) {
                throw new InvalidArgumentException($error);
            }
            $scaled /= 10;
        }

        $scaled += $this->whole * $basis;
        if ($scaled > $limit) {
            throw new InvalidArgumentException($error);
        }

        return $scaled;
    }
}
