<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Layout\Clip;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class LayoutContainmentTest extends PaginationTestCase
{
    private const string SHEET = '@page {size:160px 120px;margin:10px}';
    private const string FRAME = 'section {contain:layout;border-top:2px solid red;border-bottom:4px solid blue;padding:3px 0}';
    private const string NUMBERS = 'body {counter-reset:n} p {counter-increment:n} p::before {content:counters(n,".")}';
    private const string BODY = '<p>A</p><section><p>B</p></section><p>C</p>';

    public function testChildMarginsStayInsideTheBlockWithLayoutContainment(): void
    {
        $css = 'section {margin:5px 0;contain:layout} section p {margin:7px 0}';
        $pages = $this->pages(self::BODY, $css, self::SHEET);
        self::assertSame([[['A', 10, 24], ['B', 10, 56], ['C', 10, 88]]], $this->lines($pages));
        self::assertNull($pages[0][1]->clip);
    }

    public function testOverflowRemainsVisibleWithLayoutContainment(): void
    {
        $html = '<style>section {contain:layout} p {outline:4px solid navy}</style><section><p>Orders</p></section>';
        self::assertSame(Pdf::html(str_replace('contain:layout', 'display:flow-root', $html))->output(),
            Pdf::html($html)->output());
        self::assertNotSame(Pdf::html(str_replace('contain:layout', 'contain:paint', $html))->output(),
            Pdf::html($html)->output());
    }

    #[TestWith(['layout paint', false, true])]
    #[TestWith(['paint layout', false, true])]
    #[TestWith(['layout style', true, false])]
    #[TestWith(['style layout', true, false])]
    #[TestWith(['style paint layout', true, true])]
    #[TestWith(['paint style layout', true, true])]
    #[TestWith(['layout paint style', true, true])]
    #[TestWith(['layout style paint', true, true])]
    #[TestWith(['paint layout style', true, true])]
    #[TestWith(['STYLE   layout PAINT', true, true])]
    #[TestWith(['content', true, true])]
    public function testContainmentTypesCanAppearInAnyOrder(string $value, bool $scoped, bool $clipped): void
    {
        $css = self::NUMBERS.'section {contain:'.$value.'} section p {break-before:page}';
        $this->assertPdfPages($css, self::BODY, ['1A', $scoped ? '1.1B2C' : '2B3C']);
        $pages = $this->pages(self::BODY, $css.self::FRAME.'section {contain:'.$value.'}', self::SHEET);
        self::assertEquals(new Rectangle('ff0000', 10, 30, 140, 2), $pages[0][1]);
        self::assertEquals($clipped ? new Clip(10, 10, 150, 33) : null, $pages[1][1]->clip);
    }

    public function testContentIsEquivalentToLayoutStyleAndPaintContainment(): void
    {
        $html = '<style>'.self::NUMBERS.self::FRAME.'section {contain:content} section p {break-after:page}</style>'.self::BODY;
        self::assertSame(Pdf::html(str_replace('contain:content', 'contain:layout style paint', $html))->output(),
            Pdf::html($html)->output());
    }

    #[TestWith(['layout', '1A2B3C'])]
    #[TestWith(['layout style', '1A1.1B2C'])]
    #[TestWith(['content', '1A1.1B2C'])]
    public function testCountersHaveNoSeparateScopeWithLayoutContainmentAlone(string $value, string $expected): void
    {
        $this->assertPdfPages(self::NUMBERS.'section {contain:'.$value.'}', self::BODY, [$expected]);
    }

    #[TestWith(['layout layout'])]
    #[TestWith(['layout layout style'])]
    #[TestWith(['layout none'])]
    #[TestWith(['content style'])]
    #[TestWith(['inherit layout'])]
    #[TestWith(['content layout'])]
    #[TestWith(['layout style paint style'])]
    #[TestWith(['layout strict'])]
    #[TestWith(['size layout'])]
    public function testInvalidContainmentValuesAreRejected(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<section style="contain:'.$value.'">A</section>');
    }

    #[TestWith(['section {--c:layout;contain:var(--c)}', true])]
    #[TestWith(['section {contain:var(--c,content)}', true])]
    #[TestWith(['section {contain:layout!important;contain:paint}', true])]
    #[TestWith(['section {contain:layout;contain:unset}', false])]
    #[TestWith(['section {contain:content;contain:revert}', false])]
    #[TestWith(['@layer a {section {contain:layout}} @layer b {section {contain:revert-layer}}', true])]
    #[TestWith(['@supports (contain:layout paint style) {section {contain:content}}', true])]
    #[TestWith(['@media screen {section {contain:layout}}', false])]
    public function testContainmentMatchesTheWinningDeclaration(string $css, bool $contained): void
    {
        $this->assertPdfPages($css.'p {break-before:page}', '<section><p>A</p></section>', $contained ? ['', 'A'] : ['A']);
    }

    public function testABlockCanInheritLayoutContainmentFromAnInlineElement(): void
    {
        $css = 'span {contain:layout} b, i {display:block} b {contain:inherit} i {break-before:page}';
        $this->assertPdfPages($css, '<span><b><i>A</i></b></span>', ['', 'A']);
        $this->assertPdfPages($css, '<span><i>A</i></span>', ['A']);
    }

    public function testAChildCanInheritContainmentFromDisclosureContent(): void
    {
        $css = 'details::details-content {contain:content} section {contain:inherit} p {break-before:page}';
        $body = '<details open><summary>A</summary><section><p>B</p></section></details>';
        $pages = $this->pages($body, $css.'section {border-top:2px solid red}', self::SHEET);
        self::assertEquals(new Rectangle('ff0000', 10, 30, 140, 2), $pages[0][2]);
        self::assertSame(['B'], array_column($pages[1], 'text'));
    }

    public function testTopBorderStaysOnThePreviousPageAfterAForcedBreakBeforeTheFirstChild(): void
    {
        $pages = $this->pages(self::BODY, self::FRAME.'section p {break-before:page}', self::SHEET);
        self::assertSame([[['A', 10, 24]], [['B', 10, 24], ['C', 10, 51]]], $this->lines($pages));
        self::assertEquals(new Rectangle('ff0000', 10, 30, 140, 2), $pages[0][1]);
        self::assertEquals(new Rectangle('0000ff', 10, 33, 140, 4), $pages[1][0]);
    }

    public function testBottomBorderAppearsOnTheNextPageAfterAForcedBreakAfterTheLastChild(): void
    {
        $pages = $this->pages(self::BODY, self::FRAME.'section p {break-after:page}', self::SHEET);
        self::assertSame([[['A', 10, 24], ['B', 10, 49]], [['C', 10, 31]]], $this->lines($pages));
        self::assertEquals(new Rectangle('ff0000', 10, 30, 140, 2), $pages[0][1]);
        self::assertEquals(new Rectangle('0000ff', 10, 13, 140, 4), $pages[1][0]);
    }

    public function testAChildCanAppearOnASeparatePageFromBothBordersAfterForcedBreaks(): void
    {
        $css = self::FRAME.'p {break-before:page;break-after:page}';
        $pages = $this->pages('<section><p>B</p></section>', $css, self::SHEET);
        self::assertSame([[], [['B', 10, 24]], []], $this->lines($pages));
        self::assertEquals([new Rectangle('ff0000', 10, 10, 140, 2)], $pages[0]);
        self::assertEquals([new Rectangle('0000ff', 10, 13, 140, 4)], $pages[2]);
    }

    #[TestWith(['left', 2])]
    #[TestWith(['right', 3])]
    public function testThePageAfterAContainedBreakIsOnTheRequestedSide(string $side, int $count): void
    {
        $html = '<style>@page {size:120px 60px;margin:0} @page :left {width:150px}'
            .'section {contain:layout} p {break-before:'.$side.'}</style><section><p>B</p></section>';
        $pdf = Pdf::html($html);
        self::assertCount($count, $pdf->papers);
        self::assertSame(120, $pdf->paper->widthPx);
        self::assertSame($side === 'left' ? 150 : 120, $pdf->papers[$count - 1]->widthPx);
    }

    public function testTheFirstChildCanStartOnANamedPageAfterAContainedBreak(): void
    {
        $html = '<style>@page {size:120px 80px;margin:0} @page Cover {size:160px 120px}'
            .'section {page:Cover;contain:layout;padding-top:10%;border-top:2px solid} p {page:Next;break-before:page}'
            .'</style><section><p>B</p></section>';
        self::assertEquals([new Paper(160, 120, 0), new Paper(120, 80, 0)], Pdf::html($html)->papers);
        $pages = $this->pages($html, '', '');
        self::assertEquals([new Rectangle('000000', 0, 0, 160, 2)], $pages[0]);
        self::assertSame([[], [['B', 0, 14]]], $this->lines($pages));
    }

    public function testViewportUnitsRemainRelativeToTheFirstPageWithContainment(): void
    {
        $css = '@page {size:160px 120px;margin:0} @page :first {width:120px}'
            .'section {contain:layout} p {width:50vw;background:navy;break-before:page}';
        $pages = $this->pages('<section><p>B</p></section>', $css, '');
        self::assertEquals(new Rectangle('000080', 0, 0, 60, 20), $pages[1][0]);
    }

    #[TestWith(['before'])]
    #[TestWith(['after'])]
    public function testForcedBreaksOnEmptyChildrenStayInsideAContainedBlock(string $side): void
    {
        $css = self::FRAME.'p {break-'.$side.':page}';
        $pages = $this->pages('<section><p></p></section>', $css, self::SHEET);
        self::assertEquals([[new Rectangle('ff0000', 10, 10, 140, 2)], [new Rectangle('0000ff', 10, 13, 140, 4)]], $pages);
    }

    public function testHiddenChildrenDoNotCausePageBreaks(): void
    {
        $css = self::FRAME.'p {break-before:page;break-after:page}';
        $this->assertPdfPages($css, '<section><p hidden>A</p>B<p hidden>C</p></section>', ['B']);
    }

    public function testForcedBreaksOnGeneratedContentStayInsideAContainedBlock(): void
    {
        $css = self::FRAME.'section::before {content:"A";display:block;break-before:page}'
            .'section::after {content:"C";display:block;break-after:page}';
        $this->assertPdfPages($css, '<section>B</section>', ['', 'ABC', '']);
    }

    public function testBreakPropagationStopsAtTheNearestLayoutContainer(): void
    {
        $css = self::FRAME.'div {contain:layout;border-top:1px solid} p {break-before:page}';
        $pages = $this->pages('<section><div><aside><p>A</p></aside></div></section>', $css, self::SHEET);
        self::assertSame([[], [['A', 10, 24]]], $this->lines($pages));
        self::assertEquals(new Rectangle('ff0000', 10, 10, 140, 2), $pages[0][0]);
        self::assertEquals(new Rectangle('000000', 10, 15, 140, 1), $pages[0][1]);
    }

    public function testTheContainersOwnBreaksStayOutsideItsBorders(): void
    {
        $css = self::FRAME.'section, section p {break-before:page;break-after:page}';
        $this->assertPdfPages($css, self::BODY, ['A', '', 'B', '', 'C']);
    }

    #[TestWith(['html'])]
    #[TestWith(['body'])]
    #[TestWith(['html, body'])]
    public function testPageBreaksCanStayInsideTheRootAndBodyElements(string $selector): void
    {
        $this->assertPdfPages($selector.' {contain:layout} p {break-before:page;break-after:page}', '<p>A</p>', ['', 'A', '']);
    }

    public function testTheLayoutContainersLinkTargetStaysOnItsFirstSheet(): void
    {
        $css = self::FRAME.'section p {break-before:page} a::after {content:target-counter(attr(href),page)}';
        $body = '<section id="x"><p id="y">B</p></section><a href="#x">X</a><a href="#y">Y</a>';
        $this->assertPdfPages($css, $body, ['', 'BX1Y2']);
    }

    public function testAContainedBlockCanSpanSeveralPages(): void
    {
        $css = '@page {size:120px 40px;margin:0} section {contain:layout}';
        $this->assertPdfPages($css, '<section>A<br>B<br>C<br>D<br>X</section>', ['AB', 'CD', 'X']);
    }

    public function testTheFirstLineStaysWithTheTopBorder(): void
    {
        $css = self::FRAME.'@page {size:120px 40px;margin:0}';
        $pages = $this->pages('<p>A</p><section>B</section>', $css, '');
        self::assertCount(1, $pages[0]);
        self::assertSame([[['A', 0, 14]], [['B', 0, 19]]], $this->lines($pages));
    }

    public function testBreaksCanPropagateWithPaintContainmentAlone(): void
    {
        $css = self::FRAME.'section {contain:paint} p {break-before:page;break-after:page}';
        $pages = $this->pages('<section><p>A</p></section>', $css, self::SHEET);
        self::assertSame([[['A', 10, 29]]], $this->lines($pages));
    }

    public function testContainedBlocksRemainAtTheirSpecifiedFixedHeight(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fixed height');
        Pdf::html('<section style="contain:layout;height:40px"><p style="break-before:page">A</p></section>');
    }
}
