<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class VerticalMarginTest extends PaginationTestCase
{
    private const string SHEET = '@page {size:96px 160px; margin:0}';

    #[TestWith(['<div></div>', 11])]
    #[TestWith(['<div style="margin-block:9px 13px"></div>', 13])]
    #[TestWith(['<div style="height:0"><p style="margin:18px 0"></p></div>', 18])]
    #[TestWith(['<div style="display:none; margin:40px"></div>', 11])]
    #[TestWith(['<div style="border-top:1px solid"></div>', 19])]
    #[TestWith(['<div style="padding-block:1px 2px"></div>', 21])]
    #[TestWith(['<div style="min-height:5px"></div>', 23])]
    public function testAdjoiningMarginsCollapseAcrossEmptyBlocks(string $separator, int $gap): void
    {
        $body = '<p style="margin-bottom:11px">A</p>'.$separator.'<p style="margin-top:7px">B</p>';
        self::assertSame([[['A', 0, 14], ['B', 0, 34 + $gap]]], $this->lines($this->pages($body, '', self::SHEET)));
    }

    #[TestWith(['', 10, 20, 24, 57])]
    #[TestWith(['padding-top:2px', 8, 32, 34, 67])]
    #[TestWith(['padding-bottom:3px', 10, 36, 24, 68])]
    #[TestWith(['min-height:40px', 10, 40, 24, 77])]
    #[TestWith(['height:40px', 10, 40, 24, 72])]
    #[TestWith(['display:flow-root', 8, 43, 32, 73])]
    public function testFirstAndLastChildMargins(string $rule, int $top, int $height, int $a, int $b): void
    {
        $css = 'section {margin:8px 0; background:yellow;'.$rule.'} p {margin:10px 0 13px}';
        $pages = $this->pages('<section><p>A</p></section>B', $css, self::SHEET);
        self::assertEquals(new Rectangle('ffff00', 0, $top, 96, $height), $pages[0][0]);
        self::assertSame([[['A', 0, $a], ['B', 0, $b]]], $this->lines($pages));
    }

    #[TestWith(['p {break-before:page}'])]
    #[TestWith(['div {break-after:page}'])]
    #[TestWith(['p {page:Next}'])]
    public function testOnlyTheFollowingMarginSurvivesAForcedBreak(string $css): void
    {
        $body = '<div style="height:40px; margin-bottom:45px">A</div><p style="margin-top:7px; padding-top:3px">B</p>';
        self::assertSame([[['A', 0, 14]], [['B', 0, 24]]], $this->lines($this->pages($body, $css, self::SHEET)));
    }

    #[TestWith([''])]
    #[TestWith(['@page :left {height:61px}'])]
    public function testOnlyTheFollowingMarginSurvivesAForcedBreakWithinAMinimumHeight(string $rule): void
    {
        $html = '<div style="min-height:60px; background:yellow"><p style="margin-bottom:30px">A</p>'
            .'<p style="break-before:page; margin-top:5px">B</p></div>End';
        $pages = $this->pages($html, '', '@page {size:96px 60px; margin:0}'.$rule);
        self::assertEquals(new Rectangle('ffff00', 0, 0, 96, 40), $pages[1][0]);
        self::assertSame([[['A', 0, 14]], [['B', 0, 19], ['End', 0, 54]]], $this->lines($pages));
    }

    public function testAutomaticBreakDiscardsBothMarginsOnAlternatingSheets(): void
    {
        $html = 'A<div style="break-before:page">B</div>'.str_repeat('<p style="margin-top:19000px">C</p>', 12);
        $rules = '@page {size:96px 20px; margin:0} @page :left {height:21px}';
        $this->assertPdfPages($rules, $html, ['A', 'B', ...array_fill(0, 12, 'C')]);
    }

    #[TestWith([48, [[['A', 0, 14]], [['B', 0, 14]]]])]
    #[TestWith([49, [[['A', 0, 14], ['B', 0, 43]]]])]
    public function testAutomaticBreakDiscardsBothMargins(int $height, array $expected): void
    {
        $pages = $this->pages('<p>A</p><p>B</p>', 'p {margin-bottom:9px} p + p {margin-top:7px}',
            '@page {size:96px '.$height.'px; margin:0}');
        self::assertSame($expected, $this->lines($pages));
    }

    #[TestWith(['', 96])]
    #[TestWith(['@page :left {height:61px}', 96])]
    #[TestWith(['@page :first {width:100px}', 100])]
    public function testDiscardedGapDoesNotSatisfyMinimumHeight(string $rule, int $firstWidth): void
    {
        $html = '<div style="min-height:60px;background:red">A<p style="margin-top:50px">B</p></div>C';
        $pages = $this->pages($html, '', '@page {size:96px 60px;margin:0}'.$rule);
        self::assertEquals(new Rectangle('ff0000', 0, 0, $firstWidth, 20), $pages[0][0]);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 96, 40), $pages[1][0]);
        self::assertSame([[['A', 0, 14]], [['B', 0, 14], ['C', 0, 54]]], $this->lines($pages));
    }

    public function testOnlyDiscardedMarginsAreExcludedFromTheMinimum(): void
    {
        $html = '<div style="min-height:100px;background:red">A<p>B</p><p>C</p><p style="margin-top:5px">D</p></div>E';
        $pages = $this->pages($html, 'p {margin-top:90px}', '@page {size:96px 100px;margin:0}');
        self::assertEquals(new Rectangle('ff0000', 0, 0, 96, 60), $pages[2][0]);
        self::assertSame([
            [['A', 0, 14]], [['B', 0, 14]], [['C', 0, 14], ['D', 0, 39], ['E', 0, 74]],
        ], $this->lines($pages));
    }

    public function testNestedMinimumsExtendTheirOwnBackgrounds(): void
    {
        $html = '<div style="min-height:100px;background:red">A<div style="min-height:60px;background:green">B'
            .'<p style="margin-top:80px;background:blue">C</p></div></div><p style="background:yellow">D</p>';
        $pages = $this->pages($html, '', '@page {size:96px 100px;margin:0}');
        self::assertEquals(new Rectangle('ff0000', 0, 0, 96, 60), $pages[1][0]);
        self::assertEquals(new Rectangle('008000', 0, 0, 96, 40), $pages[1][1]);
        self::assertEquals(new Rectangle('0000ff', 0, 0, 96, 20), $pages[1][2]);
        self::assertEquals(new Rectangle('ffff00', 0, 60, 96, 20), $pages[1][4]);
        self::assertSame([[['A', 0, 14], ['B', 0, 34]], [['C', 0, 14], ['D', 0, 74]]], $this->lines($pages));
    }

    public function testPlanningAccountsForTheMinimumOnTheShorterSheet(): void
    {
        $html = 'P<br>P<br>P<br>P<section style="page:M"><div style="min-height:60px">A'
            .'<p style="margin-top:50px">B</p></div>C</section><section style="page:Z;width:96px">Z</section>';
        $rules = '@page {size:96px 60px;margin:0} @page M:left {height:40px} @page Z:right {width:48px}';
        $this->assertPdfPages($rules, $html, ['PPP', 'P', 'A', 'B', 'C', 'Z']);
    }

    #[TestWith([0])]
    #[TestWith([12])]
    public function testEmptyFlowRootLeavesTheFollowingTopMarginIntact(int $margin): void
    {
        $html = 'A<div style="display:flow-root;margin-top:'.$margin.'px"></div><p style="break-before:page;margin-top:5px">B</p>';
        self::assertSame([[['A', 0, 14]], [['B', 0, 19]]], $this->lines($this->pages($html, '', self::SHEET)));
    }

    public function testBreakAfterMovesTheMarginAndTheFollowingLineTogether(): void
    {
        $html = '<p style="break-after:page">A</p><div style="display:flow-root;background:red"><p style="margin:10px 0"></p></div>B';
        $pages = $this->pages($html, '', self::SHEET);
        self::assertCount(1, $pages[0]);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 96, 10), $pages[1][0]);
        self::assertSame([[['A', 0, 14]], [['B', 0, 24]]], $this->lines($pages));
    }

    public function testRowlessFlowRootDoesNotMoveAnEmptySiblingsBreak(): void
    {
        $html = 'A<div style="min-height:40px;background:red"><p style="break-after:page"></p>'
            .'<div style="display:flow-root"></div></div>B';
        $pages = $this->pages($html, '', self::SHEET);
        self::assertEquals(new Rectangle('ff0000', 0, 20, 96, 40), $pages[0][1]);
        self::assertSame([[['A', 0, 14]], [['B', 0, 14]]], $this->lines($pages));
    }

    public function testAnEmptyChildCanForceABreakAfterTheMargin(): void
    {
        $html = '<p style="break-after:page">A</p><div style="display:flow-root;background:red">'
            .'<p style="margin:10px 0;break-after:page"></p></div>B';
        $pages = $this->pages($html, '', self::SHEET);
        self::assertEquals([new Rectangle('ff0000', 0, 0, 96, 10)], $pages[1]);
        self::assertSame([[['A', 0, 14]], [], [['B', 0, 14]]], $this->lines($pages));
    }

    #[TestWith(['<p style="margin:10px 0"></p>', ''])]
    #[TestWith(['<section><p style="margin-bottom:10px"></p></section>', ''])]
    #[TestWith(['', 'div::before {display:block;content:"";margin-top:10px}'])]
    public function testAnEmptyChildMarginCanSelectTheFirstNamedPage(string $child, string $css): void
    {
        $html = '<style>@page One {size:120px 100px;margin:0} @page Two {size:150px 100px;margin:0}'.$css.'</style>'
            .'<div style="page:One;display:flow-root;background:red">'.$child.'</div><section style="page:Two">Two</section>';
        $sheets = iterator_to_array(TextLayout::sheets(Flow::read($html, new Paper())));
        self::assertSame(['One', 'Two'], array_column($sheets, 2));
        self::assertSame([120, 150], array_column(array_column($sheets, 0), 'widthPx'));
        self::assertEquals([new Rectangle('ff0000', 0, 0, 120, 10)], $sheets[0][1]);
        self::assertSame([[['Two', 0, 14]]], $this->lines([$sheets[1][1]]));
    }

    #[TestWith(['block', '<p style="margin:10px 0"></p>'])]
    #[TestWith(['flow-root', '<p style="margin-block:0 auto"></p>'])]
    #[TestWith(['flow-root', '<p hidden style="margin-top:10px"></p>'])]
    #[TestWith(['flow-root;margin-top:10px', ''])]
    public function testEmptyMarginsThatDoNotCreateRowsLeaveThePageNameAlone(string $display, string $child): void
    {
        $html = '<style>@page One {width:120px} @page Two {width:150px}</style>'
            .'<div style="page:One;display:'.$display.'">'.$child.'</div><div style="page:Two">Two</div>';
        self::assertSame('Two', Flow::read($html, new Paper())->firstPageName);
    }

    public function testFlowRootKeepsChildMarginsInsideItsBackground(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/vertical-margins-print.html');
        self::assertIsString($html);
        $pages = $this->pages($html, '', '');
        self::assertEquals(new Rectangle('90ee90', 8, 37, 164, 29), $pages[0][1]);
        self::assertSame([
            [['Inventory', 8, 20], ['Packing', 8, 55]],
            [['Dispatch', 8, 14]],
            [['Receipt', 8, 23]],
        ], $this->lines($pages));
        $this->assertPdfPages('', $html, ['InventoryPacking', 'Dispatch', 'Receipt']);
    }

    public function testTopAndBottomMarginsOnFixedHeightBlocks(): void
    {
        $css = 'div {height:24px; margin-block:7px 9px; background:red}';
        $pages = $this->pages('<div>A</div><div>B</div>', $css, self::SHEET);
        self::assertEquals(new Rectangle('ff0000', 0, 7, 96, 24), $pages[0][0]);
        self::assertEquals(new Rectangle('ff0000', 0, 40, 96, 24), $pages[0][2]);
    }

    #[TestWith([''])]
    #[TestWith(['-ref'])]
    public function testTheTopBodyMarginAppliesOnlyOnTheFirstSheet(string $suffix): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-page/page-size-006-print'.$suffix.'.html');
        self::assertIsString($html);
        $document = Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman);
        self::assertCount(3, $document->papers);
        $pdf = $document->output();
        self::assertSame([200, 200, 200], array_column($document->papers, 'widthPx'));
        self::assertSame([320, 320, 320], array_column($document->papers, 'heightPx'));
        self::assertStringContainsString('/MediaBox [0 0 150.00 240.00]', $pdf);
        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf, $streams);
        self::assertCount(3, $streams[1]);
        foreach (['first page', 'second page', 'third page'] as $index => $label) {
            $baseline = $index === 0 ? '148.50' : '222.00';
            self::assertSame(1, substr_count($streams[1][$index], ' Tj'));
            self::assertStringContainsString("13.50 {$baseline} Tm <".bin2hex($label).'> Tj', $streams[1][$index]);
        }
    }

    #[TestWith([''])]
    #[TestWith(['-ref'])]
    public function testYellowCoversTheWholeSheetIncludingTheBodyMargins(string $suffix): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-page/page-box-001-print'.$suffix.'.html');
        self::assertIsString($html);
        $document = Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman);
        self::assertEquals([new Paper(480, 288, 0)], $document->papers);
        preg_match_all('/^stream\n(.*?)endstream$/ms', $document->output(), $streams);
        self::assertCount(1, $streams[1]);
        $stream = $streams[1][0];
        self::assertStringStartsWith(
            "/Artifact BMC\nq\n1.000000 1.000000 0.000000 rg\n0.00 0.00 360.00 216.00 re f\nQ\nEMC\n",
            $stream,
        );
        self::assertSame(1, substr_count($stream, ' re f'));
        self::assertSame(1, substr_count($stream, ' Tj'));
        self::assertStringContainsString('75.00 130.50 Tm <'.bin2hex('The entire page should be yellow.').'> Tj', $stream);
    }

    public function testMarginsOnAlternatingSheets(): void
    {
        $rules = '@page {size:96px 60px; margin:0} @page :left {height:40px}';
        $pages = $this->pages('<p>A<p>B<p>C<p>D<p>E<p>F', 'p {margin:8px 0}', $rules);
        self::assertSame([
            [['A', 0, 22], ['B', 0, 50]],
            [['C', 0, 14]],
            [['D', 0, 14], ['E', 0, 42]],
            [['F', 0, 14]],
        ], $this->lines($pages));
    }

    public function testChangingCoverWidthPreservesSpacing(): void
    {
        $rules = '@page {size:96px 60px; margin:0} @page :first {size:48px 40px}';
        $pages = $this->pages('<div>A</div><p>1234567890<p>B', 'p {margin:9px 0}', $rules);
        self::assertSame([[['A', 0, 14]], [['1234567890', 0, 14], ['B', 0, 43]]], $this->lines($pages));
    }

    #[TestWith(['margin:1em auto 1lh', 16, 20])]
    #[TestWith(['margin-block:8px 7px; margin-top:10px', 10, 7])]
    #[TestWith(['margin:4px 0; margin-block-start:auto; margin-block-end:8px', 0, 8])]
    #[TestWith(['margin-bottom:2rem !important; margin:10vh 0 0', 16, 32])]
    public function testMarginLengthsAndCascade(string $css, int $top, int $bottom): void
    {
        $pages = $this->pages('<p>A</p>B', 'p {'.$css.'}', self::SHEET);
        self::assertSame([[['A', 0, 14 + $top], ['B', 0, 34 + $top + $bottom]]], $this->lines($pages));
    }

    #[TestWith(['<p style="margin:2% 0">A</p>'])]
    #[TestWith(['<p style="margin-bottom:-2px">A</p>'])]
    #[TestWith(['<span style="margin-top:10px">A</span>'])]
    #[TestWith(['<html style="margin-bottom:1%">A'])]
    #[TestWith(['<div style="height:24px"><p style="margin-bottom:5px">A</p></div>'])]
    #[TestWith(['<p style="margin-top:21px">A</p>'])]
    public function testUnusableMargins(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html.'<style>@page {size:96px 40px; margin:0}</style>');
    }
}
