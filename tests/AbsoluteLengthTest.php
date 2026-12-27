<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\CalculationParser;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\LengthScale;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class AbsoluteLengthTest extends TestCase
{
    #[DataProvider('absoluteLengths')]
    public function testAbsoluteLengthsAreIndependentOfTheFontAndPaper(string $value, int $pixels): void
    {
        $length = Length::parse($value);
        self::assertNotNull($length);
        self::assertSame($pixels, $length->resolve(23, 501, new Paper()));
        self::assertSame($pixels === 0, $length->isZero());
    }

    public static function absoluteLengths(): iterable
    {
        foreach (['96px', '1in', '2.54CM', '25.4mm', '101.6Q', '72Pt', '6pc', '9.6e1px', '2.54E+0cm', '72e0pt', '.6e1pc', '1016e-1Q'] as $value) {
            yield [$value, 96];
        }
        foreach (['508cm', '5080mm', '20320q', '14400pt', '1200pc'] as $value) {
            yield [$value, 19200];
        }
        yield ['0.00mm', 0];
        yield ['.079375cm', 3];
        yield ['.79375mm', 3];
        yield ['3.175q', 3];
        yield ['.75pt', 1];
        yield ['.0625pc', 1];
        yield ['12.7'.str_repeat('0', 5000).'mm', 48];
    }

    #[DataProvider('invalidLengths')]
    public function testInvalidAbsoluteLengthsFailEvenInInactiveRules(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        Pdf::html('<style>@media screen { p { width: '.$value.' } }</style><p>Text</p>');
    }

    public static function invalidLengths(): iterable
    {
        foreach (['1cm', '10mm', '1Q', '10pt', '.01pc', '1e2pt', '9.60000000000000001e1px', '2.53999999999999999e0cm', '1.9201e4px'] as $value) {
            yield [$value];
        }
        foreach (['508.079375cm', '5080.79375mm', '20323.175Q', '14400.75pt', '1200.0625pc'] as $value) {
            yield [$value];
        }
        yield ['2.54000000000000001cm'];
        yield ['11.99999999999999999pt'];
        yield [str_repeat('9', 100).'mm'];
    }

    public function testOnlyRecognizedUnitsCanFollowTheNumber(): void
    {
        foreach (['12', '12 pt', '12pts', '12pc3pt', '12pxq', '25.4m', '1e+pt', '0unknown'] as $value) {
            self::assertNull(Length::parse($value), $value);
        }
    }

    public function testFixedColumnRenderingWithScientificNotation(): void
    {
        $path = __DIR__.'/../proof/fixtures/length-exponents-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $paper = new Paper(480, 288, 48);
        $pdf = Pdf::html($html, $paper);
        self::assertEquals([new Paper(232, 100, 20)], $pdf->papers);
        self::assertSame(Pdf::html($reference, $paper)->output(), $pdf->output());
    }

    public function testOriginalDigitsArePreservedWithExponents(): void
    {
        $zeros = str_repeat('0', 5000);
        foreach (['.'.$zeros.'96e5002', '96'.$zeros.'e-5000', '9.6e+'.$zeros.'1'] as $value) {
            self::assertSame(96, Length::parse($value.'px')?->resolve());
            self::assertEquals(new LengthScale(96), CalculationParser::parse('calc('.$value.')', false));
        }
    }

    #[TestWith(['1e-18', 1, 1000000000000000000])]
    #[TestWith(['.125E+1', 5, 4])]
    #[TestWith(['+12345e-4', 2469, 2000])]
    #[TestWith(['1e+1 / 2E2', 1, 20])]
    #[TestWith(['1.000000000000000001e0 - 1', 1, 1000000000000000000])]
    public function testExactFractionsArePreservedWithScientificNotation(string $value, int $numerator, int $denominator): void
    {
        $result = CalculationParser::parse('calc('.$value.')', false);
        self::assertEquals(new LengthScale($numerator, $denominator), $result);
    }

    public function testFontUnitsRemainIntactWithExponents(): void
    {
        foreach (['em', 'ex', 'rem', 'ch', 'cap', 'lh', 'vw', 'vmin'] as $unit) {
            $length = Length::parse('1'.$unit, viewport: true);
            self::assertNotNull($length);
            self::assertSame($length->key(), Length::parse('1e0'.$unit, viewport: true)?->key());
            self::assertEquals(new LengthScale(0), CalculationParser::parse('sign(10e-1'.$unit.' - 1'.$unit.')', true));
        }
    }

    #[TestWith(['1epx'])]
    #[TestWith(['1e+px'])]
    #[TestWith(['1e-2.5px'])]
    #[TestWith(['1.e2px'])]
    #[TestWith(['1e2e3px'])]
    #[TestWith(['1e--2px'])]
    #[TestWith(['1e+ 2px'])]
    #[TestWith(['1e/**/2px'])]
    #[TestWith(['calc(1e-2px+ 1px)'])]
    #[TestWith(['calc(1e2px / 0e999)'])]
    #[TestWith(['calc(1e1px + 1e-1)'])]
    public function testInvalidExponentsAreRejectedInInactiveRules(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {p {width:'.$value.'}}</style>X');
    }

    public function testNonzeroValuesRemainNonzeroWithLargeExponents(): void
    {
        foreach (['1000000000', str_repeat('9', 5000)] as $magnitude) {
            foreach (['+', '-'] as $sign) {
                $value = '1e'.$sign.$magnitude;
                self::assertNull(Length::parse($value.'px'));
                self::assertNull(CalculationParser::parse('calc('.$value.')', false));
                self::assertNull(CalculationParser::parse('calc(1px / '.$value.')', false));
            }
        }
    }

    #[TestWith(['0e2'])]
    #[TestWith(['0.0'])]
    #[TestWith(['.0e-1'])]
    #[TestWith(['00E+0'])]
    public function testZeroLengthsWithoutUnitsAreAccepted(string $value): void
    {
        self::assertSame(0, Length::parse($value)?->resolve());
        self::assertNull(Length::parse('1'.$value));
    }

    public function testPrecisionLimitsForUnitlessFactors(): void
    {
        foreach (['1e-19', '1e19', '1.2345678901234567891e0'] as $value) {
            self::assertNull(CalculationParser::parse('calc('.$value.')', false));
        }
        self::assertEquals(new LengthScale(1), CalculationParser::parse('calc(1e-18 * 1e18)', false));
    }

    public function testBinaryOperatorsRemainIntactWithSignedExponents(): void
    {
        $style = 'font:2E1px/1.5e+0 Courier; width:calc(1.2e2px - 2e+1px); word-spacing:-2e0px';
        $fixed = 'font:20px/30px Courier; width:100px; word-spacing:-2px';
        self::assertSame(
            Pdf::html('<p style="'.$fixed.'">A B C D E</p>')->output(),
            Pdf::html('<p style="'.$style.'">A B C D E</p>')->output(),
        );
    }

    public function testZeroRemainsZeroWithLongExponents(): void
    {
        $exponent = str_repeat('9', 5000);
        foreach (['0e+'.$exponent, '.000E-'.$exponent] as $value) {
            self::assertSame(0, Length::parse($value.'px')?->resolve());
            self::assertEquals(new LengthScale(0), CalculationParser::parse('calc('.$value.')', false));
        }
    }

    public function testPrintUnitsSetSheetSizeTextPositionsAndBorderWidths(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/absolute-lengths-print.html');
        self::assertIsString($html);
        $document = Pdf::html($html, new Paper(480, 288, 48));
        self::assertEquals([new Paper(288, 192, 0, 24, 12, 24, 12)], $document->papers);

        $pdf = $document->output();
        self::assertStringContainsString('/MediaBox [0 0 216.00 144.00]', $pdf);
        self::assertStringContainsString('9.00 124.50 159.00 1.50 re f', $pdf);
        self::assertStringContainsString('/F1 15.00 Tf 1 0 0 1 16.50 111.00 Tm <'.bin2hex('Invoice 12345678 ').'> Tj', $pdf);
        self::assertStringContainsString('16.50 92.25 Tm <'.bin2hex('Payment due').'> Tj', $pdf);
    }
}
