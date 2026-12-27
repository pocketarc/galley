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
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class SteppedValueTest extends TestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/css-values/';

    #[TestWith(['round-function', 85, 76, 0, 0])]
    #[TestWith(['round-mod-rem-computed', 42, 52, 19, 40])]
    public function testUpstreamRoundingAndRemainders(string $file, int $numbers, int $lengths, int $fractional, int $other): void
    {
        $html = file_get_contents(self::WPT.$file.'.html');
        self::assertIsString($html);
        preg_match_all('/^test_math_used\([\'"]([^\'"]+)[\'"],\s*[\'"]([^\'"]+)[\'"]/m', $html, $cases, PREG_SET_ORDER);
        self::assertCount($numbers + $lengths + $fractional + $other, $cases);
        $root = ComputedFont::root([], Font::Courier);
        $font = $root->child(['font-size' => [[], Length::parse('20px')]], $root);
        $paper = new Paper(400, 200, 0);
        foreach ($cases as [, $input, $expected]) {
            $value = strtolower($input);
            if (preg_match('/infinity|[0-9](ms|s|deg|grad|rad|turn)\b/', $value)) {
                self::assertNull(CalculationParser::parse($value, true), $input);
                --$other;
                continue;
            }
            if (is_numeric($expected)) {
                $reference = (new LengthScale())->by(ltrim($expected, '-'), $expected[0] === '-', false);
                self::assertNotNull($reference);
                $result = CalculationParser::parse($value, true);
                self::assertInstanceOf(LengthScale::class, $result, $input);
                self::assertSame(0, $result->compare($reference), $input);
                --$numbers;
                continue;
            }
            try {
                $length = LengthComparison::parse($value, true);
                self::assertInstanceOf(LengthCalculation::class, $length, $input);
                $pixels = $length->pixels($font, $root, 75, $paper);
            } catch (InvalidArgumentException $error) {
                self::assertSame(Length::PIXEL_ERROR, $error->getMessage(), $input);
                self::assertMatchesRegularExpression('/10(cm|mm|q|ex|%)|5%|100% \/ 10/', $value);
                --$fractional;
                continue;
            }
            $reference = Length::parse($expected, percentage: true, viewport: true, signed: true);
            self::assertInstanceOf(Length::class, $reference);
            self::assertSame($font->pixels($reference, $root, 75, $paper), $pixels, $input);
            self::assertSame($pixels, $length->compute($font, $root, $paper)->pixels(75), $input);
            --$lengths;
        }
        self::assertSame([0, 0, 0, 0], [$numbers, $lengths, $fractional, $other]);
    }

    public function testInvalidSteppedFunctions(): void
    {
        $html = file_get_contents(self::WPT.'round-mod-rem-invalid.html');
        self::assertIsString($html);
        preg_match_all("/^test_invalid_(?:number|length_percentage)\\('([^']+)'/m", $html, $cases);
        self::assertCount(92, $cases[1]);
        foreach ($cases[1] as $input) {
            $value = strtolower($input);
            self::assertNull(CalculationParser::parse($value, true), $input);
            self::assertNull(CalculationParser::parse('calc('.$value.')', true), $input);
        }
    }

    public function testHalfAPixelChangesTheLineBreak(): void
    {
        $path = __DIR__.'/../proof/fixtures/fractional-rounding-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        [$first, $second] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertContainsEquals(new Rectangle('ffff00', 20, 20, 96, 25), $first);
        self::assertContainsEquals(new Rectangle('ffff00', 20, 20, 95, 50), $second);
        self::assertSame(['ABCDEFGH'], array_column($first, 'text'));
        self::assertSame(['ABCDEFG', 'H'], array_column($second, 'text'));
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['calc(round(1.5px, .5px) * 2)', 3])]
    #[TestWith(['calc(mod(10%, 1px) * 2)', 1])]
    #[TestWith(['calc(rem(-1.5px, 1px) * 2)', -1])]
    #[TestWith(['round(10%, 1px)', 8])]
    #[TestWith(['round(10%, 5px)', 10])]
    #[TestWith(['round(10pt, 6pt)', 16])]
    #[TestWith(['round(1cm, 1px)', 38])]
    #[TestWith(['round(1ch, 1px)', 10])]
    #[TestWith(['round(1vw, 1px)', 3])]
    #[TestWith(['round(-10%, 1px)', -7])]
    #[TestWith(['round(1px / 3 + 1px / 6, 1px)', 1])]
    #[TestWith(['round(calc((10% + 1px) / 2), 1px)', 4])]
    #[TestWith(['round(abs(min(-10%, -1.5px)), 1px)', 8])]
    #[TestWith(['round(clamp(1.5px, 3px, 2.5px), 1px)', 3])]
    #[TestWith(['round(mod(-1.25px, 3px), 1px)', 2])]
    #[TestWith(['round(rem(1.25px, 3px), 1px)', 1])]
    #[TestWith(['round(1.875px, .5px)', 2])]
    #[TestWith(['rem(-7.5px, 5.5px)', -2])]
    #[TestWith(['mod(7.5px, 5.5px)', 2])]
    public function testSteppedValuesKeepFractionalArguments(string $input, int $expected): void
    {
        $root = ComputedFont::root([], Font::Courier);
        $paper = new Paper(251, 151, 0);
        $length = LengthComparison::parse($input, true);
        self::assertInstanceOf(LengthCalculation::class, $length);
        self::assertSame($expected, $length->pixels($root, $root, 75, $paper), $input);
        self::assertSame($expected, $length->compute($root, $root, $paper)->pixels(75), $input);
    }

    #[TestWith(['round(0.499999999999999999px, 1px)', 0])]
    #[TestWith(['round(0.500000000000000001px, 1px)', 1])]
    #[TestWith(['round(-0.500000000000000001px, 1px)', -1])]
    #[TestWith(['round(-0.500000000000000000px, 1px)', 0])]
    #[TestWith(['round(down, (7px - 1px) / 3, 1px)', 2])]
    public function testExactRoundingAtDecimalBoundaries(string $value, int $expected): void
    {
        $length = LengthComparison::parse($value, false);
        self::assertInstanceOf(LengthCalculation::class, $length);
        self::assertSame($expected, $length->fontPixels(16, Font::Courier, 20, null));
    }

    #[TestWith(['round(50%, 1px)', 96, 94])]
    #[TestWith(['round(49%, 12.5%)', 96, 94])]
    #[TestWith(['round(50% + 1px, 1px)', 97, 95])]
    public function testBothTheStepAndTheValueUseTheFinalColumnWidth(string $input, int $wide, int $narrow): void
    {
        $root = ComputedFont::root([], Font::Courier);
        $length = LengthComparison::parse($input, true);
        self::assertInstanceOf(LengthCalculation::class, $length);
        $computed = $length->compute($root, $root, null);
        self::assertSame($wide, $computed->pixels(192));
        self::assertSame($narrow, $computed->pixels(188));
        self::assertSame($wide, $computed->pixels(192));
    }

    #[TestWith(['round(1.5px, .5px)'])]
    #[TestWith(['mod(1px, .75px)'])]
    #[TestWith(['rem(-1.5px, 1px)'])]
    #[TestWith(['round(19200.25px, 1px)'])]
    #[TestWith(['round(12px, .5px - 1px / 2)'])]
    public function testFractionalStepOperandsProduceWholePixelResults(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="text-indent:'.$input.'">A</p>');
    }

    #[TestWith(['abs(-1.5px)'])]
    #[TestWith(['max(.5px, 0px)'])]
    #[TestWith(['calc(.5px + .25px)'])]
    #[TestWith(['calc(round(1.5px, 1px) + .5px)'])]
    #[TestWith(['calc(.5px + round(2.5px, 1px))'])]
    public function testOnlyTheFinalLayoutLengthMustBeWhole(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(Length::PIXEL_ERROR);
        Pdf::html('<p style="text-indent:'.$input.'">A</p>');
    }

    public function testRoundingUsesThePageAndRootFonts(): void
    {
        $html = '<style>html {font:round(1.2em, 1px)/round(1.25em, 1px) Courier}'
            .'@page {font-size:round(1.2rem, 1px); @top-left {content:"A";font-size:round(1.2em, 1px)}}'
            .'</style>X';
        $flow = Flow::read($html, new Paper());
        self::assertSame(19, $flow->fontSizePx);
        self::assertSame(24, $flow->lineHeightPx);
        self::assertSame(28, $flow->marginsFor('', 0)['boxes']['top-left']['font-size']);
    }

    public function testRoundingKeysDistinguishFractions(): void
    {
        $font = ComputedFont::root([], Font::Courier);
        $keys = [];
        foreach (['.49px', '.5px', '.5%', '1px / 3', '1px / 4', '1% / 3', '1% / 4'] as $argument) {
            $width = LengthComparison::parse('round(10% + '.$argument.', 1px)', false);
            self::assertInstanceOf(LengthCalculation::class, $width);
            $key = iterator_to_array($width->compute($font, $font, null)->keys(), false);
            self::assertNotContains($key, $keys);
            $keys[] = $key;
        }
    }

    public function testRoundingAppliesTermAndDepthLimits(): void
    {
        $terms = str_repeat('.5px + ', 30).'.5px';
        $nested = str_repeat('calc(', 31).'.5px'.str_repeat(')', 31);
        foreach ([$terms, $nested] as $value) {
            self::assertNotNull(LengthComparison::parse('round('.$value.', 1px)', true));
        }
        foreach ([$terms.' + .5px', 'calc('.$nested.')'] as $value) {
            self::assertNull(LengthComparison::parse('round('.$value.', 1px)', true));
        }
    }

    public function testColumnsFitWholeCharactersOnEachSheet(): void
    {
        $path = __DIR__.'/../proof/fixtures/stepped-values-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        [$first, $second] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertContainsEquals(new Rectangle('ffff00', 20, 20, 120, 60), $first);
        self::assertContainsEquals(new Rectangle('ffff00', 20, 20, 168, 30), $second);
        self::assertSame(['Box 123456', 'ABC'], array_column($first, 'text'));
        self::assertSame(['Box 123456 ABC'], array_column($second, 'text'));
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['round(-1.500000000000000001)', -2])]
    #[TestWith(['round(-1.5)', -1])]
    #[TestWith(['round(1.499999999999999999)', 1])]
    #[TestWith(['round(1.5)', 2])]
    #[TestWith(['round(-5 / 3, -2 / 3) * 3', -4])]
    #[TestWith(['round(5 / 3, -2 / 3) * 3', 6])]
    public function testTheNearestMultipleWinsTiesTowardPositiveInfinity(string $input, int $expected): void
    {
        $value = CalculationParser::parse('calc('.$input.')', false);
        self::assertInstanceOf(LengthScale::class, $value);
        self::assertSame(1, $value->denominator);
        self::assertSame($expected, $value->numerator * $value->sign);
    }

    #[TestWith(['mod(-18px, 5px)', 2])]
    #[TestWith(['rem(-18px, 5px)', -3])]
    #[TestWith(['mod(18px, -5px)', -2])]
    #[TestWith(['rem(18px, -5px)', 3])]
    #[TestWith(['round(-15px, -10px)', -10])]
    #[TestWith(['round(up, -17px, -10px)', -10])]
    #[TestWith(['round(down, -17px, -10px)', -20])]
    #[TestWith(['round(to-zero, 17px, -10px)', 10])]
    #[TestWith(['calc(mod(-1 / 3, 1 / 2) * 12px)', 2])]
    #[TestWith(['calc(rem(1 / 3, -1 / 2) * 12px)', 4])]
    public function testSignedRemaindersAndNegativeSteps(string $input, int $expected): void
    {
        $length = LengthComparison::parse($input, false);
        self::assertInstanceOf(LengthCalculation::class, $length);
        self::assertSame($expected, $length->fontPixels(20, Font::Courier, 25, null));
    }

    #[TestWith(['round(up, 19200px, 19000px)'])]
    #[TestWith(['round(down, -19200px, 19000px)'])]
    #[TestWith(['round(10px, 0px)'])]
    #[TestWith(['mod(10px, 1em - 20px)'])]
    #[TestWith(['rem(10px, 10% - 10px)'])]
    public function testZeroStepsAndResultsOutsideThePixelRange(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="font-size:20px;width:100px;text-indent:'.$value.'">A</p>');
    }

    public function testExactFractionsAtTheIntegerLimit(): void
    {
        $half = intdiv(PHP_INT_MAX, 2);
        $one = new LengthScale();
        self::assertEquals(new LengthScale(0), (new LengthScale($half, PHP_INT_MAX))->stepped('nearest', $one));
        self::assertEquals($one, (new LengthScale($half + 1, PHP_INT_MAX))->stepped('nearest', $one));
        self::assertNull((new LengthScale(PHP_INT_MAX))->stepped('up', new LengthScale(2)));
        self::assertEquals(new LengthScale(PHP_INT_MAX), (new LengthScale(PHP_INT_MAX))->stepped('up', $one));
    }

    public function testEachRoundingStrategyUsesItsOwnWidthKey(): void
    {
        $root = ComputedFont::root([], Font::Courier);
        $keys = [];
        foreach (['nearest', 'up', 'down', 'to-zero'] as $strategy) {
            $width = LengthComparison::parse('round('.$strategy.', 90%, 12px)', true);
            self::assertInstanceOf(LengthCalculation::class, $width);
            $key = iterator_to_array($width->compute($root, $root, null)->keys(), false);
            self::assertNotContains($key, $keys);
            $keys[] = $key;
        }
    }

    public function testOnlyNumbersCanOmitTheStep(): void
    {
        self::assertInstanceOf(LengthScale::class, CalculationParser::parse('round(up, 1 / 2)', false));
        foreach (['round(1px)', 'round(up, 10%)', 'rem(2)', 'mod(1em)'] as $value) {
            self::assertNull(CalculationParser::parse($value, false), $value);
        }
    }

    public function testInvalidStepSyntax(): void
    {
        foreach (['round(0, 0)', 'round(1, 2 - 2)', 'mod(10, 0)', 'rem(10, -0)', 'round(left, 3, 2)',
            'round(up 1, 2)', 'round(up, 1px, 2)', 'round(2, 3, 4)', 'rem(1, 2, 3)', 'mod(1px, 2px, 3px)',
            'round(to-zero, 1%, 1)', 'rem(0, 1px)', 'mod(3px, 2)'] as $value) {
            self::assertNull(CalculationParser::parse($value, true), $value);
        }
    }
}
