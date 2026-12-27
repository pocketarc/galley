<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\PageMarks;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class PageMarksTest extends TestCase
{
    public function testCropMarksFollowTheTrimEdgesOutsideAutomaticBleed(): void
    {
        $pdf = Pdf::html('<style>@page{size:96px 64px;margin:8px;marks:crop;background:navy}</style>A');
        $paper = $pdf->paper;
        self::assertTrue($paper->automaticBleed);
        self::assertSame(PageMarks::Crop, $paper->marks);
        self::assertSame([6.0, 24.0, 120.0, 96.0], [$paper->bleedPt, $paper->mediaExtensionPt,
            $paper->mediaWidthPt, $paper->mediaHeightPt]);
        $output = $pdf->output();
        self::assertStringContainsString('/MediaBox [-24.00 -24.00 96.00 72.00]', $output);
        self::assertStringContainsString('/TrimBox [0 0 72.00 48.00] /BleedBox [-6.00 -6.00 78.00 54.00]', $output);
        self::assertStringContainsString('-6.00 -6.00 84.00 60.00 re f', $output);
        self::assertStringContainsString('6.00 31.50 Tm <41> Tj', $output);
        self::assertStringContainsString('/Registration [/Separation /All /DeviceGray', $output);
        self::assertStringContainsString('/FunctionType 2 /Domain [0 1] /C0 [1] /C1 [0] /N 1', $output);
        self::assertStringContainsString("/Artifact BMC\nq\n/Registration CS 1 SCN\n0.5 w", $output);
        self::assertSame(8, substr_count($output, " l\n"));
        self::assertStringContainsString('0.000000 -21.000000 m 0.000000 -9.000000 l', $output);
        self::assertStringContainsString('72.000000 57.000000 m 72.000000 69.000000 l', $output);
        self::assertStringContainsString('-21.000000 0.000000 m -9.000000 0.000000 l', $output);
        self::assertStringContainsString('81.000000 48.000000 m 93.000000 48.000000 l', $output);
    }

    public function testCrossesCenterOnEachEdgeWithoutAddingAutomaticBleed(): void
    {
        $pdf = Pdf::html('<style>@page{size:96px 64px;margin:8px;marks:cross}</style>');
        self::assertSame(0.0, $pdf->paper->bleedPt);
        $output = $pdf->output();
        self::assertStringContainsString('/MediaBox [-18.00 -18.00 90.00 66.00]', $output);
        self::assertStringContainsString('/TrimBox [0 0 72.00 48.00] /BleedBox [0 0 72.00 48.00]', $output);
        self::assertSame(8, substr_count($output, " l\n"));
        self::assertStringContainsString('31.000000 -9.000000 m 41.000000 -9.000000 l', $output);
        self::assertStringContainsString('36.000000 52.000000 m 36.000000 62.000000 l', $output);
        self::assertStringContainsString('-9.000000 19.000000 m -9.000000 29.000000 l', $output);
        self::assertStringContainsString('76.000000 24.000000 m 86.000000 24.000000 l', $output);
    }

    #[TestWith(['crop cross'])]
    #[TestWith(['cross crop'])]
    #[TestWith(['CROP/**/CROSS'])]
    #[TestWith(['cr\6f p   cross'])]
    public function testCombinedMarksAcceptEitherOrder(string $value): void
    {
        $pdf = Pdf::html('<style>@page{marks:'.$value.'}</style>A');
        self::assertSame(PageMarks::CropCross, $pdf->paper->marks);
        self::assertSame(6.0, $pdf->paper->bleedPt);
        self::assertSame(16, substr_count($pdf->output(), " l\n"));
        self::assertSame(Pdf::html('A', new Paper(marks: PageMarks::CropCross))->output(), $pdf->output());
    }

    public function testMarksFollowPageSelectorsAndVariables(): void
    {
        $pdf = Pdf::html('<style>@page{marks:var(--m);--m:cross}@page:first{--m:crop}@page:left{--m:none}'
            .'@page Slip{--m:cross crop}p+p{break-before:page}</style><p>A</p><p>B</p><p style="page:Slip">C</p>');
        self::assertSame([PageMarks::Crop, PageMarks::None, PageMarks::CropCross], array_column($pdf->papers, 'marks'));
        self::assertSame([6.0, 0.0, 6.0], array_column($pdf->papers, 'bleedPt'));
        self::assertSame(1, substr_count($pdf->output(), '/Separation /All'));
        self::assertSame(2, substr_count($pdf->output(), '/Registration CS'));
        self::assertStringContainsString('/MediaBox [0 0 612.00 792.00] /StructParents 1', $pdf->output());
    }

    #[TestWith(['0', 0.0, 18.0])]
    #[TestWith(['3mm', 8.503937, 26.503937])]
    #[TestWith(['-1pt', -1.0, 18.0])]
    #[TestWith(['calc(2pt + 1pt)', 3.0, 21.0])]
    public function testExplicitBleedOverridesAutomaticBleed(string $bleed, float $points, float $extension): void
    {
        $pdf = Pdf::html('<style>@page{marks:crop;bleed:'.$bleed.'}</style>A');
        self::assertFalse($pdf->paper->automaticBleed);
        self::assertSame($points, $pdf->paper->bleedPt);
        self::assertSame($extension, $pdf->paper->mediaExtensionPt);
    }

    public function testReusedPaperKeepsExplicitAndAutomaticBleedDistinct(): void
    {
        $auto = Pdf::html('<style>@page{marks:crop}</style>A')->paper;
        $fixed = new Paper(bleedPt: 6, marks: PageMarks::Crop);
        self::assertSame(Pdf::html('A', $auto)->output(), Pdf::html('A', $fixed)->output());
        $clear = '<style>@page{marks:none}</style>A';
        self::assertSame(0.0, Pdf::html($clear, $auto)->paper->bleedPt);
        self::assertSame(6.0, Pdf::html($clear, $fixed)->paper->bleedPt);
        $zero = new Paper(bleedPt: 0);
        self::assertSame(0.0, Pdf::html('<style>@page{marks:crop}</style>A', $zero)->paper->bleedPt);
        self::assertEquals($auto, Pdf::html('<style>@page{marks:crop;bleed:auto}</style>A', $zero)->paper);
    }

    #[TestWith(['none'])]
    #[TestWith(['unset'])]
    #[TestWith(['inherit'])]
    #[TestWith(['initial'])]
    public function testUnmarkedPagesPreserveTheOriginalPdf(string $value): void
    {
        $paper = new Paper(marks: PageMarks::CropCross);
        $pdf = Pdf::html('<style>@page{marks:'.$value.'!important;marks:crop}</style>A', $paper);
        self::assertSame(Pdf::html('A')->output(), $pdf->output());
        self::assertStringNotContainsString('/Registration', $pdf->output());
    }

    public function testMarksFitInsideTheMediaBoxOnNarrowSheets(): void
    {
        $paper = new Paper(4, 5, 0, marks: PageMarks::CropCross);
        $lines = iterator_to_array($paper->marks->lines($paper->widthPt, $paper->heightPt, $paper->bleedPt));
        self::assertCount(16, $lines);
        self::assertSame([0.75, -15.0, 2.25, -15.0], $lines[2]);
        foreach ($lines as [$x1, $y1, $x2, $y2]) {
            self::assertGreaterThan(-24, min($x1, $x2, $y1, $y2));
            self::assertLessThan(27, max($x1, $x2));
            self::assertLessThan(27.75, max($y1, $y2));
        }
    }

    public function testPageLabelsAndOutlinesStayInsideTheBleedArea(): void
    {
        $pdf = Pdf::html('<style>@page{size:96px 64px;margin:8px;marks:crop;bleed:0;outline:4px solid navy;'
            .'outline-offset:7px;@top-left{content:counter(pages);font-size:6px;line-height:8px}}</style>A');
        self::assertStringContainsString("stream\nq\n0.00 0.00 72.00 48.00 re W n\n", $pdf->output());
        self::assertStringContainsString('0.000 47.250 72.000 0.750 re f', $pdf->output());
        self::assertStringContainsString("<31> Tj\nET\nEMC\nQ\n/Artifact BMC\nq\n/Registration CS", $pdf->output());
        $negative = Pdf::html('<style>@page{size:96px 64px;margin:8px;marks:crop;bleed:-1pt}</style>A');
        self::assertStringContainsString("stream\nq\n1.00 1.00 70.00 46.00 re W n\n", $negative->output());
        self::assertStringContainsString('0.000000 -15.000000 m 0.000000 -3.000000 l', $negative->output());
    }

    #[TestWith(['@page{marks:crop crop}'])]
    #[TestWith(['@page{marks:cross cross}'])]
    #[TestWith(['@page{marks:crop, cross}'])]
    #[TestWith(['@page{marks:cross none}'])]
    #[TestWith(['@page{marks:crop cross crop}'])]
    #[TestWith(['@page{marks:auto}'])]
    #[TestWith(['@page{@top-left{marks:cross}}'])]
    #[TestWith(['p{marks:crop}'])]
    public function testInvalidMarksAreRejected(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style>A');
    }

    public function testTheSheetLimitIncludesPrinterMarks(): void
    {
        $sheet = new Paper(19136, 100, 0, marks: PageMarks::Crop);
        self::assertSame(14400.0, $sheet->mediaWidthPt);
        $this->expectException(InvalidArgumentException::class);
        new Paper(19137, 100, 0, marks: PageMarks::Crop);
    }

    public function testTheReferenceMatchesRotatedPagesWithExplicitBleed(): void
    {
        $path = __DIR__.'/../proof/fixtures/printer-marks-';
        $test = file_get_contents($path.'print.html');
        $ref = file_get_contents($path.'ref.html');
        self::assertIsString($test);
        self::assertIsString($ref);
        $pdf = Pdf::html($test);
        $reference = Pdf::html($ref);
        self::assertSame([6.0, 0.0], array_column($pdf->papers, 'bleedPt'));
        self::assertSame([120.0, 108.0], array_column($pdf->papers, 'mediaWidthPt'));
        self::assertSame([120.0, 84.0], array_column($reference->papers, 'mediaWidthPt'));
        self::assertSame([96.0, 108.0], array_column($reference->papers, 'mediaHeightPt'));
        self::assertStringContainsString('/Rotate 90', $pdf->output());
        self::assertStringNotContainsString('/Rotate', $reference->output());
    }
}
