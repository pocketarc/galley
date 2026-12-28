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

    public const string PIXEL_ERROR = 'Each CSS length must resolve to a whole number of pixels between 0 and 19200.';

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
        private readonly int $whole,
        private readonly string $fraction,
        private readonly string $unit,
        private readonly int $sign = 1,
        private readonly ?LengthScale $scale = null,
        private readonly bool $snapAsLine = false,
        public readonly ?LengthScale $pagePixels = null,
    ) {}

    public static function parse(
        string $value,
        bool $percentage = false,
        bool $viewport = false,
        bool $unitless = false,
        bool $signed = false,
        bool $snapAsLine = false,
        bool $physical = false,
    ): ?self {
        $sign = 1;
        if ($signed && (str_starts_with($value, '-') || str_starts_with($value, '+'))) {
            $sign = $value[0] === '-' ? -1 : 1;
            $value = substr($value, 1);
        }
        if ($value === '0') {
            return new self(0, '', 'px');
        }
        if (!preg_match('/\A('.LengthScale::NUMBER.')([a-z]++|%)?\z/i', $value, $parts)) {
            return null;
        }

        $number = LengthScale::decimal($parts[1]);
        if ($number === null) {
            return null;
        }
        if (!isset($parts[2]) && $number[1] === '' && trim($number[0], '0') === '') {
            return new self(0, '', 'px');
        }
        $unit = self::unit(strtolower($parts[2] ?? ''), $percentage, $viewport, $unitless);
        if ($unit === null) {
            return null;
        }
        if ($physical && $unit !== '%') {
            if (!isset(self::PIXELS_PER_UNIT[$unit])) {
                $scale = (new LengthScale())->by($parts[1], negative: $sign < 0, divide: false);

                return $scale === null ? null : self::product($scale, $unit, $viewport);
            }
            [$basis, $divisor] = self::PIXELS_PER_UNIT[$unit];
            $exact = (new LengthScale($basis, $divisor))->by($parts[1], negative: $sign < 0, divide: false);
            if ($exact === null || $exact->absolute()->compare(new LengthScale(self::MAX_PIXELS)) > 0) {
                throw new InvalidArgumentException(self::PIXEL_ERROR);
            }
            return self::pageLength($exact);
        }
        $length = new self(intval($number[0]), $number[1], $unit, $sign, snapAsLine: $snapAsLine);
        if (isset(self::PIXELS_PER_UNIT[$unit])) {
            $length->resolve();
        }

        return $length;
    }

    public static function pageLength(LengthScale $exact): self
    {
        // Keep the physical sheet size until PDF output because rounding A4 to whole pixels changes its printed dimensions.
        $pixels = $exact->stepped('nearest', new LengthScale()) ?? throw new InvalidArgumentException(self::PIXEL_ERROR);

        return new self($pixels->numerator, '', 'px', $exact->sign, pagePixels: $exact);
    }

    public static function product(LengthScale $scale, string $unit, bool $viewport): ?self
    {
        $unit = self::unit($unit, true, $viewport, false);
        if ($unit === null) {
            return null;
        }

        return new self($scale->numerator, '', $unit, $scale->sign, $scale);
    }

    public function calculationUnit(): string
    {
        return isset(self::PIXELS_PER_UNIT[$this->unit]) ? 'px' : $this->unit;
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
        // With no size container, these units resolve against the small viewport on each axis. In print, all viewport variants share its dimensions.
        return match ($unit) {
            'vw', 'svw', 'lvw', 'dvw', 'vi', 'svi', 'lvi', 'dvi', 'cqw', 'cqi' => 'vw',
            'vh', 'svh', 'lvh', 'dvh', 'vb', 'svb', 'lvb', 'dvb', 'cqh', 'cqb' => 'vh',
            'vmin', 'svmin', 'lvmin', 'dvmin', 'cqmin' => 'vmin',
            'vmax', 'svmax', 'lvmax', 'dvmax', 'cqmax' => 'vmax',
            default => null,
        };
    }

    public function isZero(): bool
    {
        return $this->whole === 0 && $this->fraction === '';
    }

    public function isNumber(): bool
    {
        return $this->unit === 'number';
    }

    public function usesPageFont(): bool
    {
        return !$this->isZero() && in_array($this->unit, ['em', 'ic', 'ch', 'ex', 'cap', 'lh'], true);
    }

    public function usesViewport(): bool
    {
        return in_array($this->unit, ['vw', 'vh', 'vmin', 'vmax'], true);
    }

    public function isPercentage(): bool
    {
        return $this->unit === '%';
    }

    public function key(): string
    {
        $ratio = $this->scale === null ? '' : '/'.$this->scale->denominator;

        return $this->key ??= ($this->sign < 0 && !$this->isZero() ? '-' : '').$this->whole.'.'.$this->fraction.$this->unit.$ratio;
    }

    public static function nonnegativeMargin(int $pixels): int
    {
        // Page and block margins must be nonnegative. Margin boxes may extend into adjacent space.
        if ($pixels < 0) {
            throw new InvalidArgumentException('Negative margins are allowed only in page margin boxes. Use a nonnegative margin on a page or block.');
        }

        return $pixels;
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

    private function basis(
        int $fontSizePx = self::INITIAL_FONT_SIZE,
        ?int $percentOf = null,
        ?Paper $paper = null,
        ?int $lineHeightPx = null,
        Font $font = Font::Courier,
        ?Font $rootFont = null,
        ?int $rootFontSizePx = null,
        ?int $rootLineHeightPx = null,
    ): array {
        if (in_array($this->unit, ['rem', 'ric', 'rch', 'rex', 'rcap'], true)) {
            $font = $rootFont ?? $font;
            $fontSizePx = $rootFontSizePx ?? $fontSizePx;
        } elseif ($this->unit === 'rlh') {
            $lineHeightPx = $rootLineHeightPx ?? $lineHeightPx;
        }
        return match ($this->unit) {
            // The built-in fonts lack a glyph for U+6C34, so the CSS fallback for the ideographic advance is 1em.
            'number', 'em', 'rem', 'ic', 'ric' => [$fontSizePx, 1],
            'lh', 'rlh' => [$lineHeightPx ?? self::normalLineHeight($fontSizePx), 1],
            'ch', 'rch' => [self::scaledMetric(GlyphWidths::advance($font, '0'), $fontSizePx), 1000],
            'ex', 'rex' => [self::scaledMetric($font->xHeight(), $fontSizePx), 1000],
            'cap', 'rcap' => [self::scaledMetric($font->capHeight(), $fontSizePx), 1000],
            '%' => [$percentOf, 100],
            'vw' => [$paper?->printableWidthPx, 100],
            'vh' => [$paper?->printableHeightPx, 100],
            'vmin' => [$paper === null ? null : min($paper->printableWidthPx, $paper->printableHeightPx), 100],
            'vmax' => [$paper === null ? null : max($paper->printableWidthPx, $paper->printableHeightPx), 100],
            default => self::PIXELS_PER_UNIT[$this->unit],
        };
    }

    public function fraction(
        int $size, Font $face, int $lineHeight, ?ComputedFont $root, Paper|ExactViewport|null $viewport,
    ): LengthScale {
        if ($viewport instanceof ExactViewport) {
            if ($this->usesViewport()) {
                return $viewport->pixels($this->fractionOf(1, 1), $this->unit)
                    ?? throw new InvalidArgumentException(self::PIXEL_ERROR);
            }
            $viewport = null;
        }
        [$basis, $divisor] = $this->basis($size, null, $viewport, $lineHeight, $face,
            $root?->face, $root?->sizePx, $root?->lineHeightPx);

        return $this->fractionOf($basis, $divisor);
    }

    public function fractionOf(?int $basis, int $divisor): LengthScale
    {
        if ($basis === null || $divisor <= 0) {
            throw new InvalidArgumentException(self::PIXEL_ERROR);
        }

        if ($this->scale === null) {
            // Retain the original decimal digits for lengths outside math functions until they resolve to whole pixels.
            $pixels = $basis === 0 ? 0 : $this->scaled($basis, $divisor, self::MAX_PIXELS, self::PIXEL_ERROR);

            return new LengthScale($pixels, 1, $pixels === 0 ? 1 : $this->sign);
        }

        return $this->scale->multiply($basis, $divisor) ?? throw new InvalidArgumentException(self::PIXEL_ERROR);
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
        [$basis, $divisor] = $this->basis($fontSizePx, $percentOf, $paper, $lineHeightPx, $font, $rootFont,
            $rootFontSizePx, $rootLineHeightPx);
        // The same page margin percentage can resolve against the sheet's width or height.
        if ($basis !== null && $basis === $this->cachedBasis) {
            return $this->cachedPixels;
        }

        $pixels = $this->scaled($basis, $divisor, self::MAX_PIXELS, self::PIXEL_ERROR);
        $this->cachedBasis = $basis;

        return $this->cachedPixels = $this->sign * $pixels;
    }

    public function percentageFraction(LengthScale $basis): LengthScale
    {
        $percentage = $this->scale ?? (new LengthScale())->by(
            $this->whole.'.'.$this->fraction, negative: $this->sign < 0, divide: false,
        );

        return $percentage?->percentageOf($basis) ?? throw new InvalidArgumentException(self::PIXEL_ERROR);
    }

    public function percentageOf(int $numerator, int $denominator): int
    {
        return $numerator === 0 ? 0 : $this->sign * $this->scaled(
            $numerator, 100 * $denominator, self::MAX_PIXELS, self::PIXEL_ERROR,
        );
    }

    public static function multiplier(LengthScale $scale): self
    {
        return $scale->sign < 0 ? new self(0, '', 'number') : new self($scale->numerator, '', 'number', scale: $scale);
    }

    public function tabInterval(int $spaceAdvance): int
    {
        return $spaceAdvance === 0 ? 0 : $this->scaled($spaceAdvance, 1, self::MAX_PIXELS * 1000,
            'The tab interval must be between 0 and 19200 pixels, inclusive. Use a multiple of 0.001 pixels.');
    }

    private function scaled(?int $basis, int $divisor, int $limit, string $error): int
    {
        if ($basis === null || $basis <= 0) {
            throw new InvalidArgumentException($error);
        }
        if ($this->scale !== null) {
            $pixels = $this->scale->multiply($basis, $divisor);
            if ($pixels === null || $pixels->denominator !== 1 || $pixels->numerator > $limit) {
                throw new InvalidArgumentException($error);
            }

            return $pixels->numerator;
        }
        if ($basis > intdiv(PHP_INT_MAX, 10) || $this->whole > intdiv($limit * $divisor, $basis)) {
            throw new InvalidArgumentException($error);
        }

        // Carry digits from right to left so a long decimal stays just below its pixel boundary. Use a nonzero
        // remainder to distinguish a tiny line from zero.
        $remainder = false;
        $scaled = 0;
        for ($index = strlen($this->fraction) - 1; $index >= 0; --$index) {
            $scaled += intval($this->fraction[$index]) * $basis;
            if ($scaled % 10 !== 0) {
                if (!$this->snapAsLine) {
                    throw new InvalidArgumentException($error);
                }
                $remainder = true;
            }
            $scaled = intdiv($scaled, 10);
        }
        $scaled += $this->whole * $basis;
        if ($scaled > $limit * $divisor || ($scaled === $limit * $divisor && $remainder)) {
            throw new InvalidArgumentException($error);
        }
        if ($remainder || $scaled % $divisor !== 0) {
            if (!$this->snapAsLine) {
                throw new InvalidArgumentException($error);
            }

            return max(1, intdiv($scaled, $divisor));
        }

        return intdiv($scaled, $divisor);
    }
}
