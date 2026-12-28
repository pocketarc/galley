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

    public function testMetricPaperMatchesTheUpstreamReferenceInBothOrientations(): void
    {
        $sizes = [
            'a5' => [148, 210], 'a4' => [210, 297], 'a3' => [297, 420],
            'b5' => [176, 250], 'b4' => [250, 353], 'jis-b5' => [182, 257], 'jis-b4' => [257, 364],
        ];
        $sheets = [];
        foreach ($sizes as $name => [$width, $height]) {
            $sheets[] = [$name, $width, $height];
            $sheets[] = [$name.' landscape', $height, $width];
        }

        foreach (['-print', '-print-ref'] as $suffix) {
            $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-page/page-size-011'.$suffix.'.html');
            self::assertIsString($html);
            $pdf = Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman);
            self::assertCount(14, $pdf->papers);
            $output = $pdf->output();
            self::assertSame(14, preg_match_all('~/MediaBox \[0 0 ([\d.]+ [\d.]+)\]~', $output, $boxes));
            self::assertSame(14, preg_match_all('/^stream\n(.*?)endstream$/ms', $output, $streams));
            foreach ($sheets as $index => [$label, $width, $height]) {
                $paper = $pdf->papers[$index];
                self::assertSame(38, $paper->marginPx);
                self::assertEqualsWithDelta($width, $paper->widthPt * 25.4 / 72, 0.000001);
                self::assertEqualsWithDelta($height, $paper->heightPt * 25.4 / 72, 0.000001);
                self::assertSame(sprintf('%.6F %.6F', $width * 72 / 25.4, $height * 72 / 25.4), $boxes[1][$index]);
                self::assertStringContainsString('<'.bin2hex('Page size: '.$label).'> Tj', $streams[1][$index]);
            }
        }
    }

    #[TestWith(['A4', '10mm'])]
    #[TestWith(['portrait a4', '1cm'])]
    #[TestWith(['a\34  portrait', '40Q'])]
    #[TestWith(['210mm 297mm', '1e1mm'])]
    #[TestWith(['21cm 29.7cm', '1\63 m'])]
    #[TestWith(['840Q 1188Q', '4e1Q'])]
    public function testMetricSheetAndMarginUnitsMatchA4(string $size, string $margin): void
    {
        $pdf = Pdf::html('<style>@page { size:'.$size.'; margin:'.$margin.' }</style>X');
        $paper = $pdf->paper;
        self::assertSame([794, 1123, 38], [$paper->widthPx, $paper->heightPx, $paper->marginPx]);
        self::assertSame([718, 1047], [$paper->printableWidthPx, $paper->printableHeightPx]);
        self::assertStringContainsString('/MediaBox [0 0 595.275591 841.889764]', $pdf->output());
    }

    public function testMetricAndPixelSheetsCanShareLayoutDimensionsButDifferInPrint(): void
    {
        $html = '<style>@page{size:A4;margin:10mm}@page :left{size:794px 1123px}p+p{break-before:page}</style>'
            .'<p>One</p><p>Two</p><p>Three</p>';
        $pdf = Pdf::html($html);
        self::assertSame([794, 794, 794], array_column($pdf->papers, 'widthPx'));
        self::assertSame([595.275591, 595.5, 595.275591], array_column($pdf->papers, 'widthPt'));
        self::assertSame(2, substr_count($pdf->output(), '/MediaBox'));
        self::assertStringContainsString('/MediaBox [0 0 595.50 842.25] /StructParents 1', $pdf->output());
    }

    public function testMetricSheetLimitsChangeOnlyTheConstrainedAxis(): void
    {
        $html = '<style>@page{size:A4;margin:0;max-width:300px}</style>X';
        self::assertStringContainsString('/MediaBox [0 0 225.00 841.889764]', Pdf::html($html)->output());
    }

    public function testReusingMetricPaperPreservesItsPhysicalSizeAndSwapsAxesForLandscape(): void
    {
        $paper = Pdf::html('<style>@page{size:A4;margin:10mm}</style>X')->paper;
        self::assertEquals($paper, Pdf::html('X', $paper)->paper);
        $pdf = Pdf::html('<style>@page{size:landscape}</style>X', $paper);
        self::assertSame([1123, 794], [$pdf->paper->widthPx, $pdf->paper->heightPx]);
        self::assertStringContainsString('/MediaBox [0 0 841.889764 595.275591]', $pdf->output());
        self::assertEquals($pdf->paper, Pdf::html('<style>@page{size:landscape A4;margin:10mm}</style>X')->paper);
    }

    #[TestWith([4, 2.99])]
    #[TestWith([794, 612.0])]
    #[TestWith([19200, 14400.01])]
    #[TestWith([794, INF])]
    #[TestWith([794, NAN])]
    public function testInconsistentSheetDimensionsAreRejected(int $pixels, float $points): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Paper($pixels, 100, 0, widthPt: $points);
    }

    #[TestWith(['width:210mm'])]
    #[TestWith(['margin:10mm'])]
    #[TestWith(['padding:1cm'])]
    public function testMetricPageUnitsDoNotChangeBlockLengthRules(string $declaration): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@page{size:A4;margin:10mm}p{'.$declaration.'}</style><p>X</p>');
    }

    public function testMetricPageVariablesSetTheSheetMarginsAndPadding(): void
    {
        $html = '<style>@page{--sheet:A4;--gap:1cm;size:var(--sheet);margin:var(--gap);padding:2mm 3mm;'
            .'@top-center{content:counter(page)}}</style>Test';
        $pdf = Pdf::html($html);
        $paper = $pdf->paper;
        self::assertSame([38, 8, 11], [$paper->marginPx, $paper->paddingTopPx, $paper->paddingLeftPx]);
        self::assertSame([49, 46], [$paper->printableLeftPx, $paper->printableTopPx]);
        self::assertStringContainsString('1 0 0 1 0 -0.360236 cm', $pdf->output());
        self::assertStringContainsString('<31> Tj', $pdf->output());
    }

    public function testRotatedMetricSheetsKeepTheBackgroundAndBookmarkAtThePageEdge(): void
    {
        $pdf = Pdf::html('<style>@page{size:A4;margin:0;background:navy;page-orientation:rotate-left}</style><h1>Title</h1>');
        self::assertSame([1123, 794], [$pdf->paper->displayWidthPx, $pdf->paper->displayHeightPx]);
        $output = $pdf->output();
        self::assertStringContainsString('/Rotate 270', $output);
        self::assertStringContainsString('1 0 0 1 0 -0.360236 cm', $output);
        self::assertStringContainsString('0.00 0.360236 595.275591 841.889764 re f', $output);
        self::assertStringContainsString('/XYZ 595.28 841.89 null', $output);
    }

    #[TestWith(['99.4999999px', 99, 74.624999])]
    #[TestWith(['99.5px', 100, 74.625])]
    #[TestWith(['99.5000001px', 100, 74.625])]
    #[TestWith(['8.27in', 794, 595.44])]
    #[TestWith(['11.69in', 1122, 841.68])]
    #[TestWith(['3.35e0in', 322, 241.2])]
    #[TestWith(['36ch', 320, 240.192])]
    #[TestWith(['36rch', 346, 259.2])]
    #[TestWith(['5.1em', 82, 61.2])]
    #[TestWith(['10.23lh', 205, 153.45])]
    #[TestWith(['5.1rem', 82, 61.2])]
    #[TestWith(['10.23rlh', 205, 153.45])]
    public function testDirectPageLengthsMatchCalculations(string $length, int $pixels, float $points): void
    {
        $render = static fn (string $size) => Pdf::html('<style>@page{size:'.$size.';margin:0;font:16px/20px Helvetica}</style>A');
        $direct = $render($length);
        $calculated = $render('calc('.$length.')');
        self::assertSame([$pixels, $pixels], [$direct->paper->widthPx, $direct->paper->heightPx]);
        self::assertSame([$points, $points], [$direct->paper->widthPt, $direct->paper->heightPt]);
        self::assertEquals($calculated->paper, $direct->paper);
        self::assertSame($calculated->output(), $direct->output());
    }

    public function testFractionalPageLengthsMatchTheCardReference(): void
    {
        $path = __DIR__.'/../proof/fixtures/fractional-card-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $pdf = Pdf::html($html);
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
        self::assertSame([322, 320], array_column($pdf->papers, 'widthPx'));
        self::assertSame([206, 160], array_column($pdf->papers, 'heightPx'));
        self::assertSame([292, 286], array_column($pdf->papers, 'printableWidthPx'));
        self::assertSame([10, 9], array_column($pdf->papers, 'marginPx'));
        self::assertSame([5, 8], array_column($pdf->papers, 'paddingLeftPx'));
        self::assertStringContainsString('/MediaBox [0 0 241.20 154.80]', $pdf->output());
        self::assertStringContainsString('/MediaBox [0 0 240.192000 120.00]', $pdf->output());
    }

    public function testPageSpacingRoundsAfterResolvingThePageFont(): void
    {
        $css = '@page{margin:.1em;padding:.125lh;font:12px/20px Courier}@page:left{font:16px/25px Courier}';
        $html = '<style>'.$css.'p+p{break-before:page}</style><p>A</p><p>B</p>';
        $pdf = Pdf::html($html);
        self::assertSame([1, 2], array_column($pdf->papers, 'marginPx'));
        self::assertSame([3, 3], array_column($pdf->papers, 'paddingBottomPx'));
        $calculated = str_replace(['.1em', '.125lh'], ['calc(.1em)', 'calc(.125lh)'], $html);
        self::assertSame(Pdf::html($calculated)->output(), $pdf->output());

        foreach (['1.00000000000000001lh' => 20, '1.02499999999999999lh' => 20, '1.025lh' => 21] as $length => $expected) {
            $direct = Pdf::html('<style>@page{margin:'.$length.'}</style>X');
            self::assertSame($expected, $direct->paper->marginPx);
            self::assertSame(Pdf::html('<style>@page{margin:calc('.$length.')}</style>X')->output(), $direct->output());
        }
    }

    public function testFractionalInchesRemainDistinctInMediaQueries(): void
    {
        $paper = Pdf::html('<style>@page{size:8.5000000000000001in 11in;margin:0}</style>X')->paper;
        self::assertSame([816, 612.0], [$paper->widthPx, $paper->widthPt]);
        $html = '<style>@media (width:8.5000000000000001in){@page{margin:10px}}'
            .'@media (width > 8.5in){@page{padding:4px}}@media (width:8.5in){@page{margin:20px}}</style>A';
        $reused = Pdf::html($html, $paper)->paper;
        self::assertSame(10, $reused->marginPx);
        self::assertSame(4, $reused->paddingLeftPx);
        self::assertEquals($paper->exactWidthPx, $reused->exactWidthPx);
    }

    #[TestWith(['size:3.99999px'])]
    #[TestWith(['size:19200.00001px'])]
    #[TestWith(['size:200.000000001in'])]
    #[TestWith(['size:1200.00001em'])]
    #[TestWith(['margin:-.1px'])]
    #[TestWith(['padding:-.01in'])]
    public function testPageLengthsOutsideTheSupportedRangeAreRejected(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@page{margin:0;'.$rule.'}</style>X');
    }

    #[TestWith(['@page{size:200px 100px;margin:0}p{max-width:50.1%}'])]
    #[TestWith(['@page{size:200px 100px;margin:0}p{min-height:50.1px}'])]
    #[TestWith(['@page{size:200px 100px;margin:0}p{padding:.1%}'])]
    #[TestWith(['@page{size:200px 100px;margin:0}p{margin:.1%}'])]
    #[TestWith(['@page{size:200px 100px;margin:10px;@top-left{content:"X";padding:.1%}}'])]
    #[TestWith(['p{margin:.1em}'])]
    #[TestWith(['p{padding:.1in}'])]
    #[TestWith(['p{width:100.5px}'])]
    #[TestWith(['@page{@top-left{content:"X";margin:.1em}}'])]
    public function testWholePixelsAreStillRequiredElsewhereWithFractionalPageSpacing(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p>A</p>');
    }

    public function testDirectPageSizesUseTheWinningFontMetrics(): void
    {
        $css = '@page{font:16px/20px Helvetica;size:36ch 8lh;margin:1ch;padding:1ex}@page:left{font-family:Courier}';
        $pdf = Pdf::html('<style>'.$css.'p+p{break-before:page}</style><p>A</p><p>B</p>');
        self::assertSame([320, 346], array_column($pdf->papers, 'widthPx'));
        self::assertSame([240.192, 259.2], array_column($pdf->papers, 'widthPt'));
        self::assertSame([9, 10], array_column($pdf->papers, 'marginPx'));
        self::assertSame([8, 7], array_column($pdf->papers, 'paddingLeftPx'));
    }

    public function testCalculatedSheetSizesMatchTheOrderAndSlipReference(): void
    {
        $base = __DIR__.'/../proof/fixtures/sheet-calculations-';
        $html = file_get_contents($base.'print.html');
        $ref = file_get_contents($base.'ref.html');
        self::assertIsString($html);
        self::assertIsString($ref);
        $pdf = Pdf::html($html);
        self::assertSame(Pdf::html($ref)->output(), $pdf->output());
        self::assertSame([794, 399], array_column($pdf->papers, 'widthPx'));
        self::assertSame([1123, 267], array_column($pdf->papers, 'heightPx'));
        self::assertSame([595.275591, 299.0], array_column($pdf->papers, 'widthPt'));
        self::assertSame([841.889764, 200.0], array_column($pdf->papers, 'heightPt'));
        self::assertSame([680, 285], array_column($pdf->papers, 'printableWidthPx'));
        foreach ($pdf->papers as $paper) {
            self::assertSame(38, $paper->marginPx);
            self::assertSame([19, 19, 19, 19], [
                $paper->paddingTopPx, $paper->paddingRightPx, $paper->paddingBottomPx, $paper->paddingLeftPx,
            ]);
        }
    }

    public function testCalculatedDimensionsMatchAllUpstreamMetricSheets(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-page/page-size-011-print-ref.html');
        self::assertIsString($html);
        $calculated = preg_replace('/(\d+)mm/', 'calc($1 * 1mm)', $html, -1, $replaced);
        self::assertSame(29, $replaced);
        self::assertIsString($calculated);
        $pdf = Pdf::html($calculated);
        self::assertCount(14, $pdf->papers);
        self::assertSame(Pdf::html($html)->output(), $pdf->output());
    }

    #[TestWith(['595pt 842pt', 793, 1123, 595.0, 842.0])]
    #[TestWith(['calc(595pt) max(800pt, 842pt)', 793, 1123, 595.0, 842.0])]
    #[TestWith(['24.9pc 12.5pc', 398, 200, 298.8, 150.0])]
    #[TestWith(['calc(1in + 10mm) 210mm', 134, 794, 100.346457, 595.275591])]
    #[TestWith(['calc(200px / 3)', 67, 67, 50.0, 50.0])]
    #[TestWith(['calc(99.4999999px)', 99, 99, 74.624999, 74.624999])]
    #[TestWith(['calc(99px + .5px)', 100, 100, 74.625, 74.625])]
    #[TestWith(['calc(70mm * 3) clamp(210mm, 99mm * 3, 420mm)', 794, 1123, 595.275591, 841.889764])]
    public function testPageSizeCalculationsKeepPhysicalDimensions(
        string $size, int $width, int $height, float $widthPt, float $heightPt,
    ): void {
        $paper = Pdf::html('<style>@page{size:'.$size.';margin:0}</style>X')->paper;
        self::assertSame([$width, $height], [$paper->widthPx, $paper->heightPx]);
        self::assertSame([$widthPt, $heightPt], [$paper->widthPt, $paper->heightPt]);
        self::assertEquals($paper, Pdf::html('X', $paper)->paper);
    }

    #[TestWith(['margin:calc(10 * 1mm)', 38, 0])]
    #[TestWith(['padding:calc(5 * 1mm)', 0, 19])]
    #[TestWith(['margin:10pt', 13, 0])]
    #[TestWith(['padding:1.2pc', 0, 19])]
    #[TestWith(['margin:calc(.5px)', 1, 0])]
    #[TestWith(['padding:calc(.49999px)', 0, 0])]
    #[TestWith(['padding:calc(-1mm)', 0, 0])]
    public function testCalculatedPageSpacingRoundsOnce(string $rule, int $margin, int $padding): void
    {
        $paper = Pdf::html('<style>@page{size:200px 100px;margin:0;'.$rule.'}</style>X')->paper;
        self::assertSame($margin, $paper->marginPx);
        self::assertSame($padding, $paper->paddingTopPx);
    }

    public function testPageFontChangesTheCalculatedSheetSize(): void
    {
        $html = '<style>@page{size:calc(210mm + 1em) calc(297mm - 1lh);font:16px/20px Courier;margin:1cm}'
            .'@page :first{font:20px/24px Courier}p+p{break-before:page}</style><p>X</p><p>Y</p>';
        $papers = Pdf::html($html)->papers;
        self::assertSame([814, 810], array_column($papers, 'widthPx'));
        self::assertSame([1099, 1103], array_column($papers, 'heightPx'));
        self::assertSame([610.275591, 607.275591], array_column($papers, 'widthPt'));
        self::assertSame([823.889764, 826.889764], array_column($papers, 'heightPt'));
    }

    #[TestWith(['calc(-1mm / 10)'])]
    #[TestWith(['calc(0pt)'])]
    #[TestWith(['calc(3.99px)'])]
    #[TestWith(['calc(3.9999999px)'])]
    #[TestWith(['calc(19200px + .1px)'])]
    #[TestWith(['calc(0% + 210mm)'])]
    #[TestWith(['max(10px,50%)'])]
    public function testInvalidSheetCalculationsAreRejected(string $size): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@page{size:'.$size.';margin:0}</style>');
    }

    public function testFractionalPageMarginsCannotHideNegativeResults(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Negative margins are allowed only in page margin boxes.');
        Pdf::html('<style>@page{size:A4;margin:calc(-.01mm)}</style>X');
    }

    public function testPercentageAndMetricPageSpacingMatchInBothA4Orientations(): void
    {
        $css = '@page{size:A4;margin:10%;padding:25%}@page:left{size:A4 landscape}';
        $fixed = '@page{size:A4;margin:29.7mm 21mm;padding:74.25mm 52.5mm}'
            .'@page:left{size:A4 landscape;margin:21mm 29.7mm;padding:52.5mm 74.25mm}';
        $render = static fn (string $rules) => Pdf::html('<style>'.$rules.'p+p{break-before:page}</style><p>A</p><p>B</p>');
        $pdf = $render($css);
        self::assertSame([79, 112], array_column($pdf->papers, 'marginLeftPx'));
        self::assertSame([112, 79], array_column($pdf->papers, 'marginBottomPx'));
        self::assertSame([198, 281], array_column($pdf->papers, 'paddingRightPx'));
        self::assertSame([281, 198], array_column($pdf->papers, 'paddingTopPx'));
        self::assertSame($render($fixed)->output(), $pdf->output());
    }

    public function testGalleyRoundsPageSpacingAfterCombiningPercentagesAndViewportUnits(): void
    {
        $input = Pdf::html('<style>@page{size:199.75px 200.25px;margin:0}</style>X')->paper;
        $css = '@page{size:landscape;margin:calc(10% + 10vw + .5px);padding:calc(10% - 10vw + .46px)}';
        $paper = Pdf::html('<style>'.$css.'</style>X', $input)->paper;
        self::assertSame([40, 41, 0, 1], [$paper->marginTopPx, $paper->marginLeftPx,
            $paper->paddingBottomPx, $paper->paddingRightPx]);
    }

    #[TestWith(['41.99999999999999999px', '25%', 10])]
    #[TestWith(['42px', '25%', 11])]
    #[TestWith(['42.00000000000000001px', 'calc(25%)', 11])]
    #[TestWith(['200px', '1e-18%', 0])]
    #[TestWith(['200px', 'calc(1e-18% + .5px)', 1])]
    public function testGalleyPreservesPrecisionNearHalfAPixelForPagePercentages(string $width, string $margin, int $expected): void
    {
        $css = '@page{size:'.$width.' 100px;margin:0;margin-left:'.$margin.'}';
        self::assertSame($expected, Pdf::html('<style>'.$css.'</style>X')->paper->marginLeftPx);
    }

    public function testGalleyUsesStartingSheetDimensionsForInheritedPagePercentages(): void
    {
        $css = 'html{margin-left:10%;padding-top:10%}'
            .'@page{size:205px 105px;margin:0;margin-left:inherit;padding-top:inherit;padding-right:4px}';
        $paper = Pdf::html('<style>'.$css.'</style>X')->paper;
        self::assertSame([21, 11, 180], [$paper->marginLeftPx, $paper->paddingTopPx, $paper->printableWidthPx]);
    }

    #[TestWith(['200px 100px', '.1%', '.1%', 0, 0])]
    #[TestWith(['400px 201px', '10% 0', 'calc(1px + 0.1%)', 20, 1])]
    #[TestWith(['200px 100px', 'calc(.25% + .25px)', 'calc(5% - 10mm)', 1, 0])]
    public function testGalleyRoundsPageSpacingOnceForSmallPercentages(string $size, string $margin, string $padding, int $top, int $inside): void
    {
        $css = '@page{size:'.$size.';margin:'.$margin.';padding:'.$padding.'}';
        $paper = Pdf::html('<style>'.$css.'</style>X')->paper;
        self::assertSame([$top, $inside], [$paper->marginTopPx, $paper->paddingTopPx]);
    }

    #[TestWith(['calc(10% - 20px)'])]
    #[TestWith(['calc(5% - 10mm)'])]
    public function testGalleyRejectsNegativePercentageMarginsBeforeRounding(string $margin): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Negative margins are allowed only in page margin boxes.');
        Pdf::html('<style>@page{size:199.75px 100px;margin:0;margin-left:'.$margin.'}</style>X');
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
            'A5' => [559, 794],
            'A4' => [794, 1123],
            'A3' => [1123, 1587],
            'B5' => [665, 945],
            'B4' => [945, 1334],
            'jis-B5' => [688, 971],
            'jis-B4' => [971, 1376],
            'letter portrait' => [816, 1056],
            'legal landscape' => [1344, 816],
        ];
        $defaults = new Paper(200, 300, 0);
        foreach ($sizes[1] as $size) {
            $paper = Pdf::html('<style>@page {size:'.$size.'}</style>X', $defaults)->paper;
            self::assertSame($dimensions[$size], [$paper->widthPx, $paper->heightPx], $size);
            unset($dimensions[$size]);
        }
        self::assertSame([], $dimensions);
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
        foreach (['min(0%, 1in)', 'clamp(1in, 2in, 3in) auto', 'min(2in)max(2in)',
            'calc(10% + 2in)', 'calc(1in + 0%)', 'calc(0v + 20px)', '10px calc(1dvvh + 20px)',
            'calc(1in/**/+ 20px)', 'calc(1in -/**/20px)', 'calc(10px * 20px)', 'calc(1in + 0)', 'calc(2in / 0)',
            'calc(1in) auto', 'letter calc(1px)', 'calc(2in) portrait', 'calc(1in) calc(2in) calc(3in)',
            'letter letter', 'legal ledger', 'auto legal', 'ledger auto', 'letter 8in', '10px letter',
            'letter landscape portrait', 'landscape letter landscape', 'legal landscape 1in', 'landscapelegal',
            'landscape portrait', 'legal wide', 'A2', 'A4 B5', 'JIS-A4', 'A4 210mm', 'landscape A5 portrait',
            'tabloid', '"ledger"'] as $value) {
            yield [$value];
        }
    }
}
