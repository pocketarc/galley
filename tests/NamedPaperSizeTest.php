<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class NamedPaperSizeTest extends TestCase
{
    public function testUpstreamSheetsHaveTheExpectedDimensionsAndTextInBothOrientations(): void
    {
        $sheets = [
            new Paper(816, 1056, 96), new Paper(1056, 816, 96),
            new Paper(816, 1344, 96), new Paper(1344, 816, 96),
            new Paper(1056, 1632, 96), new Paper(1632, 1056, 96),
        ];
        $labels = ['letter', 'letter landscape', 'legal', 'legal landscape', 'ledger', 'ledger landscape'];

        foreach (['-print', '-print-ref'] as $suffix) {
            $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-page/page-size-010'.$suffix.'.html');
            self::assertIsString($html);
            $document = Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman);
            self::assertEquals($sheets, $document->papers);

            $pdf = $document->output();
            preg_match_all('~/MediaBox \[0 0 ([\d.]+ [\d.]+)\]~', $pdf, $boxes);
            self::assertSame([
                '612.00 792.00', '792.00 612.00', '612.00 1008.00',
                '1008.00 612.00', '792.00 1224.00', '1224.00 792.00',
            ], $boxes[1]);

            preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf, $streams);
            self::assertCount(6, $streams[1]);
            foreach ($streams[1] as $index => $stream) {
                self::assertStringContainsString('Tm <'.bin2hex('Page size: '.$labels[$index]).'> Tj', $stream);
                self::assertSame([7, 5, 7, 4, 5, 4][$index], substr_count($stream, ' Tj'));
            }
        }
    }

    public function testUpstreamPageSizeDescriptors(): void
    {
        $base = __DIR__.'/../proof/wpt/css/css-page/parsing/size-';
        $valid = file_get_contents($base.'valid.html');
        $invalid = file_get_contents($base.'invalid.html');
        self::assertIsString($valid);
        self::assertIsString($invalid);
        preg_match_all('/^\s*size: ([^;]+);/m', $valid, $sizes);
        preg_match_all('/^test_invalid_descriptor\("([^"]+)"\);/m', $invalid, $rejected);
        self::assertCount(14, $sizes[1]);
        self::assertCount(6, $rejected[1]);
        $dimensions = [
            '640px 480px' => [640, 480],
            '8.5in 11in' => [816, 1056],
            '3in 10in' => [288, 960],
            'auto' => [200, 300],
            'landscape' => [300, 200],
            'letter portrait' => [816, 1056],
            'legal landscape' => [1344, 816],
        ];
        $defaults = new Paper(200, 300, 0);
        foreach ($sizes[1] as $size) {
            if (isset($dimensions[$size])) {
                $paper = Pdf::html('<style>@page {size:'.$size.'}</style>X', $defaults)->paper;
                self::assertSame($dimensions[$size], [$paper->widthPx, $paper->heightPx], $size);
                unset($dimensions[$size]);
            } else {
                $rejected[1][] = $size;
            }
        }
        self::assertSame([], $dimensions);
        self::assertCount(13, $rejected[1]);
        foreach ($rejected[1] as $size) {
            try {
                Pdf::html('<style>@page {size:'.$size.'}</style>X', $defaults);
                self::fail($size);
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('size:'.$size, $error->getMessage());
            }
        }
    }

    public function testCalculatedSheetSizesAreBasedOnPageFontAndLineHeight(): void
    {
        $base = __DIR__.'/../proof/fixtures/calculated-page-size-';
        $html = file_get_contents($base.'print.html');
        $ref = file_get_contents($base.'ref.html');
        self::assertIsString($html);
        self::assertIsString($ref);
        $pdf = Pdf::html($html);
        self::assertSame(Pdf::html($ref)->output(), $pdf->output());
        self::assertEquals([
            new Paper(200, 120, 0, 12, 20, 12, 20),
            new Paper(240, 140, 0, 14, 24, 14, 24),
        ], $pdf->papers);
        self::assertStringContainsString('/MediaBox [0 0 150.00 90.00]', $pdf->output());
        self::assertStringContainsString('/MediaBox [0 0 180.00 105.00]', $pdf->output());
    }

    #[TestWith(['calc(2in + 1em) calc(3in - 8px)', 212, 280])]
    #[TestWith(['CALC(4in / 2 + 8PX)', 200, 200])]
    #[TestWith(['calc(8ch + 2rem) 120px', 128, 120])]
    #[TestWith(['2in calc(5lh + 1rlh)', 192, 140])]
    #[TestWith(['calc(8.5in - 1in)/**/calc(2 * 2in)', 720, 384])]
    #[TestWith(['calc(1.5px * 4 + 1in) calc(3pc + 12pt)', 102, 64])]
    public function testACalculatedSizeSetsBothAxesBeforeMargins(string $size, int $width, int $height): void
    {
        $html = '<style>@page {font:20px/24px Courier; size:'.$size.'; margin:0}</style>A';
        self::assertEquals(new Paper($width, $height, 0), Pdf::html($html)->paper);
    }

    public function testPaperQueriesExcludeCalculatedSizes(): void
    {
        $html = '<style>@page {size:calc(2in + 8px) 120px; margin:0}'
            .'@media (width:5in) { @page {size:calc(1em - 16px) !important; margin:10%} }</style>X';
        self::assertEquals(new Paper(200, 120, 0, 12, 20, 12, 20),
            Pdf::html($html, new Paper(480, 288, 0))->paper);
    }

    public function testPageSizeComparisonsUseTheWinningPageFont(): void
    {
        $html = '<style>@page {size:min(0px, 1em); size:min(12em, 240px); margin:0; font-size:24px}'
            .'@page :first {font-size:max(1rem, 12px)} p + p {break-before:page}</style><p>A</p><p>B</p>';
        self::assertEquals([new Paper(192, 192, 0), new Paper(240, 240, 0)], Pdf::html($html)->papers);
    }

    public function testOnlyTheWinningSheetSizeMustBePositive(): void
    {
        $html = '<style>@page {size:calc(1em - 16px); size:calc(1in + 4px); margin:0}'
            .'@page :left {size:calc(2px - 1em)}</style>A';
        self::assertEquals(new Paper(100, 100, 0), Pdf::html($html)->paper);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Each length in the page size descriptor must resolve to a positive pixel value.');
        Pdf::html($html.'<p style="break-before:page">B</p>');
    }

    #[TestWith(['calc(1em - 16px)'])]
    #[TestWith(['calc(1px - 2px) 2in'])]
    #[TestWith(['2in calc(0px)'])]
    #[TestWith(['min(1in, 0px)'])]
    #[TestWith(['2in max(-1px, -1em)'])]
    public function testNonpositiveSheetSizesCannotBeRepairedByChangingTheContentWidth(string $size): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Each length in the page size descriptor must resolve to a positive pixel value.');
        Pdf::html('<style>@page {size:'.$size.'; width:200px; height:100px; margin:0}</style>A');
    }

    public function testOrientationCanComeFirstAndKeepsMarginsOnTheirOriginalEdges(): void
    {
        $paper = new Paper(300, 200, 0, 8, 12, 16, 20);
        $html = '<style>@page { size: PoRtRaIt/**/LeTtEr } @page :first { size: LANDSCAPE LEDGER }</style>'
            .'<p>A</p><p style="break-before: page">B</p>';
        self::assertEquals([
            new Paper(1632, 1056, 0, 8, 12, 16, 20),
            new Paper(816, 1056, 0, 8, 12, 16, 20),
        ], Pdf::html($html, $paper)->papers);
    }

    public function testPercentagesUseTheWinningOrientedSizeEvenInAMediaQuery(): void
    {
        $html = '<style>@page { size: letter } @page :first { size: legal landscape }'
            .'@media (width: 5in) { @page :first { size: ledger !important; margin: 12.5%; width: 50% } }'
            .'</style>Text';
        self::assertEquals(new Paper(1008, 816, 0, 102, 168, 102, 168),
            Pdf::html($html, new Paper(480, 288, 48))->paper);
    }

    public function testSizeCascadesAsOneProperty(): void
    {
        $paper = new Paper(480, 288, 12);
        $html = '<style>@page { size: landscape legal; size: letter } @page :first { size: auto }'
            .'@page :right { size: ledger portrait !important }</style>'
            .'<p>A</p><p style="break-before: page">B</p>';
        self::assertEquals([new Paper(1056, 1632, 12), new Paper(816, 1056, 12)], Pdf::html($html, $paper)->papers);
    }

    #[DataProvider('invalidSizes')]
    public function testInvalidSizesFailEvenOnUnusedPages(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@page Unused { size: '.$value.' }</style>Text');
    }

    public static function invalidSizes(): iterable
    {
        foreach (['min(0%, 1in)', 'max(1vw, 2in)', 'clamp(1in, 2in, 3in) auto', 'min(2in)max(2in)',
            'calc(10% + 2in)', 'calc(1in + 0%)', 'calc(0vw + 20px)', '10px calc(1dvh + 20px)',
            'calc(1in/**/+ 20px)', 'calc(1in -/**/20px)', 'calc(10px * 20px)', 'calc(1in + 0)', 'calc(2in / 0)',
            'calc(1in) auto', 'letter calc(1px)', 'calc(2in) portrait', 'calc(1in) calc(2in) calc(3in)',
            'letter letter', 'legal ledger', 'auto legal', 'ledger auto', 'letter 8in', '10px letter',
            'letter landscape portrait', 'landscape letter landscape', 'legal landscape 1in', 'landscapelegal',
            'landscape portrait', 'legal wide', 'A4', 'tabloid', '"ledger"'] as $value) {
            yield [$value];
        }
    }
}
