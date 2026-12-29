<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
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
        foreach (['letter letter', 'legal ledger', 'auto legal', 'ledger auto', 'letter 8in', '10px letter',
            'letter landscape portrait', 'landscape letter landscape', 'legal landscape 1in', 'landscapelegal',
            'landscape portrait', 'legal wide', 'A4', 'tabloid', '"ledger"'] as $value) {
            yield [$value];
        }
    }
}
