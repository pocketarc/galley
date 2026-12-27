<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Layout\Rectangle;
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
    #[TestWith(['<html style="margin-bottom:1px">A'])]
    #[TestWith(['<div style="height:24px"><p style="margin-bottom:5px">A</p></div>'])]
    #[TestWith(['<p style="margin-top:21px">A</p>'])]
    public function testUnusableMargins(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html.'<style>@page {size:96px 40px; margin:0}</style>');
    }
}
