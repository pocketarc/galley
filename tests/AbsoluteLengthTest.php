<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Length;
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
        foreach (['96px', '1in', '2.54CM', '25.4mm', '101.6Q', '72Pt', '6pc'] as $value) {
            yield [$value, 96];
        }
        foreach (['508cm', '5080mm', '20320q', '14400pt', '1200pc'] as $value) {
            yield [$value, 19200];
        }
        foreach (['0', '00', '.0', '0.00', '00.00', '0.00mm'] as $value) {
            yield [$value, 0];
        }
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
        foreach (['1cm', '10mm', '1Q', '10pt', '.01pc'] as $value) {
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
        self::assertNull(Length::parse('0.'.str_repeat('0', 1000).'1'));
        foreach (['12', '12 pt', '12pts', '12pc3pt', '12pxq', '25.4m', '1e2pt', '0unknown'] as $value) {
            self::assertNull(Length::parse($value), $value);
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
