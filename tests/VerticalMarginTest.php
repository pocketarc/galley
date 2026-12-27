<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class VerticalMarginTest extends PaginationTestCase
{
    private const string SHEET = '@page {size:96px 160px; margin:0}';

    #[TestWith(['<div style="margin-block:min(8px, 1em) max(13px, .5lh)"></div>', 13])]
    #[TestWith(['<div style="margin-block:calc(1em - 7px) calc(.5lh + 3px)"></div>', 13])]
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

    #[TestWith(['auto', 14])]
    #[TestWith(['page', 21])]
    public function testCalculatedMarginsPreserveTheGapAfterAForcedBreak(string $break, int $baseline): void
    {
        $css = 'p {margin-bottom:calc(1em - 7px)} p + p {margin-top:calc(.5lh - 3px); break-before:'.$break.'}';
        $pages = $this->pages('<p>A</p><p>B</p>', $css, '@page {size:96px 48px; margin:0}');
        self::assertSame([[['A', 0, 14]], [['B', 0, $baseline]]], $this->lines($pages));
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
        $pdf = $document->output();
        self::assertSame(1, substr_count($pdf, ' re f'));
        self::assertStringContainsString("1.000000 1.000000 0.000000 rg\n0.00 0.00 360.00 216.00 re f", $pdf);
        self::assertStringContainsString('75.00 130.50 Tm <'.bin2hex('The entire page should be yellow.').'> Tj', $pdf);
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

    #[TestWith(['margin:clamp(8px, 10vh, 20px) auto min(10px, .5lh)', 16, 10])]
    #[TestWith(['margin:1em auto 1lh', 16, 20])]
    #[TestWith(['margin-bottom:min(0px, 2%)', 0, 0])]
    #[TestWith(['margin-bottom:calc(12.5% - 2px)', 0, 10])]
    #[TestWith(['margin-block:8px 7px; margin-top:10px', 10, 7])]
    #[TestWith(['margin:4px 0; margin-block-start:auto; margin-block-end:8px', 0, 8])]
    #[TestWith(['margin-bottom:2rem !important; margin:10vh 0 0', 16, 32])]
    public function testMarginLengthsAndCascade(string $css, int $top, int $bottom): void
    {
        $pages = $this->pages('<p>A</p>B', 'p {'.$css.'}', self::SHEET);
        self::assertSame([[['A', 0, 14 + $top], ['B', 0, 34 + $top + $bottom]]], $this->lines($pages));
    }

    #[TestWith(['margin-block:10% 5%'])]
    #[TestWith(['margin:10% 0 5%'])]
    #[TestWith(['margin-top:calc(5% + 6px); margin-bottom:min(5%, 1em)'])]
    #[TestWith(['margin-block-start:clamp(8px, 10%, 20px); margin-block-end:5%'])]
    public function testPercentageMarginsUseTheParentsContentWidth(string $margin): void
    {
        $css = 'div {width:160px; box-sizing:border-box; padding:0 18px; border:2px solid}'
            .'p {width:60px; '.$margin.'}';
        $pages = $this->pages('<div><p>A</p>B</div>', $css, '@page {size:200px 100px; margin:0}');
        self::assertSame([[['A', 20, 28], ['B', 20, 54]]], $this->lines($pages));
    }

    public function testPercentageMarginsAroundAnEmptyBlockCollapse(): void
    {
        $css = 'div {margin-block:10% 15%} p {margin:5% 0}';
        $body = '<p>A</p><div></div><p>B</p>';
        $rules = '@page {size:200px 100px; margin:0}';
        self::assertSame([[['A', 0, 24], ['B', 0, 74]]], $this->lines($this->pages($body, $css, $rules)));
        $pages = $this->pages($body, $css.'p:last-child {break-before:page}', $rules);
        self::assertSame([[['A', 0, 24]], [['B', 0, 24]]], $this->lines($pages));
    }

    #[TestWith(['break-before:page'])]
    #[TestWith(['page:Wide'])]
    public function testPercentageMarginsFollowTheWidthOfTheSelectedSheet(string $break): void
    {
        $rules = '@page {size:200px 160px; margin:0} @page :first {width:100px}';
        $css = 'div {display:flow-root; background:red; margin:5% 0; '.$break.'} p {margin:10% 0}';
        $pages = $this->pages('X<div><p></p></div>', $css, $rules);
        self::assertEquals([new Rectangle('ff0000', 0, 10, 200, 20)], $pages[1]);
        $pages = $this->pages('X<div><p></p></div>', $css.'p {height:1px}', $rules);
        self::assertEquals([new Rectangle('ff0000', 0, 10, 200, 41)], $pages[1]);
        $pages = $this->pages('X<div><p></p></div>', $css.'p {margin:min(0px, 10%)}', $rules);
        self::assertCount(1, $pages);
        $pages = $this->pages('X<div><p></p></div>', $css.'p {margin:calc(20px - 10%) 0}', $rules);
        self::assertCount(1, $pages);
        $css = 'section {break-after:page} div {display:flow-root; background:red; margin:5% 0} p {margin:10% 0}';
        $pages = $this->pages('<section>X</section><div><p></p></div>Y', $css, $rules);
        self::assertEquals(new Rectangle('ff0000', 0, 10, 200, 20), $pages[1][0]);
        self::assertSame([[['X', 0, 14]], [['Y', 0, 54]]], $this->lines($pages));
    }

    #[TestWith(['break-before:page'])]
    #[TestWith(['page:Wide'])]
    public function testForcedBreakKeepsTheNextPercentageMargin(string $break): void
    {
        $css = 'div {display:flow-root; background:red; margin:5% 0; width:60%} p {margin:10% 0; '.$break.'}';
        $rules = '@page {size:200px 160px; margin:0} @page :first {width:100px}';
        $pages = $this->pages('X<div><p>A</p></div>', $css, $rules);
        self::assertEquals(new Rectangle('ff0000', 0, 10, 120, 44), $pages[1][0]);
        self::assertSame([[['X', 0, 14]], [['A', 0, 36]]], $this->lines($pages));
    }

    public function testAutomaticBreakDropsPercentageMargins(): void
    {
        $css = 'p {margin-bottom:10%} p + p {margin-top:15%}';
        $pages = $this->pages('<p>A</p><p>B</p>', $css, '@page {size:100px 50px; margin:0}');
        self::assertSame([[['A', 0, 14]], [['B', 0, 14]]], $this->lines($pages));
    }

    public function testPercentageMarginsOnTheRootAndBody(): void
    {
        $pages = $this->pages('A', 'html {margin:5%} body {margin:10%}', '@page {size:200px 100px; margin:0}');
        self::assertSame([[['A', 28, 42]]], $this->lines($pages));
    }

    #[TestWith(['top'])]
    #[TestWith(['bottom'])]
    public function testUpstreamMarginsWithTheFinalContainerWidth(string $edge): void
    {
        $path = __DIR__.'/../proof/wpt/css/CSS2/normal-flow/containing-block-percent-margin-'.$edge.'.html';
        $source = file_get_contents($path);
        self::assertIsString($source);
        self::assertSame(1, preg_match('/#container > div \{[^}]+\}/', $source, $rule));
        self::assertSame(1, preg_match('/data-expected-width="(\d+)" data-expected-height="(\d+)"/', $source, $size));
        self::assertSame(1, preg_match('/style\.width = "(\d+px)"/', $source, $width));
        // The WPT script changes the width to 100px before it checks the square. The child's margins remain
        // inside the container when the parent is a flow root, and overflow clipping is not required.
        $css = '#container {display:flow-root; background:blue; width:'.$width[1].'}'.$rule[0];
        $pages = $this->pages('<div id="container"><div></div></div>', $css, '@page {margin:0}');
        self::assertCount(1, $pages);
        self::assertCount(1, $pages[0]);
        $square = $pages[0][0];
        self::assertInstanceOf(Rectangle::class, $square);
        self::assertSame('0000ff', $square->color);
        self::assertEquals([$size[1], $size[2]], [$square->widthPx, $square->heightPx]);
    }

    public function testPercentageMarginsMatchFixedMarginsInThePdf(): void
    {
        $path = __DIR__.'/../proof/fixtures/percentage-block-margins-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $pdf = Pdf::html($html);
        self::assertSame([100, 200], array_column($pdf->papers, 'printableWidthPx'));
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
    }

    #[TestWith(['margin-top:calc(5% - 6px)'])]
    #[TestWith(['margin-bottom:calc(20% - 25px)'])]
    #[TestWith(['margin:0 auto 1.5%'])]
    #[TestWith(['margin-block:1.5% 0'])]
    public function testVerticalMarginsRejectFractionalOrNegativeResults(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="'.$rule.'">X</p>', new Paper(100, 80, 0));
    }

    #[TestWith([''])]
    #[TestWith(['break-before:page'])]
    public function testPercentageMarginsFollowTheCoverBreak(string $break): void
    {
        $rules = '@page {size:200px 160px; margin:0} @page :first {size:99px 20px}';
        $pages = $this->pages('A<p>B</p>C', 'p {margin:10% 0; '.$break.'}', $rules);
        $baseline = $break === '' ? 14 : 34;
        self::assertSame([[['A', 0, 14]], [['B', 0, $baseline], ['C', 0, $baseline + 40]]], $this->lines($pages));
    }

    public function testPercentageMarginsUseTheFirstAndLastWidthsOfASpanningBlock(): void
    {
        $rules = '@page {size:200px 160px; margin:0} @page :first {width:100px}';
        $css = 'div {margin-block:10% 15%} p {break-before:page}';
        $pages = $this->pages('<div>A<p>B</p></div>C', $css, $rules);
        self::assertSame([[['A', 0, 24]], [['B', 0, 14], ['C', 0, 64]]], $this->lines($pages));
    }

    public function testPercentageMarginsInFeatureQueries(): void
    {
        $css = '@supports (margin-block:5% 10%) {p {margin-top:10%}}';
        $pages = $this->pages('<p>A</p>', $css, '@page {size:200px 100px; margin:0}');
        self::assertSame([[['A', 0, 34]]], $this->lines($pages));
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
