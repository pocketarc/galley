<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Layout\Rectangle;

final class FacingPageHeightTest extends PaginationTestCase
{
    private const string PAGES = '@page {size:40px 40px; margin:0} @page:right {width:20px}';
    private const string FULL = 'A<br>B<br>C<br>D';
    private const string HALF = 'A<br>B<br>C';
    private const string EMPTY = self::HALF.'<p></p>DEFGHIJ';

    public function testAFixedHeightHorizontalRuleCanAppearAtTheTopOfANarrowSheet(): void
    {
        $css = 'hr {height:4px; width:50%; border:0; background:navy}';
        $pages = $this->pages(self::FULL.'<hr>EFGHIJ', $css, self::PAGES);
        self::assertEquals(new Rectangle('000080', 5, 0, 10, 4), $pages[2][0]);
        self::assertSame([[['EF', 0, 18]], [['GHIJ', 0, 14]]], $this->lines(array_slice($pages, 2)));
    }

    public function testGalleyCanReserveSpaceForAHorizontalRuleWithoutPaintingIt(): void
    {
        $pages = $this->pages(self::FULL.'<hr>EFGHIJ', 'hr {height:4px; border:0}', self::PAGES);
        self::assertCount(1, $pages[2]);
        self::assertSame([['EF', 0, 18]], $this->lines($pages)[2]);
    }

    #[TestWith(['height'])]
    #[TestWith(['min-height'])]
    #[TestWith(['block-size'])]
    public function testAFixedHeightEmptyBlockCanFillTheRemainingSpace(string $property): void
    {
        $pages = $this->pages(self::EMPTY, 'p {'.$property.':20px; background:red}', self::PAGES);
        self::assertContainsEquals(new Rectangle('ff0000', 0, 20, 40, 20), $pages[1]);
        self::assertSame([['DE', 0, 14], ['FG', 0, 34]], $this->lines($pages)[2]);
    }

    public function testGalleyMovesAnEmptyBlockToTheNextSheetIfItIsOnePixelTooTall(): void
    {
        $pages = $this->pages(self::EMPTY, 'p {height:21px; background:red}', self::PAGES);
        self::assertCount(1, $pages[1]);
        self::assertEquals([new Rectangle('ff0000', 0, 0, 20, 21)], $pages[2]);
        self::assertSame([['DEFG', 0, 14], ['HIJ', 0, 34]], $this->lines($pages)[3]);
    }

    public function testPaddingCountsTowardTheHeightOfAnEmptyBorderBox(): void
    {
        $css = 'p {box-sizing:border-box; height:20px; padding-block:25%; background:red content-box}';
        $pages = $this->pages(self::FULL.'<p></p>EFGHIJ', $css, self::PAGES);
        self::assertEquals(new Rectangle('ff0000', 0, 5, 20, 10), $pages[2][0]);
        self::assertSame([['EF', 0, 34]], $this->lines($pages)[2]);
    }

    public function testGalleyAddsPaddingToTheHeightOfAnEmptyContentBox(): void
    {
        $pages = $this->pages(self::EMPTY, 'p {height:10px; padding-block:25%; background:red}', self::PAGES);
        self::assertCount(1, $pages[1]);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 20, 20), $pages[2][0]);
        self::assertSame([['DE', 0, 34]], $this->lines($pages)[2]);
    }

    public function testAnEmptyBorderBoxCanHaveLessPaddingOnTheNextSheet(): void
    {
        $css = 'p {box-sizing:border-box; height:21px; padding-block:25%; background:red content-box}';
        $pages = $this->pages(self::EMPTY, $css, self::PAGES);
        self::assertEquals([new Rectangle('ff0000', 0, 5, 20, 11)], $pages[2]);
    }

    public function testAnEmptyBorderBoxCanGrowToFitItsPaddingOnAWiderSheet(): void
    {
        $css = 'p {box-sizing:border-box; height:15px; padding-block:25%; background:red}';
        $pages = $this->pages(self::FULL.'<br>E<br>F<p></p>GHIJKL', $css, self::PAGES);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 20), $pages[3][0]);
        self::assertSame([['GHIJ', 0, 34]], $this->lines($pages)[3]);
    }

    public function testTheFixedHeightOfABorderBoxIncludesTheTopAndBottomBorders(): void
    {
        $css = 'p {box-sizing:border-box; height:20px; border-block:2px solid navy; background:red}';
        $pages = $this->pages(self::FULL.'<p></p>EFGHIJ', $css, self::PAGES);
        self::assertContainsEquals(new Rectangle('000080', 0, 0, 20, 2), $pages[2]);
        self::assertContainsEquals(new Rectangle('000080', 0, 18, 20, 2), $pages[2]);
        self::assertContainsEquals(new Rectangle('ff0000', 0, 2, 20, 16), $pages[2]);
        self::assertSame([['EF', 0, 34]], $this->lines($pages)[2]);
    }

    #[TestWith(['auto', 0])]
    #[TestWith(['keep', 5])]
    public function testAFixedHeightEmptyBlockCanRetainItsTopMargin(string $mode, int $top): void
    {
        $css = 'p {height:12px; margin-top:25%; margin-break:'.$mode.'; background:red}';
        $pages = $this->pages(self::EMPTY, $css, self::PAGES);
        self::assertEquals(new Rectangle('ff0000', 0, $top, 20, 12), $pages[2][0]);
        self::assertSame([['DE', 0, 26 + $top]], $this->lines($pages)[2]);
    }

    public function testAnEmptyBlockWithAMinimumHeightCanStartInsideAPaddedParent(): void
    {
        $css = 'section {padding-top:10px; background:lime} p {min-height:12px; background:red}';
        $pages = $this->pages(self::HALF.'<section><p></p>DEFGHIJ</section>', $css, self::PAGES);
        self::assertEquals([new Rectangle('00ff00', 0, 0, 20, 22), new Rectangle('ff0000', 0, 10, 20, 12)], $pages[2]);
        self::assertSame([['DEFG', 0, 14], ['HIJ', 0, 34]], $this->lines($pages)[3]);
    }

    #[TestWith([18, 18])]
    #[TestWith([4, 7])]
    public function testAChildMarginCanCountTowardTheMinimumHeightOfAFlowRoot(int $minimum, int $height): void
    {
        $css = 'section {display:flow-root; min-height:'.$minimum.'px; background:lime} p {margin-block:5px 7px}';
        $pages = $this->pages(self::HALF.'<section><p></p></section>DEFGHIJ', $css, self::PAGES);
        self::assertContainsEquals(new Rectangle('00ff00', 0, 20, 40, $height), $pages[1]);
        self::assertSame([['DE', 0, 14], ['FG', 0, 34]], $this->lines($pages)[2]);
    }

    public function testGalleyCanReduceAnEmptyBlocksHeightToMeetAHeightLimit(): void
    {
        $pages = $this->pages(self::EMPTY, 'p {height:22px; max-height:18px; background:red}', self::PAGES);
        self::assertContainsEquals(new Rectangle('ff0000', 0, 20, 40, 18), $pages[1]);
    }

    public function testAnEmptyBlockCanHaveAnIntrinsicHeight(): void
    {
        $css = 'p {contain-intrinsic-height:12px; background:red}';
        $pages = $this->pages(self::FULL.'<p hidden=until-found>A</p>EFGHIJ', $css, self::PAGES);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 20, 12), $pages[2][0]);
        self::assertSame([['EF', 0, 26]], $this->lines($pages)[2]);
    }

    public function testFixedHeightEmptyBlocksCanFillAnEntireSheet(): void
    {
        $body = self::FULL.str_repeat('<p></p>', 4).'EFGHIJ';
        $pages = $this->pages($body, 'p {height:10px; background:red}', self::PAGES);
        self::assertCount(4, $pages[2]);
        foreach ($pages[2] as $i => $box) {
            self::assertEquals(new Rectangle('ff0000', 0, 10 * $i, 20, 10), $box);
        }
        self::assertSame([['EFGH', 0, 14], ['IJ', 0, 34]], $this->lines($pages)[3]);
    }

    public function testAnEmptyBlockWithZeroHeightTakesUpNoSpace(): void
    {
        $pages = $this->pages(self::FULL.'<p></p>EFGHIJ', 'p {height:0; background:red}', self::PAGES);
        self::assertCount(2, $pages[2]);
        self::assertSame([['EF', 0, 14], ['GH', 0, 34]], $this->lines($pages)[2]);
    }

    public function testAFixedHeightEmptyBlockCanAppearOnTheFirstSheet(): void
    {
        $pages = $this->pages('<p></p>ABCDEFGHIJKLMNOP', 'p {height:12px; background:red}', self::PAGES);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 20, 12), $pages[0][0]);
        self::assertSame([
            [['AB', 0, 26]], [['CDEF', 0, 14], ['GHIJ', 0, 34]], [['KL', 0, 14], ['MN', 0, 34]], [['OP', 0, 14]],
        ], $this->lines($pages));
    }

    public function testADocumentCanEndWithAFixedHeightEmptyBlock(): void
    {
        $pages = $this->pages(self::FULL.'<p></p>', 'p {height:12px; background:red}', self::PAGES);
        self::assertCount(3, $pages);
        self::assertEquals([new Rectangle('ff0000', 0, 0, 20, 12)], $pages[2]);
    }

    public function testFixedHeightEmptyBlocksMustFitOnOneSheet(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not fit in the printable area');
        $this->pages(self::FULL.'<p></p>EFGHIJ', 'p {height:41px}', self::PAGES);
    }

    public function testAChildMarginMustFitInsideAFixedHeightEmptyFlowRoot(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("The content exceeds the block's fixed height.");
        $css = 'section {display:flow-root; height:4px} p {margin-block:5px 7px}';
        $this->pages(self::FULL.'<section><p></p></section>EFGHIJ', $css, self::PAGES);
    }

    #[TestWith(['height'])]
    #[TestWith(['min-height'])]
    public function testBlocksWithChildRowsMustHaveAutomaticHeight(string $property): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('automatic page break');
        $css = 'section {'.$property.':20px} p {height:10px}';
        $this->pages(self::FULL.'<section><p></p></section>EFGHIJ', $css, self::PAGES);
    }

    public function testBlocksWithTextMustHaveAutomaticHeight(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('automatic page break');
        $this->pages(self::FULL.'<p>E</p>FGHIJKLMN', 'p {height:21px}', self::PAGES);
    }
}
