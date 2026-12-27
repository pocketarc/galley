<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\CalculationParser;
use PocketArc\Galley\Css\ComputedFont;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\LengthCalculation;
use PocketArc\Galley\Css\LengthComparison;
use PocketArc\Galley\Css\LengthScale;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class AbsoluteValueTest extends TestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/css-values/signs-abs-';

    public function testAbsoluteIndentsFollowEachColumnWidth(): void
    {
        $path = __DIR__.'/../proof/fixtures/absolute-values-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(3, $pages);
        $lines = array_merge(...$pages);
        self::assertEquals([30, 20, 40], array_column($lines, 'leftPx'));
        self::assertSame([41, 41, 41], array_column($lines, 'baselinePx'));
        self::assertEquals([-2, -2, -2], array_column($lines, 'wordSpacingPx'));
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    public function testUpstreamAbsoluteValuesAndNumericSigns(): void
    {
        $html = file_get_contents(self::WPT.'computed.html');
        self::assertIsString($html);
        preg_match_all("/^test_math_used\\('([^']+)', '([^']+)'/m", $html, $cases, PREG_SET_ORDER);
        self::assertCount(143, $cases);
        $root = ComputedFont::root([], Font::Courier);
        $font = $root->child(['font-size' => [[], Length::parse('20px')]], $root);
        $paper = new Paper(400, 200, 0);
        $numbers = $lengths = $fractional = $unsupported = 0;
        foreach ($cases as [, $value, $expected]) {
            try {
                $result = CalculationParser::parse(strtolower($value), true);
                if ($result === null) {
                    ++$unsupported;
                } elseif ($result instanceof LengthScale) {
                    $number = (new LengthScale())->by(ltrim($expected, '-'), $expected[0] === '-', false);
                    self::assertNotNull($number, $value);
                    self::assertSame(0, $result->compare($number), $value);
                    ++$numbers;
                } else {
                    $actual = $result->pixels($font, $root, 100, $paper);
                    $reference = Length::parse($expected, viewport: true, signed: true);
                    self::assertInstanceOf(Length::class, $reference, $value);
                    self::assertSame($font->pixels($reference, $root, 100, $paper), $actual, $value);
                    self::assertSame($actual, $result->compute($font, $root, $paper)->pixels(100), $value);
                    ++$lengths;
                }
            } catch (InvalidArgumentException $error) {
                self::assertSame(Length::PIXEL_ERROR, $error->getMessage(), $value);
                self::assertMatchesRegularExpression('/^(abs|sign)\(-?1(cm|mm|Q|pt|ex)\)$/', $value);
                ++$fractional;
            }
        }
        self::assertSame([20, 26, 18, 79], [$numbers, $lengths, $fractional, $unsupported]);
    }

    public function testInvalidAbsoluteValuesAndSigns(): void
    {
        $html = file_get_contents(self::WPT.'invalid.html');
        self::assertIsString($html);
        preg_match_all("/^test_invalid_(number|length|length_percentage)\\('([^']+)'/m", $html, $cases, PREG_SET_ORDER);
        self::assertCount(52, $cases);
        foreach ($cases as [, $context, $value]) {
            $result = LengthComparison::lengthOrNumber(strtolower($value), true, $context !== 'length');
            if ($context === 'number' && in_array($value, ['abs(0px)', 'abs(1%)'], true)) {
                self::assertInstanceOf(LengthCalculation::class, $result, $value);
            } else {
                self::assertNull($result, $value);
            }
        }
    }

    #[TestWith(['1.000000000000000001 - 1', 1])]
    #[TestWith(['.999999999999999999 - 1', -1])]
    #[TestWith(['1 / 3 + 2 / 3 - 1', 0])]
    #[TestWith(['-0', 0])]
    #[TestWith(['min(1, -1 / 3)', -1])]
    public function testTheSignOfAnExactFraction(string $argument, int $expected): void
    {
        $sign = CalculationParser::parse('sign('.$argument.')', false);
        self::assertInstanceOf(LengthScale::class, $sign);
        self::assertSame(1, $sign->denominator);
        self::assertSame($expected, $sign->numerator * $sign->sign);
    }

    public function testAbsoluteValuesKeepTheirUnits(): void
    {
        self::assertNull(LengthComparison::parse('abs(-2)', true));
        self::assertNull(LengthComparison::parse('abs(-10%)', true, false));
        self::assertNull(LengthComparison::parse('abs(-1vw)', false));
        self::assertNull(LengthComparison::parse('calc(2px * abs(-2px))', true));
        self::assertNull(CalculationParser::parse('calc(1px / sign(2 - 2))', true));
        self::assertNull(CalculationParser::parse('sign(1em)', true));
        self::assertNull(CalculationParser::parse('sign(1%)', true));
        self::assertInstanceOf(LengthCalculation::class, LengthComparison::parse('abs(min(-10%, 1em))', false));
    }

    public function testEachFunctionAcceptsOneCalculation(): void
    {
        foreach (['abs', 'sign'] as $function) {
            $open = str_repeat($function.'(', 32);
            $close = str_repeat(')', 32);
            self::assertInstanceOf(LengthScale::class, CalculationParser::parse($open.'-1'.$close, false));
            foreach (['', 'none', '1, 2', '0,', '1+ 2', '1 +2', '1 / 0', $open.'1'.$close] as $invalid) {
                self::assertNull(CalculationParser::parse($function.'('.$invalid.')', false), $invalid);
            }
        }
    }
}
