<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Layout\Rectangle;

final class FacingPageBottomTest extends PaginationTestCase
{
    private const string PAGES = '@page {size:40px 50px; margin:0} @page:right {width:20px}';
    private const string FIRST = 'A<br>B<br>C<br>D<br>E';
    private const string EDGE = 'section {padding-bottom:10px; border-bottom:1px solid navy; background:red}';
    private const string CHILD = self::FIRST.'<section><p>F</p></section>';
    private const string EMPTY = self::FIRST.'<section><p></p></section>';
    private const string NESTED = self::FIRST.'<section><div><p>F</p></div></section>';
    private const string MARGINS = 'section {background:red; border-bottom:2px solid navy}'
        .'p {margin-bottom:8px} div {margin-bottom:7px}';

    public function testGalleyMovesTheLastLineToFitTheParentsBottomEdge(): void
    {
        $pages = $this->pages('<section><p>ABCDEFGHIJKLMNOP</p></section>', self::EDGE, self::PAGES);
        self::assertSame([[['MN', 0, 14]], [['OP', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 20, 20), $pages[2][0]);
        self::assertEquals(new Rectangle('000080', 0, 30, 40, 1), $pages[3][0]);
    }

    public function testGalleyRewrapsTheChildsLastLineOnANarrowerSheet(): void
    {
        $css = 'section {padding-bottom:50%; background:red}';
        $pages = $this->pages('<section><p>ABCDEFGHIJKL</p></section>', $css, self::PAGES);
        self::assertSame([[['EFGH', 0, 14]], [['IJ', 0, 14], ['KL', 0, 34]]], $this->lines(array_slice($pages, 1)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 20, 50), $pages[2][0]);
    }

    public function testGalleyRecalculatesTheParentsPaddingAndChildsMarginOnTheNewSheet(): void
    {
        $css = 'section {background:red; padding-bottom:25%; border-bottom:1px solid navy}'
            .'p {margin-bottom:25%; background:lime}';
        $pages = $this->pages(self::CHILD, $css, self::PAGES);
        self::assertSame([[['E', 0, 14]], [['F', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('000080', 0, 40, 40, 1), $pages[3][0]);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 40), $pages[3][1]);
        self::assertEquals(new Rectangle('00ff00', 0, 0, 40, 20), $pages[3][2]);
    }

    public function testGalleyCollapsesNestedBottomMarginsBeforeCheckingTheFit(): void
    {
        $pages = $this->pages(self::NESTED, self::MARGINS, self::PAGES);
        self::assertCount(3, $pages);
        self::assertSame([['E', 0, 14], ['F', 0, 34]], $this->lines($pages)[2]);
        self::assertEquals(new Rectangle('000080', 0, 48, 20, 2), $pages[2][1]);
    }

    public function testBottomMarginsStaySeparateAtTwoLevelsOfAFlowRoot(): void
    {
        $css = self::MARGINS.'div {display:flow-root; background:lime}';
        $pages = $this->pages(self::NESTED, $css, self::PAGES);
        self::assertSame([[['E', 0, 14]], [['F', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('000080', 0, 35, 40, 2), $pages[3][0]);
        self::assertEquals(new Rectangle('00ff00', 0, 0, 40, 28), $pages[3][2]);
    }

    public function testGalleyReservesSpaceForTheParentsBottomEdgeOnlyOnTheLastSibling(): void
    {
        $pages = $this->pages(self::FIRST.'<section><p>F</p><p>G</p></section>', self::EDGE, self::PAGES);
        self::assertSame([[['E', 0, 14], ['F', 0, 34]], [['G', 0, 14]]], $this->lines(array_slice($pages, 2)));
    }

    public function testGalleyKeepsTheParentsBottomPaddingWithTextAfterAChild(): void
    {
        $pages = $this->pages(self::FIRST.'<section><p>F</p>G</section>', self::EDGE, self::PAGES);
        self::assertSame([[['E', 0, 14], ['F', 0, 34]], [['G', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('000080', 0, 30, 40, 1), $pages[3][0]);
    }

    #[TestWith([" \n "])]
    #[TestWith(['<span> </span>'])]
    #[TestWith(['<wbr><span></span>'])]
    public function testGalleyIgnoresCollapsedWhitespaceAfterTheLastChildWhenCountingRows(string $suffix): void
    {
        $body = self::FIRST.'<section><p>F</p>'.$suffix.'</section>';
        $pages = $this->pages($body, self::EDGE, self::PAGES);
        self::assertSame([[['E', 0, 14]], [['F', 0, 14]]], $this->lines(array_slice($pages, 2)));
    }

    public function testGalleyPlacesPreservedWhitespaceAfterTheLastChildOnItsOwnLine(): void
    {
        $css = self::EDGE.'section {white-space:pre}';
        $pages = $this->pages(self::FIRST.'<section><p>F</p> </section>', $css, self::PAGES);
        self::assertSame([[['E', 0, 14], ['F', 0, 34]], [[' ', 0, 14]]], $this->lines(array_slice($pages, 2)));
    }

    public function testGalleyMovesTheLastChildsFinalRowAfterAHiddenHeading(): void
    {
        $css = self::PAGES.'@page {size:40px 70px; margin-top:20px; @top-center {content:string(t,last)}}'
            .'section {padding-bottom:11px} h2 {display:none; string-set:t content()}';
        $body = self::FIRST.'<section><h2>H</h2><p>F</p><h2>I</h2></section>G';
        $this->assertPdfPages($css, $body, ['AB', 'CD', 'E', 'F'.'I', 'G'.'I']);
    }

    public function testGalleyMovesTheParentsBottomBorderWithAnEmptyChild(): void
    {
        $css = 'section {border-bottom:2px solid navy} p {height:29px; background:lime}';
        $pages = $this->pages(self::EMPTY, $css, self::PAGES);
        self::assertCount(1, $pages[2]);
        self::assertEquals([
            new Rectangle('000080', 0, 29, 40, 2), new Rectangle('00ff00', 0, 0, 40, 29),
        ], $pages[3]);
    }

    public function testGalleyMovesAHorizontalRuleWithTheParentsBottomPadding(): void
    {
        $css = 'section {padding-bottom:29px; background:red}';
        $pages = $this->pages(self::FIRST.'<section><hr></section>', $css, self::PAGES);
        self::assertCount(1, $pages[2]);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 31), $pages[3][0]);
        self::assertEquals(new Rectangle('808080', 0, 1, 40, 1), $pages[3][2]);
    }

    public function testAnEmptyChildAndItsParentsBorderExactlyFillTheRemainingSpace(): void
    {
        $css = 'section {border-bottom:2px solid navy} p {height:28px}';
        $pages = $this->pages(self::EMPTY, $css, self::PAGES);
        self::assertCount(3, $pages);
        self::assertEquals(new Rectangle('000080', 0, 48, 20, 2), $pages[2][1]);
    }

    #[TestWith(['<br>'])]
    #[TestWith(["\n"])]
    public function testTheLastLineCanEndWithAForcedLineBreak(string $end): void
    {
        $body = self::FIRST.'<section>F'.$end.'</section>';
        $pages = $this->pages($body, self::EDGE.'section {white-space:pre}', self::PAGES);
        self::assertSame([[['E', 0, 14]], [['F', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('000080', 0, 30, 40, 1), $pages[3][0]);
    }

    public function testGalleyMovesAnEmptyLineToFitTheBottomEdge(): void
    {
        $pages = $this->pages(self::FIRST.'<section><br></section>', self::EDGE, self::PAGES);
        self::assertSame([[['E', 0, 14]], [['', 0, 14]]], $this->lines(array_slice($pages, 2)));
    }

    public function testAnEmptyRowTallerThanTheNewSheetDoesNotFit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('automatic page break');
        $this->pages(self::EMPTY, 'section {border-bottom:2px solid navy} p {height:49px}', self::PAGES);
    }

    public function testAChildsBottomMarginCanCollapseThroughAnEmptyBlock(): void
    {
        $css = 'section {border-bottom:2px solid navy} div {padding-top:20px; margin-bottom:4px} p {margin-bottom:9px}';
        $pages = $this->pages(self::FIRST.'<section><div><p></p></div></section>', $css, self::PAGES);
        self::assertEquals([new Rectangle('000080', 0, 29, 40, 2)], $pages[3]);
    }

    public function testPercentagePaddingCanLeaveAMarginOutsideTheBlockOnTheNewSheet(): void
    {
        $css = 'section {padding-bottom:calc(20px - 50%); background:red} p {margin-bottom:3px}';
        $pages = $this->pages(self::CHILD.'G', $css, self::PAGES);
        self::assertSame([[['E', 0, 14]], [['F', 0, 14], ['G', 0, 37]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 20), $pages[3][0]);
    }

    public function testGalleyKeepsTheParentsTopAndBottomEdgesWithItsOnlyRow(): void
    {
        $css = 'section {padding-block:5px 6px; background:red}';
        $pages = $this->pages(self::CHILD, $css, self::PAGES);
        self::assertSame([[['E', 0, 14]], [['F', 0, 19]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 31), $pages[3][0]);
    }

    public function testGalleyMovesTheLastLineToASheetOfADifferentSizeToFitTheBottomEdge(): void
    {
        $pages = $this->pages(self::CHILD, self::EDGE.'@page :nth(4) {height:31px}', self::PAGES);
        self::assertSame([[['E', 0, 14]], [['F', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('000080', 0, 30, 40, 1), $pages[3][0]);
    }

    public function testGalleyChecksForFractionalMarginsOnlyOnTheSheetWhereItPlacesTheRow(): void
    {
        $css = self::EDGE.'@page:right {width:22px} p {margin-bottom:25%}';
        $pages = $this->pages(self::CHILD, $css, self::PAGES);
        self::assertEquals(new Rectangle('000080', 0, 40, 40, 1), $pages[3][0]);
    }

    public function testGalleyKeepsTheLastChildsMarginOutsideAParentWithNoBottomEdge(): void
    {
        $css = 'section {background:red} p {margin-bottom:11px}';
        $pages = $this->pages(self::CHILD.'G', $css, self::PAGES);
        self::assertSame([[['E', 0, 14], ['F', 0, 34]], [['G', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('ff0000', 0, 20, 20, 20), $pages[2][1]);
    }

    public function testGalleyMovesAnEmptyChildWithTheBottomEdgesOfSeveralAncestors(): void
    {
        $css = 'section {border-bottom:2px solid navy} div {padding-bottom:4px; background:lime}'
            .'p {height:25px; background:yellow}';
        $pages = $this->pages(self::FIRST.'<section><div><p></p></div></section>', $css, self::PAGES);
        self::assertEquals([
            new Rectangle('000080', 0, 29, 40, 2), new Rectangle('00ff00', 0, 0, 40, 29),
            new Rectangle('ffff00', 0, 0, 40, 25),
        ], $pages[3]);
    }
}
