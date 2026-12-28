<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class PageGeometryTest extends TestCase
{
    #[DataProvider('rootCases')]
    public function testPageMarginsInheritRootValuesOnEverySheet(string $name, string $rectangle): void
    {
        $pdf = $this->upstream('page-context-inherits-from-root-'.$name);
        self::assertStringContainsString('/MediaBox [0 0 300.00 150.00]', $pdf);
        foreach ($this->twoPageStreams($pdf) as $stream) {
            self::assertSame(1, substr_count($stream, ' re f'));
            self::assertStringContainsString("0.000000 0.501961 0.000000 rg\n".$rectangle.' re f', $stream);
            self::assertStringNotContainsString(' Tj', $stream);
        }
    }

    public static function rootCases(): iterable
    {
        foreach (['em-rem-print', 'rem-print', 'font-size-001-print', 'custom-property-print', '001-print-ref'] as $name) {
            yield [$name, '30.00 15.00 240.00 120.00'];
        }
        foreach (['font-size-002-print', '002-print-ref'] as $name) {
            yield [$name, '60.00 30.00 180.00 90.00'];
        }
    }

    public function testInheritedPageMarginsAndRootMarginsBothInsetTheBody(): void
    {
        foreach (['page-margin-006-print', 'page-margin-006-print-ref'] as $file) {
            $pdf = $this->upstream($file);
            self::assertStringContainsString('/MediaBox [0 0 432.00 432.00]', $pdf);
            [$first, $second] = $this->twoPageStreams($pdf);
            foreach ([$first, $second] as $stream) {
                self::assertSame(2, substr_count($stream, ' re f'));
                self::assertStringContainsString("1.000000 1.000000 0.000000 rg\n36.00 36.00 360.00 360.00 re f", $stream);
            }
            $cyan = "0.000000 1.000000 1.000000 rg\n";
            self::assertStringContainsString($cyan.'72.00 315.00 288.00 45.00 re f', $first);
            self::assertStringContainsString($cyan.'72.00 381.00 288.00 15.00 re f', $second);
        }
    }

    public function testExplicitPageAreasResizeTheSheetAndPreserveBothMargins(): void
    {
        foreach (['013-print', '014-print', '013-print-ref', '014-print-ref'] as $name) {
            $pdf = $this->upstream('page-size-'.$name);
            self::assertStringContainsString('/MediaBox [0 0 225.00 300.00]', $pdf);
            $streams = $this->twoPageStreams($pdf);
            self::assertSame(1, substr_count($streams[0], ' re f'));
            self::assertStringContainsString("1.000000 1.000000 0.000000 rg\n37.50 37.50 150.00 225.00 re f", $streams[0]);
            self::assertStringNotContainsString(' re f', $streams[1]);
            foreach ($streams as $index => $stream) {
                self::assertStringContainsString('37.50 252.00 Tm', $stream);
                preg_match_all('/<([0-9a-f]*)> Tj/', $stream, $lines);
                self::assertSame($index === 0
                    ? 'This page should have a yellow background. Page margins should be 50px on each side.'
                    : 'Second page. Nothing else here.', hex2bin(implode('', $lines[1])));
            }
        }
    }

    public function testAsymmetricMarginsPositionTextAndBothKindsOfBackground(): void
    {
        $html = '<style>@page { size: 108px 80px; margin: 10px 20px 30px 40px } body { background: red }</style>'
            .'<div style="background:blue">12345678901</div>';
        $pdf = Pdf::html($html);
        $paper = $pdf->paper;
        self::assertNull($paper->marginPx);
        self::assertSame([10, 20, 30, 40], [$paper->marginTopPx, $paper->marginRightPx,
            $paper->marginBottomPx, $paper->marginLeftPx]);
        self::assertSame([48, 40], [$paper->printableWidthPx, $paper->printableHeightPx]);
        [$first, $second] = $this->twoPageStreams($pdf->output());
        foreach ([$first, $second] as $stream) {
            self::assertSame(2, substr_count($stream, ' re f'));
            self::assertStringContainsString("1.000000 0.000000 0.000000 rg\n30.00 22.50 36.00 30.00 re f", $stream);
        }
        self::assertStringContainsString("0.000000 0.000000 1.000000 rg\n30.00 22.50 36.00 30.00 re f", $first);
        self::assertStringContainsString("0.000000 0.000000 1.000000 rg\n30.00 37.50 36.00 15.00 re f", $second);
        self::assertStringContainsString('30.00 42.00 Tm <3132333435>', $first);
        self::assertStringContainsString('30.00 27.00 Tm <3637383930>', $first);
        self::assertStringContainsString('30.00 42.00 Tm <31>', $second);
    }

    public function testSharedLengthsDiscardInsignificantZerosDuringParsing(): void
    {
        $zeros = str_repeat('0', 5000);
        $text = str_repeat('<p>Test</p>', 500);
        $expected = Pdf::html('<style>p { width: 100px }</style>'.$text)->output();
        foreach (['100px' => '100.'.$zeros.'px', '6.25em' => '6.25'.$zeros.'em'] as $short => $long) {
            self::assertEquals(Length::parse($short), Length::parse($long));
            self::assertSame($expected, Pdf::html('<style>p { width: '.$long.' }</style>'.$text)->output());
        }
    }

    public function testSharedPercentageUsesTheCorrectBasisOnEachSide(): void
    {
        $html = '<style>@page { size: 400px 200px; margin: 12.5% }</style>Text';
        self::assertEquals(new Paper(400, 200, 0, 25, 50, 25, 50), Pdf::html($html)->paper);
    }

    public function testEachMarginCascadesIndependentlyBeforeResolvingItsPercentage(): void
    {
        $html = '<style>@page { margin-left: 7px !important; margin: 10% 5% 15%; margin-top: 12.5% }'
            .'@media print { @page { size: 400px 200px; margin-right: 2em } }</style>'
            .'Text<style>:root { font-size: 10px }</style>';
        self::assertEquals(new Paper(400, 200, 0, 25, 20, 30, 7), Pdf::html($html)->paper);
        $html .= '<style>@page { margin: 5% 2.5% !important }</style>';
        self::assertSame(10, Pdf::html($html)->paper->marginPx);
    }

    public function testUnspecifiedSidesKeepTheirPaperDefaultsAndAutoCancelsAContentSize(): void
    {
        $paper = new Paper(200, 100, 8, marginTopPx: 5, marginLeftPx: 12);
        $html = '<style>@page { width: 100px; height: 60px; margin-right: 10% } @page { height: auto }</style>Text';
        self::assertEquals(new Paper(132, 100, 8, 5, 20, 8, 12), Pdf::html($html, $paper)->paper);
        self::assertSame(180, $paper->printableWidthPx);
        self::assertSame(87, $paper->printableHeightPx);
    }

    public function testRootFontScalesTextWrappingBaselinesAndPageBreaks(): void
    {
        $html = '<html style="font-size: 20px"><style>@page { size: 3em 2.5rem; margin: 0 }'
            .':root { font-size: 8px }</style>12345678901</html>';
        $pdf = Pdf::html($html);
        self::assertEquals(new Paper(60, 50, 0), $pdf->paper);
        self::assertStringContainsString('/Type /Pages /Count 2 ', $pdf->output());
        self::assertSame(3, substr_count($pdf->output(), '/F1 15.00 Tf'));
        self::assertStringContainsString('0.00 24.00 Tm <3132333435>', $pdf->output());
        self::assertStringContainsString('0.00 5.25 Tm <3637383930>', $pdf->output());
        self::assertStringContainsString('0.00 24.00 Tm <31>', $pdf->output());
    }

    public function testRelativeRootSizesUseTheInitialSizeForEveryFont(): void
    {
        foreach (Font::cases() as $font) {
            $render = static fn (string $size) => Pdf::html('<style>@page { size: 6em 3rem; margin: .25em }'
                .':root { font-size: '.$size.' }</style>Some text that wraps.', font: $font)->output();
            $expected = $render('20px');
            foreach (['125%', '1.25em', '1.25rem'] as $size) {
                self::assertSame($expected, $render($size));
            }
        }
    }

    public function testLineHeightRoundsUpAndBaselineRoundsToTheNearestPixel(): void
    {
        $html = '<style>:root { font-size: 13px } @page { size: 100px 34px; margin: 0 }</style>'
            .'<p>A</p><p>B</p><p>C</p>';
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString('/Type /Pages /Count 2 ', $pdf);
        self::assertStringContainsString('0.00 17.25 Tm <41>', $pdf);
        self::assertStringContainsString('0.00 4.50 Tm <42>', $pdf);
        self::assertStringContainsString('0.00 17.25 Tm <43>', $pdf);
    }

    public function testSmallestSheetCanContainASmallerPrintableArea(): void
    {
        $style = '<style>:root { font-size: 1px }</style>';
        $pdf = Pdf::html($style.'X', new Paper(4, 4, 1))->output();
        self::assertStringContainsString('/MediaBox [0 0 3.00 3.00]', $pdf);
        self::assertSame($pdf, Pdf::html($style.'<style>@page { size: 4px; margin: 1px }</style>X')->output());
        $html = '<style>@page { width: 2px; height: 2px; margin: 1px }</style>X';
        self::assertSame($pdf, Pdf::html($style.$html)->output());
    }

    public function testSheetDimensionsCanReachTheLimitIncludingMargins(): void
    {
        $pdf = Pdf::html('Text', new Paper(19200, 19200, 1))->output();
        self::assertStringContainsString('/MediaBox [0 0 14400.00 14400.00]', $pdf);
        self::assertSame($pdf, Pdf::html('<style>@page { size: 200in; margin: 1px }</style>Text')->output());
        $html = '<style>@page { width: 19198px; height: 19198px; margin: 1px }</style>Text';
        self::assertSame($pdf, Pdf::html($html)->output());
    }

    #[DataProvider('invalidSheetSizes')]
    public function testPaperRejectsInvalidSheetSizesBeforeLayout(int $width, int $height): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Paper($width, $height, 1);
    }

    public static function invalidSheetSizes(): iterable
    {
        yield [3, 4];
        yield [4, 3];
        yield [19201, 100];
        yield [100, 19201];
        yield [PHP_INT_MAX, 100];
        yield [100, PHP_INT_MAX];
    }

    #[DataProvider('invalidMargins')]
    public function testPaperRejectsNegativeSidesAndEmptyPrintableAreas(int $top, int $right, int $bottom, int $left): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Paper(200, 100, 0, $top, $right, $bottom, $left);
    }

    public static function invalidMargins(): iterable
    {
        yield [0, -1, 0, 0];
        yield [0, 90, 0, 110];
        yield [30, 0, 71, 0];
    }

    public function testViewportUnitsUseTheFinalPrintableAreaEvenInNestedBlocks(): void
    {
        $html = '<style>p { width: 50vw; min-height: 50vh; padding: 0 1em; margin-left: .5rem; '
            .'border: .1em solid green; background: yellow } @page { size: 400px 200px; margin: 10%; width: 50% }'
            .':root { font-size: 10px }</style><div style="width: 140px"><p>Hello</p></div>';
        $pixels = '<style>:root { font-size: 10px }</style><div style="width: 140px"><p style="width:100px; '
            .'min-height:80px; padding:0 10px; margin-left:5px; border:1px solid green; background:yellow">Hello</p></div>';
        self::assertSame(Pdf::html($pixels, new Paper(280, 200, 0, 20, 40, 20, 40))->output(), Pdf::html($html)->output());
    }

    public function testMediaQueriesUseInitialFontMetricsBeforeTheCascade(): void
    {
        $html = '<style>:root { font-size: 20px } @media (width: 51em) and (height: 66rem) {'
            .'@page { margin: 1em } }</style>Text';
        self::assertSame(20, Pdf::html($html)->paper->marginPx);
    }

    #[DataProvider('invalidGeometry')]
    public function testInvalidPageGeometryIsRejected(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p>Text</p>');
    }

    public static function invalidGeometry(): iterable
    {
        yield [':root { font-size: 1px } @page { size: 1px 2px; margin: 0 }'];
        yield [':root { font-size: 1px } @page { size: 3px 4px; margin: 0 }'];
        yield [':root { font-size: 1px } @page { size: 4px 3px; margin: 0 }'];
        yield [':root { font-size: 1px } @page { width: 1px; margin: 1px }'];
        yield ['@page { margin: 0 1px 2px 3px 4px }'];
        yield ['@page { margin-top: 1px 2px }'];
        yield ['@page { margin: -1% }'];
        yield ['@page { margin: 50% 0 }'];
        yield ['@page { size: 400px 201px; margin: 10% 0 }'];
        yield ['@page { size: 50% }'];
        yield ['@page { margin: 1vw }'];
        yield ['@page { width: 19199px; margin: 1px }'];
        yield ['@page { height: 19199px; margin: 1px }'];
        yield ['@page { height: 0 }'];
        yield ['@page { width: 0.1% }'];
        yield [':root { font-size: 0 }'];
        yield [':root { font-size: 80% }'];
        yield [':root { font-size: 1vh }'];
        yield ['body { font-size: 0% }'];
        yield ['p { font-size: 0.1em }'];
        yield ['p { height: .1vh }'];
        yield ['p { padding-left: 0.1000000000000001em }'];
        yield ['p { width: 999999999999999999999vw }'];
    }

    private function twoPageStreams(string $pdf): array
    {
        self::assertStringContainsString('/Type /Pages /Count 2 ', $pdf);
        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf, $streams);
        self::assertCount(2, $streams[1]);

        return $streams[1];
    }

    private function upstream(string $name): string
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-page/'.$name.'.html');
        self::assertIsString($html);

        return Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman)->output();
    }
}
