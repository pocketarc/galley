<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Layout\Clip;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Pdf;

final class AutoContentVisibilityTest extends PaginationTestCase
{
    private const string SHEET = '@page {size:160px 120px;margin:10px}';
    private const string AUTO = 'section {content-visibility:auto}';
    private const string NUMBERS = 'body {counter-reset:n} p {counter-increment:n} p::before {content:counters(n,".")}';
    private const string NESTED = '<section><div><p>A</p></div></section>';
    private const string BREAK = 'div {border-top:2px solid red} p {break-before:page}';
    private const string DISCLOSURE = '<details><summary>A</summary><div><p>B</p></div></details>';

    public function testContentVisibilityAutoPrintsContentOnEveryPage(): void
    {
        $css = self::AUTO.'@page {size:100px 40px;margin:0}';
        $body = '<p>Cover<br>A</p><section>Orders<br>Fees<br>Total</section>';
        $this->assertPdfPages($css, $body, ['CoverA', 'OrdersFees', 'Total']);
    }

    public function testContentVisibilityAutoPreservesPageBreaksInsideTheBlock(): void
    {
        $this->assertPdfPages(self::AUTO.'p {break-before:page;break-after:page}', '<section><p>A</p></section>',
            ['', 'A', '']);
    }

    public function testContentVisibilityAutoClipsOverflowAndContainsMargins(): void
    {
        $css = self::AUTO.'section {width:60px;margin:5px 0} p {margin:7px 0}';
        [$page] = $this->pages('<section><p>A</p></section>', $css, self::SHEET);
        self::assertSame([['A', 10, 36]], $this->lines([$page])[0]);
        self::assertEquals(new Clip(10, 15, 70, 49), $page[0]->clip);
    }

    public function testContentVisibilityAutoScopesCountersAndQuotes(): void
    {
        $css = self::AUTO.self::NUMBERS.'body {quotes:"[" "]" "(" ")"} section::before {content:open-quote}';
        $this->assertPdfPages($css, '<p>A</p><section><p>B</p></section><p><q>C</q></p>', ['1A[1.1B2[C]']);
    }

    #[TestWith(['none'])]
    #[TestWith(['style'])]
    #[TestWith(['layout'])]
    #[TestWith(['paint'])]
    #[TestWith(['content'])]
    public function testContentVisibilityAutoAppliesLayoutStyleAndPaintContainment(string $contain): void
    {
        $html = '<style>'.self::NUMBERS.'section {border-top:2px solid;contain:'.$contain.';content-visibility:auto}'
            .'section p {break-before:page;outline:4px solid navy}</style><p>A</p><section><p>B</p></section><p>C</p>';
        $reference = str_replace('content-visibility:auto', 'contain:content', $html);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['section {content-visibility:AuTo}', true])]
    #[TestWith(['section {--v:auto;content-visibility:var(--v)}', true])]
    #[TestWith(['section {content-visibility:var(--v,auto)}', true])]
    #[TestWith(['section {content-visibility:auto!important;content-visibility:hidden}', true])]
    #[TestWith(['section {content-visibility:auto;content-visibility:initial}', false])]
    #[TestWith(['section {content-visibility:auto;content-visibility:unset}', false])]
    #[TestWith(['section {content-visibility:auto;content-visibility:revert}', false])]
    #[TestWith(['section {content-visibility:auto;content-visibility:var(--missing)}', false])]
    #[TestWith(['@layer a {section {content-visibility:auto}} section {content-visibility:revert-layer}', true])]
    #[TestWith(['@supports (content-visibility:auto) {section {content-visibility:auto}}', true])]
    #[TestWith(['@media screen {section {content-visibility:auto}}', false])]
    public function testTheWinningContentVisibilityDeclarationDeterminesContainment(string $rule, bool $contained): void
    {
        $this->assertPdfPages($rule.'p {break-before:page}', self::NESTED, $contained ? ['', 'A'] : ['A']);
    }

    #[TestWith(['inherit'])]
    #[TestWith(['var(--v,inherit)'])]
    public function testChildrenCanExplicitlyInheritContentVisibilityAuto(string $value): void
    {
        $css = self::AUTO.self::BREAK.'div {content-visibility:'.$value.'}';
        $pages = $this->pages(self::NESTED, $css, self::SHEET);
        self::assertEquals([new Rectangle('ff0000', 10, 10, 140, 2)], $pages[0]);
        self::assertSame([[], [['A', 10, 24]]], $this->lines($pages));
    }

    #[TestWith(['none', false])]
    #[TestWith(['style', false])]
    #[TestWith(['paint', false])]
    #[TestWith(['layout', true])]
    #[TestWith(['content', true])]
    public function testContentVisibilityAutoDoesNotChangeInheritedContainment(string $contain, bool $layout): void
    {
        $css = self::AUTO.self::BREAK.'section {contain:'.$contain.'} div {contain:inherit}';
        $pages = $this->pages(self::NESTED, $css, self::SHEET);
        self::assertCount(2, $pages);
        self::assertCount($layout ? 1 : 0, $pages[0]);
        self::assertSame([[], [['A', 10, $layout ? 24 : 26]]], $this->lines($pages));
    }

    public function testChildrenDoNotInheritContentVisibilityAutoByDefault(): void
    {
        $pages = $this->pages(self::NESTED, self::AUTO.self::BREAK, self::SHEET);
        self::assertSame([], $pages[0]);
        self::assertEquals(new Rectangle('ff0000', 10, 10, 140, 2), $pages[1][0]);
    }

    #[TestWith(['content-visibility:hidden'])]
    #[TestWith(['display:none'])]
    public function testBlocksWithContentVisibilityAutoRemainHiddenInsideHiddenAncestors(string $declaration): void
    {
        $body = '<div style="'.$declaration.'"><section>A</section></div>B';
        $this->assertPdfPages(self::AUTO, $body, ['B']);
    }

    public function testContentVisibilityAutoRevealsHiddenUntilFoundContent(): void
    {
        $body = '<section hidden=until-found>Orders</section><section hidden>Fees</section>';
        $this->assertPdfPages(self::AUTO, $body, ['Orders']);
    }

    public function testDisplayNoneStillHidesTheEntireBlock(): void
    {
        $css = self::AUTO.'section {display:none;border:2px solid;padding:4px}';
        self::assertSame(Pdf::html('B')->output(), Pdf::html('<style>'.$css.'</style><section>A</section>B')->output());
    }

    public function testContentVisibilityAutoPrintsTheContentsOfClosedDisclosures(): void
    {
        $css = 'details::details-content {content-visibility:auto} details:open p {display:none}';
        $this->assertPdfPages($css, self::DISCLOSURE, ['AB']);
        $this->assertPdfPages($css, str_replace('<details>', '<details open>', self::DISCLOSURE), ['A']);
    }

    public function testDisclosureContentCanInheritContentVisibilityAuto(): void
    {
        $css = 'details {content-visibility:auto} details::details-content {content-visibility:inherit}';
        $this->assertPdfPages($css, self::DISCLOSURE, ['AB']);
        $this->assertPdfPages('details {content-visibility:auto}', self::DISCLOSURE, ['A']);
    }

    public function testChildrenCanInheritContentVisibilityAutoFromDisclosureContent(): void
    {
        $css = self::BREAK.'details::details-content {content-visibility:auto} div {content-visibility:inherit}';
        $pages = $this->pages(self::DISCLOSURE, $css, self::SHEET);
        self::assertContainsEquals(new Rectangle('ff0000', 10, 30, 140, 2), $pages[0]);
        self::assertSame([['B', 10, 24]], $this->lines($pages)[1]);
    }

    public function testContentVisibilityAutoUsesThePrintedContentHeightInsteadOfTheFallback(): void
    {
        $css = self::AUTO.'section {contain-intrinsic-size:auto 80px;background:navy}';
        [$page] = $this->pages('<section hidden=until-found>Fees</section>Total', $css, self::SHEET);
        self::assertEquals(new Rectangle('000080', 10, 10, 140, 20), $page[0]);
        self::assertSame([['Fees', 10, 24], ['Total', 10, 44]], $this->lines([$page])[0]);
    }

    public function testPrintedContentRetainsLinksAndBookmarks(): void
    {
        $html = '<style>'.self::AUTO.'section {break-before:page}</style><a href="#fees">A</a>'
            .'<section hidden=until-found><h2 id=fees>Fees</h2></section>';
        $pdf = Pdf::html($html, internalLinks: true);
        self::assertCount(2, $pdf->papers);
        self::assertStringContainsString('/Title <'.bin2hex('Fees').'>', $pdf->output());
        self::assertSame(1, substr_count($pdf->output(), '/Subtype /Link'));
    }

    #[TestWith(['p {content-visibility:auto visible}'])]
    #[TestWith(['span {content-visibility:auto}'])]
    #[TestWith(['p::before {content-visibility:auto}'])]
    #[TestWith(['@page {content-visibility:auto}'])]
    public function testGalleyRejectsUnsupportedContentVisibilityRules(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$rule.'</style><p><span>A</span></p>');
    }

    public function testContentVisibilityAutoPreservesTheFirstPageAndViewport(): void
    {
        $css = self::AUTO.'@page {size:160px 120px;margin:0} @page :first {width:120px}'
            .'p {break-before:page;width:50vw;background:navy}';
        $pages = $this->pages('<section><p>A</p></section>', $css, '');
        self::assertSame([], $pages[0]);
        self::assertEquals(new Rectangle('000080', 0, 0, 60, 20), $pages[1][0]);
    }

    public function testGeneratedContentStaysInsideTheBlock(): void
    {
        $css = self::AUTO.'section::before {content:"A";display:block;break-before:page}'
            .'section::after {content:"C";display:block;break-after:page}';
        $this->assertPdfPages($css, '<section>B</section>', ['', 'ABC', '']);
    }

    public function testAChildCanInheritExplicitStyleContainmentWithoutLayoutContainment(): void
    {
        $css = self::AUTO.self::NUMBERS.'section {contain:style} div {contain:inherit}';
        $this->assertPdfPages($css, '<section><p>A</p><div><p>B</p></div><p>C</p></section>', ['0.1A0.1.1B0.2C']);
    }

    public function testContentVisibilityAutoPreservesListNumbers(): void
    {
        $body = '<ol reversed><li>A</li><li hidden=until-found>B</li><li>C</li></ol>';
        $this->assertPdfPages('li {content-visibility:auto}', $body, ['3.A2.B1.C']);
    }

    public function testHiddenDescendantsRemainHidden(): void
    {
        $body = '<section>A<p hidden=until-found>B</p><p hidden>C</p><p>D</p></section>';
        $this->assertPdfPages(self::AUTO, $body, ['AD']);
    }

    public function testRunningTitlesIncludeContentWithContentVisibilityAuto(): void
    {
        $css = self::AUTO.'@page {@top-left {content:string(t)}} div {string-set:t "Top " content()}';
        $this->assertPdfPages($css, '<div>Orders <section hidden=until-found>Fees</section></div>', ['OrdersFeesTop Orders Fees']);
    }

    public function testAnEmptyBlockWithContentVisibilityAutoTakesUpNoSpace(): void
    {
        $css = self::AUTO.'section {contain-intrinsic-height:80px}';
        [$page] = $this->pages('<section></section>Total', $css, self::SHEET);
        self::assertSame([['Total', 10, 24]], $this->lines([$page])[0]);
    }

    public function testRevertingContentVisibilityRestoresTheDisclosureDefault(): void
    {
        $css = 'details::details-content {content-visibility:auto;content-visibility:revert}';
        $this->assertPdfPages($css, self::DISCLOSURE, ['A']);
        $this->assertPdfPages($css, str_replace('<details>', '<details open>', self::DISCLOSURE), ['AB']);
    }
}
