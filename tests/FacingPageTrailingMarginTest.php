<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PocketArc\Galley\Layout\Rectangle;

final class FacingPageTrailingMarginTest extends PaginationTestCase
{
    private const string PAGES = '@page {size:40px 50px; margin:0} @page:right {width:20px}';
    private const string FIRST = 'A<br>B<br>C<br>D<br>E';
    private const string LINE = self::FIRST.'<section>F<p></p></section>';
    private const string NESTED = self::FIRST.'<section>F<div><p></p></div></section>';
    private const string ROOT = 'section {display:flow-root; background:red}';
    private const string BORDER = 'section {border-bottom:1px solid navy; background:red}';
    private const string MARGIN = self::ROOT.'p {margin-bottom:11px}';

    public function testGalleyMovesTheLastLineToFitTheMarginOfAnEmptyChild(): void
    {
        $pages = $this->pages(self::LINE, self::MARGIN, self::PAGES);
        self::assertSame([[['E', 0, 14]], [['F', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 31), $pages[3][0]);
    }

    public function testGalleyCollapsesAdjoiningMarginsOfSeveralTrailingEmptyChildren(): void
    {
        $css = self::BORDER.'p {margin-block:4px 8px} div {margin-block:6px 9px}';
        $pages = $this->pages(self::FIRST.'<section>F<p></p><div></div></section>', $css, self::PAGES);
        self::assertCount(3, $pages);
        self::assertEquals(new Rectangle('000080', 0, 49, 20, 1), $pages[2][1]);
    }

    public function testGalleyCollapsesMarginsOf5000EmptySiblingsWithoutMovingEarlierLines(): void
    {
        $body = self::FIRST.'<section>F'.str_repeat('<p></p>', 4999).'<p style="margin-top:11px"></p></section>';
        $pages = $this->pages($body, self::ROOT.'p {margin-bottom:4px}', self::PAGES);
        self::assertSame([[['E', 0, 14]], [['F', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 31), $pages[3][0]);
    }

    public function testGalleyMovesTheLastLineOfAParagraphToFitTheMarginsOfEmptySiblings(): void
    {
        $body = self::FIRST.'<section><p>F</p><div></div></section>';
        $css = self::BORDER.'p {margin-bottom:7px} div {margin-top:10px}';
        $pages = $this->pages($body, $css, self::PAGES);
        self::assertSame([[['E', 0, 14]], [['F', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('000080', 0, 30, 40, 1), $pages[3][0]);
    }

    public function testGalleyRecalculatesTheTrailingMarginOnANarrowerSheet(): void
    {
        $css = self::ROOT.'p {margin-top:30%}';
        $pages = $this->pages('A<br>B<br>C<section>ABCD<p></p></section>', $css, self::PAGES);
        self::assertSame([[['C', 0, 14]], [['AB', 0, 14], ['CD', 0, 34]]], $this->lines(array_slice($pages, 1)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 20, 46), $pages[2][0]);
    }

    public function testGalleyUsesTheParentWidthForATrailingPercentageMargin(): void
    {
        $css = self::BORDER.'section {width:50%} p {margin-top:100%}';
        $pages = $this->pages(self::LINE, $css, self::PAGES);
        self::assertEquals(new Rectangle('000080', 0, 40, 20, 1), $pages[3][0]);
    }

    public function testAParentCanEncloseTheBottomMarginOfAnEmptyGrandchild(): void
    {
        $css = self::BORDER.'div {margin-bottom:4px} p {margin-bottom:10px}';
        $pages = $this->pages(self::FIRST.'<section><div>F<p></p></div></section>', $css, self::PAGES);
        self::assertEquals(new Rectangle('000080', 0, 30, 40, 1), $pages[3][0]);
    }

    public function testGalleyMovesAHorizontalRuleToFitTheMarginOfAnEmptySibling(): void
    {
        $css = self::BORDER.'p {margin-top:28px}';
        $pages = $this->pages(self::FIRST.'<section><hr><p></p></section>', $css, self::PAGES);
        self::assertCount(1, $pages[2]);
        self::assertEquals(new Rectangle('000080', 0, 30, 40, 1), $pages[3][0]);
        self::assertEquals(new Rectangle('808080', 0, 1, 40, 1), $pages[3][3]);
    }

    public function testGalleyCountsTheMarginsOfAnEmptyFlowRootOnce(): void
    {
        $css = self::ROOT.'p {margin-block:14px 19px}';
        $pages = $this->pages(self::FIRST.'<section><p></p></section>', $css, self::PAGES);
        self::assertCount(3, $pages);
        self::assertEquals(new Rectangle('ff0000', 0, 20, 20, 19), $pages[2][1]);
    }

    public function testTextAfterAnEmptyChildHasItsOwnLine(): void
    {
        $body = self::FIRST.'<section>F<p></p>G</section>';
        $pages = $this->pages($body, self::MARGIN, self::PAGES);
        self::assertSame([[['E', 0, 14], ['F', 0, 34]], [['G', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 20), $pages[3][0]);
    }

    public function testAnEmptyChildCanFollowAForcedLineBreak(): void
    {
        $pages = $this->pages(self::FIRST.'<section>F<br><p></p></section>', self::MARGIN, self::PAGES);
        self::assertSame([[['E', 0, 14]], [['F', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 31), $pages[3][0]);
    }

    public function testGalleyGivesAnEmptyElementWithGeneratedTextItsOwnRow(): void
    {
        $pages = $this->pages(self::LINE, self::MARGIN.'p::after {content:"G"}', self::PAGES);
        self::assertSame([[['E', 0, 14], ['F', 0, 34]], [['G', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 31), $pages[3][0]);
    }

    public function testGalleyGeneratesAMarkerForAnEmptyListItem(): void
    {
        $css = self::MARGIN.'@page {width:120px} @page:right {width:80px} p {display:list-item; list-style:inside decimal}';
        $pages = $this->pages(self::LINE, $css, self::PAGES);
        self::assertSame([[['E', 0, 14], ['F', 0, 34]], [['', 28.8, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertSame(['1.'], array_column($pages[3][1]->markers, 'text'));
    }

    public function testTheLastChildCanContainOnlyCollapsedWhitespace(): void
    {
        $body = self::FIRST.'<section>F<p> <span> </span></p></section>';
        $pages = $this->pages($body, self::MARGIN, self::PAGES);
        self::assertSame([[['E', 0, 14]], [['F', 0, 14]]], $this->lines(array_slice($pages, 2)));
    }

    public function testAnEmptyChildWithPaddingOccupiesARow(): void
    {
        $pages = $this->pages(self::LINE, self::MARGIN.'p {padding-top:1px; background:lime}', self::PAGES);
        self::assertSame([['E', 0, 14], ['F', 0, 34]], $this->lines($pages)[2]);
        self::assertEquals([
            new Rectangle('ff0000', 0, 0, 40, 12), new Rectangle('00ff00', 0, 0, 40, 1),
        ], $pages[3]);
    }

    public function testTheLastLineAndTheTrailingMarginMustFitOnTheSameSheet(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('automatic page break');
        $this->pages(self::LINE, self::ROOT.'p {margin-bottom:31px}', self::PAGES);
    }

    public function testGalleyMovesAnIndentedLineToFitTheMarginOfAnEmptyChild(): void
    {
        $pages = $this->pages(self::LINE, self::MARGIN.'section {text-indent:25%}', self::PAGES);
        self::assertSame([[['E', 0, 14]], [['F', 10, 14]]], $this->lines(array_slice($pages, 2)));
    }

    public function testParentAndChildMarginsCanCollapseWhenPaddingBecomesZero(): void
    {
        $css = 'section {padding-bottom:calc(20px - 50%); background:red; margin-bottom:2px} p {margin-bottom:3px}';
        $pages = $this->pages(self::LINE.'G', $css, self::PAGES);
        self::assertSame([[['E', 0, 14]], [['F', 0, 14], ['G', 0, 37]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 20), $pages[3][0]);
    }

    public function testATrailingMarginCanFitExactlyBelowTheLastLine(): void
    {
        $pages = $this->pages(self::LINE, self::ROOT.'p {margin-bottom:10px}', self::PAGES);
        self::assertCount(3, $pages);
        self::assertEquals(new Rectangle('ff0000', 0, 20, 20, 30), $pages[2][1]);
    }

    public function testTrailingEmptyBlocksCanFollowAParagraphThatSpansSheets(): void
    {
        $body = '<section><p>ABCDEFGHIJKLMNOP</p><div></div></section>';
        $pages = $this->pages($body, self::ROOT.'div {margin-bottom:11px}', self::PAGES);
        self::assertSame([[['MN', 0, 14]], [['OP', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 31), $pages[3][0]);
    }

    public function testTheTopAndBottomMarginsOfATrailingEmptyBlockCanCollapseTogether(): void
    {
        $pages = $this->pages(self::LINE, self::ROOT.'p {margin-block:11px 6px}', self::PAGES);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 31), $pages[3][0]);
    }

    public function testGalleyIncludesTheLastChildMarginWhenFittingTheLineBeforeAnEmptyWrapper(): void
    {
        $pages = $this->pages(self::NESTED, self::MARGIN, self::PAGES);
        self::assertSame([[['E', 0, 14]], [['F', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 31), $pages[3][0]);
    }

    public function testMarginsCollapseThroughSeveralLevelsOfEmptyBlocks(): void
    {
        $css = self::BORDER.'p {margin-block:2px 9px} div {margin-block:8px 4px}';
        $body = self::FIRST.'<section>F<div><div><p></p></div></div></section>';
        $pages = $this->pages($body, $css, self::PAGES);
        self::assertCount(3, $pages);
        self::assertEquals(new Rectangle('000080', 0, 49, 20, 1), $pages[2][1]);
    }

    public function testEachNestedPercentageMarginUsesItsContainingBlockWidth(): void
    {
        $css = self::BORDER.'div {width:50%} p {margin-top:100%}';
        $pages = $this->pages(self::NESTED, $css, self::PAGES);
        self::assertEquals(new Rectangle('000080', 0, 40, 40, 1), $pages[3][0]);
    }

    public function testGalleyRecalculatesNestedEmptyBlockWidthsAfterAPageBreak(): void
    {
        $css = self::ROOT.'div {width:50%} p {margin-top:60%}';
        $pages = $this->pages('A<br>B<br>C<section>ABCD<div><p></p></div></section>', $css, self::PAGES);
        self::assertSame([[['C', 0, 14]], [['AB', 0, 14], ['CD', 0, 34]]], $this->lines(array_slice($pages, 1)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 20, 46), $pages[2][0]);
    }

    public function testOnlyTheLargestMarginCountsAcrossEmptySiblings(): void
    {
        $css = self::ROOT.'div {margin-bottom:4px} div p {margin-bottom:11px} section > p {margin-top:7px}';
        $body = self::FIRST.'<section>F<div><p></p><p></p></div><p></p></section>';
        $pages = $this->pages($body, $css, self::PAGES);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 31), $pages[3][0]);
    }

    public function testAFlowRootWithAChildMarginCanHaveItsOwnRow(): void
    {
        $css = self::MARGIN.'div {display:flow-root; background:lime}';
        $pages = $this->pages(self::NESTED, $css, self::PAGES);
        self::assertSame([['E', 0, 14], ['F', 0, 34]], $this->lines($pages)[2]);
        self::assertEquals([
            new Rectangle('ff0000', 0, 0, 40, 11), new Rectangle('00ff00', 0, 0, 40, 11),
        ], $pages[3]);
    }

    public function testGalleyExcludesEmptyBlockMarginsBeforeTextWhenFittingTheLastLine(): void
    {
        $css = self::ROOT.'p {margin-bottom:10px}';
        $pages = $this->pages(self::FIRST.'<section><div><p></p>F</div></section>', $css, self::PAGES);
        self::assertCount(3, $pages);
        self::assertSame([['E', 0, 14], ['F', 0, 44]], $this->lines($pages)[2]);
    }

    public function testGalleyCanMoveAHorizontalRuleToTheNextSheetWhenEmptyWrappersFollow(): void
    {
        $css = self::BORDER.'p {margin-bottom:28px}';
        $pages = $this->pages(self::FIRST.'<section><hr><div><p></p></div></section>', $css, self::PAGES);
        self::assertCount(1, $pages[2]);
        self::assertEquals(new Rectangle('000080', 0, 30, 40, 1), $pages[3][0]);
        self::assertEquals(new Rectangle('808080', 0, 1, 40, 1), $pages[3][3]);
    }

    public function testGalleyKeepsMarginsOfBlocksWithTextSeparateFromLaterEmptySiblings(): void
    {
        $css = self::ROOT.'div p {margin-bottom:9px} section > p {margin-bottom:2px}';
        $body = self::FIRST.'<section><div><p></p>F</div><p></p></section>';
        $pages = $this->pages($body, $css, self::PAGES);
        self::assertSame([[['E', 0, 14]], [['F', 0, 23]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 31), $pages[3][0]);
    }

    public function testAWrapperWithGeneratedTextHasItsOwnRow(): void
    {
        $pages = $this->pages(self::NESTED, self::MARGIN.'div::before {content:"G"}', self::PAGES);
        self::assertSame([[['E', 0, 14], ['F', 0, 34]], [['G', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 31), $pages[3][0]);
    }

    public function testTheCollapsedMarginMustFitOnTheNewSheet(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('automatic page break');
        $this->pages(self::NESTED, self::ROOT.'p {margin-bottom:31px}', self::PAGES);
    }

    public function testGalleyCanMoveTheLastLineOfALongParagraphToTheNextSheetForNestedMargins(): void
    {
        $body = '<section><p>ABCDEFGHIJKLMNOP</p><div><div></div></div></section>';
        $pages = $this->pages($body, self::ROOT.'div div {margin-top:11px}', self::PAGES);
        self::assertSame([[['MN', 0, 14]], [['OP', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 31), $pages[3][0]);
    }

    public function testAnEmptyFlowRootWithEmptyChildrenAddsNoRowAfterTheLastLine(): void
    {
        $css = self::ROOT.'div {display:flow-root; margin-bottom:11px}';
        $pages = $this->pages(self::NESTED, $css, self::PAGES);
        self::assertSame([[['E', 0, 14]], [['F', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 31), $pages[3][0]);
    }

    public function testTheLastLineIncludesTheOuterMarginOfAnEmptyScrollContainer(): void
    {
        $css = self::ROOT.'div {overflow:hidden; margin-bottom:11px}';
        $pages = $this->pages(self::NESTED, $css, self::PAGES);
        self::assertSame([[['E', 0, 14]], [['F', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 31), $pages[3][0]);
    }

    public function testTheLastLineMovesWithACollapsedMarginWhenPaddingResolvesToZero(): void
    {
        $css = self::ROOT.'p {padding-top:calc(25% - 10px); margin-bottom:11px}';
        $pages = $this->pages(self::LINE, $css, self::PAGES);
        self::assertSame([[['E', 0, 14]], [['F', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 31), $pages[3][0]);
    }

    public function testAnEmptyBlockGainsPaddingAfterTheLineMoves(): void
    {
        $css = self::ROOT.'p {padding-bottom:calc(25% - 5px); margin-bottom:11px; background:lime}';
        $pages = $this->pages(self::LINE, $css, self::PAGES);
        self::assertSame([[['E', 0, 14]], [['F', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 36), $pages[3][0]);
        self::assertEquals(new Rectangle('00ff00', 0, 20, 40, 5), $pages[3][2]);
    }

    public function testANestedChildGainsARowOnAWiderSheet(): void
    {
        $css = self::ROOT.'div {margin-bottom:11px} p {padding-top:calc(25% - 5px); background:lime}';
        $pages = $this->pages(self::NESTED, $css, self::PAGES);
        self::assertSame([[['E', 0, 14]], [['F', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 36), $pages[3][0]);
        self::assertEquals(new Rectangle('00ff00', 0, 20, 40, 5), $pages[3][2]);
    }

    public function testAnEmptyFlowRootGainsARowWhenAChildMarginBecomesPositive(): void
    {
        $css = self::ROOT.'div {display:flow-root; margin-bottom:11px; background:lime}'
            .'p {margin-top:calc(25% - 5px)}';
        $pages = $this->pages(self::NESTED, $css, self::PAGES);
        self::assertSame([[['E', 0, 14]], [['F', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 36), $pages[3][0]);
        self::assertEquals(new Rectangle('00ff00', 0, 20, 40, 5), $pages[3][2]);
    }

    public function testAnEmptyFlowRootWithAPositiveChildMarginHasItsOwnRow(): void
    {
        $css = self::ROOT.'div {display:flow-root; margin-bottom:11px; background:lime} p {margin-top:25%}';
        $pages = $this->pages(self::NESTED, $css, self::PAGES);
        self::assertSame([['E', 0, 14], ['F', 0, 34]], $this->lines($pages)[2]);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 21), $pages[3][0]);
        self::assertEquals(new Rectangle('00ff00', 0, 0, 40, 10), $pages[3][1]);
    }

    public function testOnlyMarginsAfterTheLastPaddedSiblingCountTowardItsRow(): void
    {
        $body = self::FIRST.'<section>F<p></p><div></div><p></p></section>';
        $css = self::ROOT.'div {padding-bottom:10%; background:lime}'
            .'p {padding-top:calc(25% - 10px); margin-block:2px 8px}';
        $pages = $this->pages($body, $css, self::PAGES);
        self::assertSame([['E', 0, 14], ['F', 0, 34]], $this->lines($pages)[2]);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 12), $pages[3][0]);
        self::assertEquals(new Rectangle('00ff00', 0, 0, 40, 4), $pages[3][1]);
    }

    public function testTheLastLineOfAChildMovesWithALaterEmptySibling(): void
    {
        $body = self::FIRST.'<section><p>F</p><div></div></section>';
        $css = self::ROOT.'div {padding-top:calc(25% - 10px); margin-bottom:11px}';
        $pages = $this->pages($body, $css, self::PAGES);
        self::assertSame([[['E', 0, 14]], [['F', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 31), $pages[3][0]);
    }

    public function testAForcedLineBreakPrecedesAnEmptyBlockWithZeroPadding(): void
    {
        $body = self::FIRST.'<section>F<br><p></p></section>';
        $css = self::ROOT.'p {padding-top:calc(25% - 10px); margin-bottom:11px}';
        $pages = $this->pages($body, $css, self::PAGES);
        self::assertSame([[['E', 0, 14]], [['F', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 31), $pages[3][0]);
    }

    public function testAHorizontalRuleMovesWithAChildWhosePaddingIsZero(): void
    {
        $body = self::FIRST.'<section><hr><p></p></section>';
        $css = self::BORDER.'p {padding-top:calc(25% - 10px); margin-bottom:28px}';
        $pages = $this->pages($body, $css, self::PAGES);
        self::assertCount(1, $pages[2]);
        self::assertEquals(new Rectangle('000080', 0, 30, 40, 1), $pages[3][0]);
        self::assertEquals(new Rectangle('808080', 0, 1, 40, 1), $pages[3][3]);
    }

    public function testTheLastLineSplitsBeforeAnEmptyBlockGainsPadding(): void
    {
        $css = self::ROOT.'p {padding-bottom:calc(8px - 20%); margin-bottom:30%; background:lime}';
        $pages = $this->pages('A<br>B<br>C<section>ABCD<p></p></section>', $css, self::PAGES);
        self::assertSame([[['C', 0, 14]], [['AB', 0, 14], ['CD', 0, 34]]], $this->lines(array_slice($pages, 1)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 20, 50), $pages[2][0]);
        self::assertEquals(new Rectangle('00ff00', 0, 40, 20, 4), $pages[2][3]);
    }

    public function testManyEmptyBlocksWithCalculatedPaddingCanFollowTheLastRow(): void
    {
        $body = self::FIRST.'<section>F'.str_repeat('<p></p>', 1000).'</section>';
        $css = self::ROOT.'p {padding-top:calc(25% - 10px); margin-bottom:11px}';
        $pages = $this->pages($body, $css, self::PAGES);
        self::assertSame([[['E', 0, 14]], [['F', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 31), $pages[3][0]);
    }

    public function testTheSectionBorderStaysWithTheLastPaddedBlock(): void
    {
        $body = self::FIRST.'<section>F<p></p><div></div></section>';
        $css = self::BORDER.'p {padding-top:10%; background:lime}'
            .'div {padding-top:calc(25% - 10px); margin-bottom:8px}';
        $pages = $this->pages($body, $css, self::PAGES);
        self::assertSame([['E', 0, 14], ['F', 0, 34]], $this->lines($pages)[2]);
        self::assertEquals(new Rectangle('000080', 0, 12, 40, 1), $pages[3][0]);
        self::assertEquals(new Rectangle('00ff00', 0, 0, 40, 4), $pages[3][2]);
    }

    public function testTheFirstLineStaysInPlaceAfterAWidthDependentEmptyBlock(): void
    {
        $body = self::FIRST.'<section>F<p></p>G</section>';
        $css = self::ROOT.'p {padding-top:calc(25% - 10px); margin-bottom:11px}';
        $pages = $this->pages($body, $css, self::PAGES);
        self::assertSame([[['E', 0, 14], ['F', 0, 34]], [['G', 0, 14]]], $this->lines(array_slice($pages, 2)));
    }

    public function testTheParentWidthDeterminesThePercentageMarginInANestedFlowRoot(): void
    {
        $css = self::ROOT.'div {display:flow-root; width:50%; margin-bottom:11px; background:lime}'
            .'p {margin-top:calc(50% - 5px)}';
        $pages = $this->pages(self::NESTED, $css, self::PAGES);
        self::assertSame([[['E', 0, 14]], [['F', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 36), $pages[3][0]);
        self::assertEquals(new Rectangle('00ff00', 0, 20, 20, 5), $pages[3][2]);
    }
}
