<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class PageBleedTest extends TestCase
{
    public function testBleedExtendsOnlyThePageBackground(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/page-bleed-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertSame([6.0, 3.0], array_column($pdf->papers, 'bleedPt'));
        self::assertSame([80, 80], array_column($pdf->papers, 'printableWidthPx'));
        self::assertSame([48, 48], array_column($pdf->papers, 'printableHeightPx'));
        $output = $pdf->output();
        self::assertSame(2, substr_count($output, '/TrimBox [0 0 72.00 48.00]'));
        self::assertStringContainsString('/MediaBox [-6.00 -6.00 78.00 54.00]', $output);
        self::assertStringContainsString('/BleedBox [-3.00 -3.00 75.00 51.00] /Rotate 90', $output);
        self::assertStringContainsString('-6.00 -6.00 84.00 60.00 re f', $output);
        self::assertStringContainsString('-3.00 -3.00 78.00 54.00 re f', $output);
        self::assertSame(2, substr_count($output, '6.00 6.00 60.00 36.00 re f'));
        self::assertSame(2, substr_count($output, '6.00 30.00 18.00 12.00 re f'));
    }

    #[TestWith(['3mm'])]
    #[TestWith(['12Q'])]
    #[TestWith(['.3cm'])]
    #[TestWith(['calc(1cm - 7mm)'])]
    #[TestWith(['min(3mm, 1in)'])]
    public function testMetricBleedPreservesTheTrimBoxAndBookmark(string $bleed): void
    {
        $pdf = Pdf::html('<style>@page{size:A4;margin:0;page-orientation:rotate-left;bleed:'.$bleed.';background:navy}'
            .'body{background:yellow}</style><h1>A</h1>');
        $paper = $pdf->paper;
        self::assertSame([8.503937, 612.283465, 858.897638], [$paper->bleedPt, $paper->mediaWidthPt, $paper->mediaHeightPt]);
        self::assertSame([794, 1123], [$paper->widthPx, $paper->heightPx]);
        $output = $pdf->output();
        self::assertStringContainsString('/TrimBox [0 0 595.275591 841.889764]', $output);
        self::assertStringContainsString('/BleedBox [-8.503937 -8.503937 603.779528 850.393701]', $output);
        self::assertStringContainsString('-8.503937 -8.143701 612.283465 858.897638 re f', $output);
        self::assertStringContainsString('0.00 0.360236 595.275591 841.889764 re f', $output);
        self::assertStringContainsString('/XYZ 595.28 841.89 null', $output);
    }

    public function testBleedResolvesAgainstThePageFontAndVariables(): void
    {
        $pdf = Pdf::html('<style>@page{bleed:var(--b);--b:calc(1em / 2);font-size:12px}@page:left{font-size:20px}'
            .'@page Invoice{--b:3pt}p+p{break-before:page}</style><p>A</p><p>B</p><p style="page:Invoice">C</p>');
        self::assertSame([4.5, 7.5, 3.0], array_column($pdf->papers, 'bleedPt'));
        $pdf = Pdf::html('<style>@page{bleed:.5em}@page:left{font-size:20px}p+p{break-before:page}</style><p>A</p><p>B</p>');
        self::assertSame([6.0, 7.5], array_column($pdf->papers, 'bleedPt'));
    }

    public function testPageSelectorsCanChangeBleedWithoutChangingLineBreaks(): void
    {
        $render = static fn (string $rules) => Pdf::html('<style>@page{size:60px 40px;margin:0}'.$rules
            .'</style><p>ABCDEFGHIJKLMNOPQRSTUVWXYZ</p>');
        $pdf = $render('@page{bleed:2pt}@page:first{bleed:1pt}@page:left{bleed:auto}');
        self::assertSame([1.0, 0.0, 2.0], array_column($pdf->papers, 'bleedPt'));
        self::assertSame(2, substr_count($pdf->output(), '/TrimBox'));
        self::assertStringContainsString('/MediaBox [0 0 45.00 30.00] /StructParents 1', $pdf->output());
        preg_match_all('/^stream\n(.*?)endstream$/ms', $render('')->output(), $plain);
        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $withBleed);
        self::assertCount(3, $plain[1]);
        self::assertSame($plain[1], $withBleed[1]);
    }

    #[TestWith(['auto'])]
    #[TestWith(['initial'])]
    #[TestWith(['unset'])]
    #[TestWith(['inherit'])]
    #[TestWith(['0'])]
    #[TestWith(['-0px'])]
    #[TestWith(['calc(1in - 96px)'])]
    public function testZeroBleedPreservesTheOriginalPdf(string $value): void
    {
        $plain = Pdf::html('<style>@page{background:blue}</style>X');
        $html = '<style>@page{background:blue;bleed:'.$value.'}</style>X';
        self::assertSame($plain->output(), Pdf::html($html)->output());
        self::assertSame($plain->output(), Pdf::html($html, new Paper(bleedPt: 6))->output());
    }

    public function testPageRulesOverrideTheDefaultBleed(): void
    {
        $paper = new Paper(bleedPt: 6);
        self::assertEquals($paper, Pdf::html('A', $paper)->paper);
        $pdf = Pdf::html('<style>@page{bleed:.5px!important}@page:first{bleed:2pt}</style>A', $paper);
        self::assertSame(0.375, $pdf->paper->bleedPt);
        self::assertEquals($pdf->paper, Pdf::html('A', $pdf->paper)->paper);
        self::assertStringContainsString('/MediaBox [-0.375000 -0.375000 612.375000 792.375000]', $pdf->output());
    }

    public function testNegativeBleedClipsThePageIncludingDeferredLabels(): void
    {
        $html = '<style>@page{size:160px 100px;margin:20px;bleed:-3pt;background:navy;'
            .'@top-left{content:counter(pages)}}</style>A';
        $pdf = Pdf::html($html);
        self::assertSame([-3.0, 120.0, 75.0], [$pdf->paper->bleedPt, $pdf->paper->mediaWidthPt, $pdf->paper->mediaHeightPt]);
        self::assertStringContainsString('/MediaBox [0 0 120.00 75.00]', $pdf->output());
        self::assertStringContainsString('/BleedBox [3.00 3.00 117.00 72.00]', $pdf->output());
        self::assertStringContainsString("stream\nq\n3.00 3.00 114.00 69.00 re W n\n/Artifact", $pdf->output());
        self::assertStringContainsString("<31> Tj\nET\nEMC\nQ\nendstream", $pdf->output());
    }

    #[TestWith(['@page{bleed:1%}'])]
    #[TestWith(['@page{bleed:calc(1px + 0%)}'])]
    #[TestWith(['@page{bleed:2}'])]
    #[TestWith(['@page{bleed:2vw}'])]
    #[TestWith(['@page{bleed:4px 2px}'])]
    #[TestWith(['@page{bleed:1px * 2}'])]
    #[TestWith(['@page{size:100px;margin:0;bleed:calc(0px - 50px)}'])]
    #[TestWith(['@page{size:19200px;margin:0;bleed:1px}'])]
    #[TestWith(['@page{@top-left{bleed:1px}}'])]
    #[TestWith(['body{bleed:1px}'])]
    public function testInvalidBleedDeclarationsAreRejected(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style>X');
    }

    #[TestWith([INF])]
    #[TestWith([NAN])]
    #[TestWith([-3.0])]
    #[TestWith([7197.000001])]
    public function testBleedMustLeaveAVisibleAreaAndFitOnTheSheet(float $bleed): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Paper(8, 8, 0, bleedPt: $bleed);
    }

    public function testBleedCanExtendTheSheetToThePdfLimit(): void
    {
        $paper = new Paper(8, 8, 0, bleedPt: 7197);
        self::assertSame(14400.0, $paper->mediaWidthPt);
        self::assertSame(14400.0, $paper->mediaHeightPt);
    }
}
