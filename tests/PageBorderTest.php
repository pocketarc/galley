<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class PageBorderTest extends TestCase
{
    private static function streams(Pdf $pdf): array
    {
        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $matches);
        self::assertCount(count($pdf->papers), $matches[1]);

        return $matches[1];
    }

    private static function text(string $stream): string
    {
        preg_match_all('/<([0-9a-f]+)> Tj/', $stream, $lines);

        return hex2bin(implode('', $lines[1]));
    }

    private static function rectangles(string $stream): array
    {
        preg_match_all('/^([\d. ]+) re f$/m', $stream, $rectangles);

        return array_map(static fn (string $rect) => array_map('floatval', explode(' ', $rect)), $rectangles[1]);
    }

    public function testUpstreamDisplayNoneKeepsTheSheetVisibleWithTheSameBorderAsTheBodyReference(): void
    {
        foreach (['', '-ref'] as $suffix) {
            $path = __DIR__.'/../proof/wpt/css/css-page/page-box-011-print'.$suffix.'.html';
            $html = file_get_contents($path);
            self::assertIsString($html);
            $pdf = Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman);
            self::assertCount(1, $pdf->papers);
            self::assertSame($suffix === '' ? 440 : 480, $pdf->paper->printableWidthPx);
            self::assertSame($suffix === '' ? 248 : 288, $pdf->paper->printableHeightPx);
            [$stream] = self::streams($pdf);
            self::assertSame('This page should have a yellow background with a black border around it.', self::text($stream));
            self::assertSame(2, substr_count($stream, ' Tj'));
            self::assertStringContainsString('15.00 190.50 Tm', $stream);
            self::assertStringContainsString('15.00 175.50 Tm', $stream);
            self::assertStringStartsWith("/Artifact BMC\nq\n1.000000 1.000000 0.000000 rg\n", $stream);
            self::assertSame($suffix === '' ? 1 : 4, substr_count($stream, "0.000000 0.000000 0.000000 rg\n"));
            self::assertSame([
                [0.0, 0.0, 360.0, 216.0],
                [0.0, 208.5, 360.0, 7.5],
                [0.0, 0.0, 360.0, 7.5],
                [0.0, 7.5, 7.5, 201.0],
                [352.5, 7.5, 7.5, 201.0],
            ], self::rectangles($stream));
        }
    }

    public function testUpstreamPageBackgroundExtendsPastAllThreeClippingBoxes(): void
    {
        $dir = __DIR__.'/../proof/wpt/css/css-page/';
        foreach (['', '-ref'] as $suffix) {
            $html = file_get_contents($dir.'page-background-004-print'.$suffix.'.html');
            self::assertIsString($html);
            $pdf = Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman);
            self::assertSame([500, 500, 500], array_column($pdf->papers, 'widthPx'));
            self::assertSame([300, 300, 300], array_column($pdf->papers, 'heightPx'));
            foreach (self::streams($pdf) as $stream) {
                self::assertSame('This page should be completely yellow (with a border).', self::text($stream));
                self::assertStringContainsString('82.50 132.00 Tm', $stream);
                self::assertStringContainsString("1.000000 1.000000 0.000000 rg\n0.00 0.00 375.00 225.00 re f", $stream);
                self::assertSame([
                    [0.0, 0.0, 375.0, 225.0],
                    [37.5, 180.0, 300.0, 7.5],
                    [37.5, 37.5, 300.0, 7.5],
                    [37.5, 45.0, 7.5, 135.0],
                    [330.0, 45.0, 7.5, 135.0],
                ], self::rectangles($stream));
            }
        }
    }

    public function testLayersAndMarginLabelsUseTheOuterBorderEdgeWhileTextStartsInsideThePadding(): void
    {
        $html = '<style>@page {size:160px 120px; margin:20px; border:solid red; border-width:2px 4px 6px 8px;'
            .' padding:4px 8px; background:blue; outline:2px solid navy; @top-left {content:"Label"}}'
            .'body {background:yellow} p {background:lime}</style><p>A</p>';
        $pdf = Pdf::html($html);
        self::assertSame([36, 26, 92, 64], [$pdf->paper->printableLeftPx, $pdf->paper->printableTopPx,
            $pdf->paper->printableWidthPx, $pdf->paper->printableHeightPx]);
        [$stream] = self::streams($pdf);
        preg_match_all('/^([\d. ]+) rg$/m', $stream, $colors);
        self::assertSame([
            '0.000000 0.000000 1.000000', '1.000000 1.000000 0.000000', '1.000000 0.000000 0.000000',
            '0.000000 1.000000 0.000000', '0.000000 0.000000 0.501961',
        ], $colors[1]);
        self::assertSame([
            [0.0, 0.0, 120.0, 90.0],
            [15.0, 15.0, 90.0, 60.0],
            [15.0, 73.5, 90.0, 1.5],
            [15.0, 15.0, 90.0, 4.5],
            [15.0, 19.5, 6.0, 54.0],
            [102.0, 19.5, 3.0, 54.0],
            [27.0, 55.5, 69.0, 15.0],
            [13.5, 75.0, 93.0, 1.5],
        ], array_slice(self::rectangles($stream), 0, 8));
        self::assertStringContainsString('27.00 60.00 Tm <41> Tj', $stream);
        self::assertStringContainsString('15.00 79.50 Tm <4c6162656c> Tj', $stream);
    }

    public function testExplicitDimensionsAddBordersAfterResolvingThePagePercentages(): void
    {
        $html = '<style>@page {size:400px 200px; margin:10px; padding:10% 5%; width:50%; height:40%;'
            .' border:solid; border-width:1em 6pt .5lh 1.25ch} p {width:50vw; height:50vh; background:yellow}</style><p>A</p>';
        $pdf = Pdf::html($html);
        $paper = $pdf->paper;
        self::assertSame([280, 166], [$paper->widthPx, $paper->heightPx]);
        self::assertSame([16, 8, 10, 12], [$paper->borderTopPx, $paper->borderRightPx, $paper->borderBottomPx, $paper->borderLeftPx]);
        self::assertSame([200, 80], [$paper->printableWidthPx, $paper->printableHeightPx]);
        self::assertStringContainsString('31.50 60.00 75.00 30.00 re f', $pdf->output());
    }

    public function testPageStylesOverrideIndividualPaperDefaultsAndTheShorthandResetsAllFourWidths(): void
    {
        $paper = new Paper(200, 100, 8, borderTopPx: 1, borderBottomPx: 5, borderLeftPx: 4);
        self::assertTrue($paper->hasBorder());
        self::assertSame([180, 78], [$paper->printableWidthPx, $paper->printableHeightPx]);
        $html = '<style>html {color:navy} @page {border-right-width:thick !important}'
            .'@page Notes {border:solid blue} @page Notes:left {border-left-width:thin}'
            .'@page :first {border-style:none} p {page:Notes}</style>A<p>B</p>C';
        $pdf = Pdf::html($html, $paper);
        self::assertEquals([
            new Paper(200, 100, 8),
            new Paper(200, 100, 8, borderTopPx: 3, borderRightPx: 5, borderBottomPx: 3, borderLeftPx: 1),
            new Paper(200, 100, 8, borderTopPx: 1, borderRightPx: 5, borderBottomPx: 5, borderLeftPx: 4),
        ], $pdf->papers);
        [$first, $second, $third] = self::streams($pdf);
        self::assertSame([], self::rectangles($first));
        self::assertStringStartsWith("/Artifact BMC\nq\n0.000000 0.000000 1.000000 rg\n", $second);
        self::assertStringStartsWith("/Artifact BMC\nq\n0.000000 0.000000 0.501961 rg\n", $third);
        self::assertSame(0, $paper->borderRightPx);
        self::assertEquals([$paper], Pdf::html('A', $paper)->papers);
    }

    public function testThePageFontDeterminesTheBorderWidthOnEachSheet(): void
    {
        $html = '<style>@page {size:200px 120px; margin:10px; font:16px/20px Courier;'
            .' border:solid calc(.25em - 1px); border-bottom-width:calc(.5lh - 8px)}'
            .'@page :first {font-size:24px} @page :left {line-height:16px}</style>A';
        $flow = Flow::read($html, new Paper());
        foreach ([[5, 2], [3, 0], [3, 2], [3, 0]] as $index => [$width, $bottom]) {
            $paper = $flow->paperFor('', $index);
            self::assertSame([$width, $width, $bottom, $width],
                [$paper->borderTopPx, $paper->borderRightPx, $paper->borderBottomPx, $paper->borderLeftPx]);
        }
        self::assertSame($flow->paperFor('', 1), $flow->paperFor('', 3));
    }

    public function testPageBordersAndOutlinesFollowTheFontOnEachSheet(): void
    {
        $base = __DIR__.'/../proof/fixtures/line-comparisons-';
        $print = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($print);
        self::assertIsString($reference);
        $flow = Flow::read($print, new Paper());
        self::assertSame(['000080', 3, 2, 'solid'], $flow->pageOutlineFor('', 0));
        self::assertSame(['000080', 4, 4, 'solid'], $flow->pageOutlineFor('', 1));
        $pdf = Pdf::html($print);
        self::assertSame([3, 5], array_column($pdf->papers, 'borderLeftPx'));
        self::assertSame([202, 198], array_column($pdf->papers, 'printableWidthPx'));
        self::assertSame([82, 78], array_column($pdf->papers, 'printableHeightPx'));
        $bytes = $pdf->output();
        self::assertSame(Pdf::html($reference)->output(), $bytes);
        self::assertStringContainsString('26.25 63.75 45.00 3.00 re f', $bytes);
        self::assertStringContainsString('27.75 62.25 54.00 3.00 re f', $bytes);
    }

    public function testCalculatedBordersMatchFixedWidthsAcrossPageBreaks(): void
    {
        $base = __DIR__.'/../proof/fixtures/calculated-borders-';
        $print = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($print);
        self::assertIsString($reference);
        $pdf = Pdf::html($print);
        self::assertSame([202, 198], array_column($pdf->papers, 'printableWidthPx'));
        self::assertSame([74, 70], array_column($pdf->papers, 'printableHeightPx'));
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
    }

    public function testColorsVaryAcrossSharedPaperWithoutTriggeringSectionPlanning(): void
    {
        $html = '<style>@page {border-style:solid; color:green} @page :first {border-color:red}'
            .'@page Note {border-color:currentColor; color:blue} p {min-height:20px; break-before:page}'
            .'</style>A<p style="page:Note">B</p>C';
        $flow = Flow::read($html, new Paper());
        self::assertFalse($flow->needsSectionPlan());
        self::assertFalse($flow->needsPageNumbers());
        self::assertSame($flow->paper, $flow->paperFor('Note', 1));
        self::assertSame($flow->paper, $flow->paperFor('', 2));
        self::assertSame(3, $flow->paper->borderRightPx);
        $streams = self::streams(Pdf::html($html));
        self::assertCount(3, $streams);
        foreach (['1.000000 0.000000 0.000000', '0.000000 0.000000 1.000000', '0.000000 0.501961 0.000000'] as $i => $rgb) {
            self::assertStringStartsWith("/Artifact BMC\nq\n{$rgb} rg\n", $streams[$i]);
        }
    }

    public function testAutomaticBreaksFollowFacingBordersAndKeepBodySidesWithTheText(): void
    {
        $html = '<style>@page {size:80px 68px; margin:4px; border:solid; color:blue}'
            .'@page :right {border-width:0 24px 20px 0} @page :left {border-width:20px 0 20px 24px; color:red}'
            .'body {color:navy; border:solid; border-width:0 3px}</style>A<br>B<br>C<br>D<br>E';
        $pdf = Pdf::html($html);
        self::assertSame([40, 20, 40], array_column($pdf->papers, 'printableHeightPx'));
        self::assertSame([4, 28, 4], array_column($pdf->papers, 'printableLeftPx'));
        self::assertSame($pdf->papers[0], $pdf->papers[2]);
        $streams = self::streams($pdf);
        self::assertSame(['A B ', 'C ', 'D E'], array_map(self::text(...), $streams));
        foreach ($streams as $index => $stream) {
            $sides = $index === 1 ? [[21.0, 18.0, 2.25, 15.0], [54.75, 18.0, 2.25, 15.0]]
                : [[3.0, 18.0, 2.25, 30.0], [36.75, 18.0, 2.25, 30.0]];
            self::assertSame($sides, array_slice(self::rectangles($stream), -2));
            self::assertStringContainsString($index === 1 ? '23.25 22.50 Tm' : '5.25 37.50 Tm', $stream);
        }
    }

    public function testBodyBorderOpensAndClosesOnlyOnceWhileThePageBorderRepeats(): void
    {
        $html = '<style>@page {size:120px 80px; margin:10px; border:4px solid navy}'
            .'body {border:solid red; border-width:2px 3px 4px 5px; background:yellow}</style>'
            .'A<p style="break-before:page">B</p>';
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        [$first, $last] = self::streams($pdf);
        self::assertSame('A', self::text($first));
        self::assertSame('B', self::text($last));
        $start = self::rectangles($first);
        $end = self::rectangles($last);
        self::assertCount(8, $start);
        self::assertCount(8, $end);
        self::assertSame(array_slice($start, 0, 5), array_slice($end, 0, 5));
        self::assertSame([10.5, 48.0, 69.0, 1.5], $start[5]);
        self::assertSame([10.5, 31.5, 69.0, 3.0], $end[5]);
    }

    public function testTextRewrapsAfterTheNarrowBorderedCover(): void
    {
        $html = '<style>@page {size:104px 48px; margin:4px} @page :first {border:solid; border-width:5px 0 15px 48px}'
            .'</style><p>123456789012345</p>';
        $pdf = Pdf::html($html);
        self::assertSame([48, 96], array_column($pdf->papers, 'printableWidthPx'));
        self::assertSame(['12345', '6789012345'], array_map(self::text(...), self::streams($pdf)));
    }

    public function testSectionPlanningAccountsForBorderWidthsOnlyWhenTheyCanAffectLayout(): void
    {
        $flow = static fn (string $css) => Flow::read('<style>'.$css.'p {min-height:20px; break-before:page}'
            .'</style><p>A</p><p>B</p>', new Paper());
        self::assertTrue($flow('@page :first {border:solid}')->needsSectionPlan());
        self::assertTrue($flow('@page {border:solid} @page :left {border-style:none}')->needsSectionPlan());
        self::assertFalse($flow('@page :first {border-width:1em}')->needsSectionPlan());
        self::assertFalse($flow('@page {border:solid} @page :left {border-width:1px 3px 5px}')->needsSectionPlan());
    }

    #[TestWith(['@page :first {border:solid} @page :first {border:none}'])]
    #[TestWith(['@page :first {border:solid; border:none}'])]
    #[TestWith(['@page {border-style:none !important} @page :first {border:solid}'])]
    #[TestWith(['@page :first {border:solid calc(.5em - 12px)}'])]
    #[TestWith(['@page :first {border:solid 0}'])]
    #[TestWith(['@page :first {border-width:4px} @page Other {border:solid}'])]
    #[TestWith(['@page {border:solid} @page :first {border-width:1px 3px 5px}'])]
    public function testUnchangedPrintableDimensionsSkipCoverPlanning(string $css): void
    {
        $html = '<style>'.$css.'p {min-height:20px; break-before:page}</style><p>A</p><p>B</p>';
        $flow = Flow::read($html, new Paper());
        self::assertFalse($flow->needsSectionPlan());
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        self::assertSame(['A', 'B'], array_map(self::text(...), self::streams($pdf)));
    }

    public function testOnlyTheFirstPageNameDeterminesWhetherTheCoverChangesLayout(): void
    {
        $style = '<style>@page :first {border-style:none} @page Report {border-left-width:8px; border-style:solid}'
            .'p {min-height:20px; break-before:page}</style>';
        $paper = new Paper(200, 100, 8, borderLeftPx: 4);
        $plain = '<p>A</p>';
        $report = '<p style="page:Report">B</p>';
        self::assertFalse(Flow::read($style.$report.$plain, $paper)->needsSectionPlan());
        self::assertTrue(Flow::read($style.$plain.$report, $paper)->needsSectionPlan());
    }

    #[TestWith(['border-width:100px; border-color:blue'])]
    #[TestWith(['border:solid; border:none'])]
    #[TestWith(['border:0 solid navy'])]
    #[TestWith(['border-style:none !important; border:solid thick'])]
    #[TestWith(['display:NONE !important; background-clip:CONTENT-BOX'])]
    #[TestWith(['display:flow block; display:inline; background-clip:padding-box'])]
    public function testInactivePagePropertiesPreserveTheDocumentAndMarginLabels(string $css): void
    {
        $render = static fn (string $declarations) => Pdf::html('<style>@page Note {'.$declarations.'; background:yellow;'
            .' @top-left {content:counter(page)} } body {page:Note}</style>A')->output();
        self::assertSame($render(''), $render($css));
    }

    public function testHiddenBodyDoesNotHideThePageBorder(): void
    {
        $html = '<style>@page {border:solid red} body {border:solid blue; background:yellow}</style><body hidden>A';
        [$stream] = self::streams(Pdf::html($html));
        self::assertSame('', self::text($stream));
        self::assertCount(4, self::rectangles($stream));
        self::assertStringContainsString('1.000000 0.000000 0.000000 rg', $stream);
    }

    #[TestWith([-1, 0, 0, 0])]
    #[TestWith([0, 80, 0, 99])]
    #[TestWith([20, 0, 60, 0])]
    #[TestWith([0, 0, 0, PHP_INT_MAX])]
    public function testInvalidPaperBordersFail(int $top, int $right, int $bottom, int $left): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Paper(200, 100, 10, paddingRightPx: 1, borderTopPx: $top, borderRightPx: $right,
            borderBottomPx: $bottom, borderLeftPx: $left);
    }

    #[TestWith(['size:100px; margin:10px; padding:10px; border:30px solid'])]
    #[TestWith(['size:100px; margin:10px; padding:10px; border:21px solid'])]
    #[TestWith(['width:19180px; margin:10px; border:solid thin'])]
    #[TestWith(['border:solid; border-top-width:1200.1em'])]
    public function testBordersMustLeaveEnoughSpaceForTextAndFitOnTheSheet(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@page {'.$css.'}</style>A');
    }

    #[TestWith(['@page {border:1vw solid}'])]
    #[TestWith(['@page {border-width:0 1vh}'])]
    #[TestWith(['@page {border-bottom-width:1vi}'])]
    #[TestWith(['@page {border-left-width:5%}'])]
    #[TestWith(['@page {border-right-width:-1px}'])]
    #[TestWith(['@page {border-color:transparent red blue lime pink}'])]
    #[TestWith(['@page {background-clip:text}'])]
    #[TestWith(['@page {background-clip:content-box, border-box}'])]
    #[TestWith(['@page {display:none block}'])]
    #[TestWith(['@page {@bottom-center {border:solid 10%}}'])]
    #[TestWith(['body {background-clip:text}'])]
    public function testUnsupportedSyntaxFailsEvenInInactiveMedia(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {'.$css.'}</style>A');
    }
}
