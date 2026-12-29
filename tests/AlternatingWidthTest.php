<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Layout\LineBreaker;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\PageLimitExceeded;
use PocketArc\Galley\Pdf;

final class AlternatingWidthTest extends PaginationTestCase
{
    private const string UNIFORM = '@page {size:40px 20px;margin:0}';
    private const string NARROW_NOTES = '@page Notes:left {width:20px} p {page:Notes}';
    private const string NOTES = 'A<p>ABCDEFGHIJKL</p>Z';
    private const string PAGES = '@page {size:40px 20px;margin:0} @page:right {width:20px}';

    private const string FIFTY = self::PAGES.'@page {height:50px}';
    private const string BOTTOM = 'p {padding-bottom:25%; border-bottom:2px solid navy; background:red}';
    private const string LAST_CHILD = 'A<br>B<br>C<br>D<section><p>E</p></section>F';
    private const string TWO_LINES = self::PAGES.'@page {height:40px}';
    private const string TALL = 'span {line-height:32px; color:red}';
    private const string NESTED = 'A<br>B<br>C<section><p>ABCDEFGHIJKLMN</p></section>';
    private const string KEPT = 'section {margin-top:3px; margin-break:keep; background:red}'
        .'p {margin-top:7px; margin-break:keep}';

    public function testGalleyRewrapsASingleParagraphAtEachWidthChange(): void
    {
        $this->assertPdfPages(self::PAGES.'@page:right {height:40px}', '<p>ABCDEFGHIJKLMNOPQRSTUVWXYZ</p>',
            ['ABCD', 'EFGH', 'IJKL', 'MNOP', 'QRST', 'UVWX', 'YZ']);
    }

    #[TestWith(['html'])]
    #[TestWith(['body'])]
    #[TestWith(['section'])]
    #[TestWith(['p'])]
    public function testSheetsCanKeepTheSamePageNameAsPrintableWidthsAlternate(string $selector): void
    {
        $rules = self::PAGES.'@page Report:left {width:30px} '.$selector.' {page:Report}';
        $this->assertPdfPages($rules, '<section><p>ABCDEFGHIJKL</p></section>', ['AB', 'CDE', 'FG', 'HIJ', 'KL']);
    }

    #[TestWith(['left', ['ABCD', 'EF', 'GHIJ', 'KL']])]
    #[TestWith(['verso', ['ABCD', 'EF', 'GHIJ', 'KL']])]
    #[TestWith(['right', ['AB', 'CDEF', 'GH', 'IJKL']])]
    #[TestWith(['recto', ['AB', 'CDEF', 'GH', 'IJKL']])]
    #[TestWith(['page', ['AB', 'CDEF', 'GH', 'IJKL']])]
    public function testTheStartingSideCanBeSetOnTheFirstBlock(string $side, array $expected): void
    {
        $this->assertPdfPages(self::PAGES.'p {break-before:'.$side.'}', '<p>ABCDEFGHIJKL</p>', $expected);
    }

    public function testTheFirstNamedSheetCanStartOnTheLeft(): void
    {
        $rules = self::PAGES.'@page Report:left {width:30px} body {page:Report;break-before:left}';
        $this->assertPdfPages($rules, 'ABCDEFGHIJKL', ['ABC', 'DE', 'FGH', 'IJ', 'KL']);
    }

    public function testParagraphsWithTheSamePageNameCanShareASheet(): void
    {
        $rules = self::PAGES.'@page {height:40px} p {page:Report}';
        $this->assertPdfPages($rules, '<p>A</p><p>B</p><p>C</p><p>D</p><p>E</p>', ['AB', 'CD', 'E']);
    }

    #[TestWith(['body {page:Report} p {page:Notes}', 'ABCDEFGHIJKL<p>Z</p>'])]
    #[TestWith(['p {page:Report}', '<p>ABCDEFGHIJKL</p>Z'])]
    public function testThePageNameCanChangeAfterGalleyRewrapsText(string $rules, string $body): void
    {
        $this->assertPdfPages(self::PAGES.$rules, $body, ['AB', 'CDEF', 'GH', 'IJKL', 'Z']);
    }

    #[TestWith(['left', ['A', 'AB', 'CDEF', 'GH', 'IJKL', 'Z']])]
    #[TestWith(['right', ['A', 'ABCD', 'EF', 'GHIJ', 'KL', 'Z']])]
    public function testGalleyUsesTheNewPageNameForLeftAndRightPageWidths(string $side, array $expected): void
    {
        $css = self::UNIFORM.'@page Notes:'.$side.' {width:20px} p {page:Notes}';
        $this->assertPdfPages($css, self::NOTES, $expected);
    }

    public function testASectionCanReturnToUnnamedPagesWithAlternatingWidths(): void
    {
        $css = self::PAGES.'@page Cover {width:30px} p {page:Cover}';
        $this->assertPdfPages($css, '<p>A</p>ABCDEFGHIJKL', ['A', 'ABCD', 'EF', 'GHIJ', 'KL']);
    }

    public function testTwoNamedSectionsCanHaveDifferentWidthsOnEachSide(): void
    {
        $css = self::UNIFORM.'@page Notes:left {width:20px} @page Notes:right {width:30px}'
            .'@page Report:left {width:40px} @page Report:right {width:20px} body {page:Report} p {page:Notes}';
        $this->assertPdfPages($css, 'ABCDEFGHIJKL<p>ABCDEFGHIJ</p>ABCDEFGH',
            ['AB', 'CDEF', 'GH', 'IJKL', 'ABC', 'DE', 'FGH', 'IJ', 'AB', 'CDEF', 'GH']);
    }

    #[TestWith(['p {break-before:page}'])]
    #[TestWith(['div {break-after:page}'])]
    #[TestWith(['div {break-after:page} p {break-before:page}'])]
    public function testGalleyBreaksOnceWhenThePageNameChangesAtAForcedBreak(string $break): void
    {
        $css = self::UNIFORM.self::NARROW_NOTES.'div {page:Cover}'.$break;
        $this->assertPdfPages($css, '<div>A</div><p>ABCDEFGHIJKL</p>Z', ['A', 'AB', 'CDEF', 'GH', 'IJKL', 'Z']);
    }

    #[TestWith(['left', ['AB', 'CDEF', 'GH', 'IJKL', '', 'ABC', 'DEF']])]
    #[TestWith(['right', ['AB', 'CDEF', 'GH', 'IJKL', 'ABC', 'DEF']])]
    public function testTheNewSectionStartsOnTheRequestedSideWhenThePageNameChanges(string $side, array $expected): void
    {
        $css = self::PAGES.'@page Notes {width:30px} body {page:Report} p {page:Notes;break-before:'.$side.'}';
        $this->assertPdfPages($css, 'ABCDEFGHIJKL<p>ABCDEF</p>', $expected);
    }

    public function testTheFirstNamedPageCanStartOnTheLeft(): void
    {
        $css = self::PAGES.'@page Notes {width:30px} body {page:Report;break-before:left} p {page:Notes}';
        $this->assertPdfPages($css, 'ABCDEFGHIJKL<p>ABCDEF</p>', ['ABCD', 'EF', 'GHIJ', 'KL', 'ABC', 'DEF']);
    }

    public function testHeadersVaryByPageNameAndSide(): void
    {
        $css = '@page {size:40px 40px;margin:20px 0 0} @page Report {@top-center {content:"Q"}}'
            .'@page Notes:left {width:20px;@top-center {content:"L"}} @page Notes:right {@top-center {content:"R"}}'
            .'body {page:Report} p {page:Notes}';
        $this->assertPdfPages($css, self::NOTES, ['A'.'Q', 'AB'.'L', 'CDEF'.'R', 'GH'.'L', 'IJKL'.'R', 'Z'.'Q']);
    }

    public function testPageNumbersIncludeBlankSheetsBetweenNamedSections(): void
    {
        $css = '@page {size:40px 40px;margin:0 0 20px;@bottom-center {content:counter(page)}}'
            .self::NARROW_NOTES.'body {page:Report} p {break-before:right}';
        $this->assertPdfPages($css, self::NOTES, ['A1', '2', 'ABCD3', 'EF4', 'GHIJ5', 'KL'.'6', 'Z'.'7']);
    }

    public function testPageReferencesIncludeBlankSheetsWhereThePageNameChanges(): void
    {
        $css = self::UNIFORM.self::NARROW_NOTES.'nav::before {content:target-counter("#t",page)} p {break-before:right}';
        $this->assertPdfPages($css, '<nav></nav><p>ABCDEFGHIJKL</p><div id=t>Z</div>',
            ['7', '', 'ABCD', 'EF', 'GHIJ', 'KL', 'Z']);
    }

    public function testGalleyUsesTheNewPageNameToCalculatePercentageMarginsAndPadding(): void
    {
        $css = self::NARROW_NOTES.'@page {height:50px} p {margin-top:10%;padding-top:20%;background:lime}';
        $pages = $this->pages('A<p>ABCDEFGHIJKLMNOP</p>Z', $css, self::UNIFORM);
        self::assertEquals(new Rectangle('00ff00', 0, 2, 20, 44), $pages[1][0]);
        self::assertSame([['AB', 0, 20], ['CD', 0, 40]], $this->lines($pages)[1]);
        self::assertSame([['EFGH', 0, 14], ['IJKL', 0, 34]], $this->lines($pages)[2]);
    }

    public function testEmptyNamedBlocksThatTakeUpSpaceCanStartANewSheet(): void
    {
        $css = self::NARROW_NOTES.'div {page:Cover;height:20px;background:red}';
        $pages = $this->pages('A<p>ABCDEFGHIJKL</p><div></div>Z', $css, self::UNIFORM);
        self::assertEquals([new Rectangle('ff0000', 0, 0, 40, 20)], $pages[5]);
        self::assertSame([['Z', 0, 14]], $this->lines($pages)[6]);
    }

    public function testAnEmptyBlockWithNoRowKeepsTheCurrentPageName(): void
    {
        $css = '@page {height:40px} @page Notes:left {width:20px} section {page:Notes}'
            .'@page Cover {width:10px} div {page:Cover}';
        $pages = $this->pages('A<section>ABCDEFGHIJKLMN<div></div>Z</section>', $css, self::UNIFORM);
        self::assertCount(4, $pages);
        self::assertSame([['MN', 0, 14], ['Z', 0, 34]], $this->lines($pages)[3]);
    }

    public function testANamedSectionCanStartInsideABlockWithABackground(): void
    {
        $css = self::NARROW_NOTES.'section {background:lime}';
        $pages = $this->pages('<section>'.self::NOTES.'</section>', $css, self::UNIFORM);
        self::assertSame([40, 20, 40, 20, 40, 40], array_map(static fn (array $page) => $page[0]->widthPx, $pages));
    }

    #[TestWith(['break-inside:avoid'])]
    #[TestWith(['orphans:2'])]
    #[TestWith(['widows:2'])]
    #[TestWith(['height:20px'])]
    #[TestWith(['min-height:20px'])]
    public function testGalleyUsesTheRegularBreakPlannerForBreakRestrictionsAfterAPageNameChange(string $rule): void
    {
        $css = self::PAGES.'p {page:Notes} div {page:Report;'.$rule.'}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('automatic page break');
        Pdf::html('<style>'.$css.'</style>A<p>ABCDEFGHIJKL</p><div>Z</div>');
    }

    public function testThePageNameCanChangeAtAGeneratedBlock(): void
    {
        $css = self::UNIFORM.self::NARROW_NOTES.'p::before {content:"A";display:block;page:Cover}';
        $this->assertPdfPages($css, '<p>ABCDEFGHIJKL</p>Z', ['A', 'AB', 'CDEF', 'GH', 'IJKL', 'Z']);
    }

    public function testANamedPageCanStartAtAContainedBreak(): void
    {
        $css = self::NARROW_NOTES.'section {contain:layout;border-top:2px solid red;border-bottom:2px solid blue}'
            .'p {break-before:page;break-after:page}';
        $pages = $this->pages('<section><p>ABCDEFGHIJKL</p></section>', $css, self::UNIFORM);
        self::assertEquals([new Rectangle('ff0000', 0, 0, 40, 2)], $pages[0]);
        self::assertSame([['AB', 0, 14]], $this->lines($pages)[1]);
        self::assertEquals([new Rectangle('0000ff', 0, 0, 40, 2)], $pages[5]);
    }

    #[TestWith(['padding-top:calc(10px - 25%)', '', true])]
    #[TestWith(['display:flow-root', 'margin-top:calc(10px - 25%)', true])]
    #[TestWith(['display:flow-root', 'margin-top:calc(25% - 5px)', false])]
    public function testGalleyUsesTheWidthOfTheNewNamedPageForEmptyChildren(string $outer, string $inner, bool $visible): void
    {
        $css = '@page {height:48px} @page Notes {width:20px} section {border-bottom:10px solid red}'
            .'div {page:Notes;background:lime;'.$outer.'} p {'.$inner.'}';
        $pages = $this->pages('<section>ABCDEFGHIJKLMNOPQRSTUVWX<div><p></p></div></section>Z', $css, self::PAGES);
        if (!$visible) {
            self::assertEquals(new Rectangle('ff0000', 0, 20, 40, 10), $pages[5][0]);
            self::assertSame([['WX', 0, 14]], $this->lines($pages)[5]);
            self::assertSame([['Z', 0, 14]], $this->lines($pages)[6]);
            return;
        }
        self::assertSame([['QRST', 0, 14], ['UVWX', 0, 34]], $this->lines($pages)[3]);
        self::assertEquals([new Rectangle('ff0000', 0, 5, 20, 10), new Rectangle('00ff00', 0, 0, 20, 5)], $pages[4]);
        self::assertSame([['Z', 0, 14]], $this->lines($pages)[5]);
    }

    #[TestWith(['right', ['A', 'BC', 'DEF', 'GH', 'I']])]
    #[TestWith(['left', ['A', 'BCDE', 'FG', 'H', 'I']])]
    public function testThePageNameCanChangeAfterASectionWithNoAutomaticBreaks(string $side, array $expected): void
    {
        $rules = '@page {size:10px 40px;margin:0} @page N:'.$side.' {width:20px}';
        $body = 'A<div style="page:N">BCDE<br>F<br>G<br>H</div><div style="page:Last">I</div>';
        $this->assertPdfPages($rules, $body, $expected);
    }

    #[TestWith(['A', 'right', ['A', 'X', 'YZ']])]
    #[TestWith(['AB', 'left', ['A', 'B', 'X', 'YZ']])]
    public function testGalleyUsesOnlyTheNewPageNameOnTheFirstSheetAfterTheBreak(string $opening, string $side, array $expected): void
    {
        $rules = '@page {size:10px 20px;margin:0} @page N:'.$side.' {width:30px}';
        $this->assertPdfPages($rules, $opening.'<div style="page:N">XYZ</div>', $expected);
    }

    public function testANewSectionCanReturnToThePreviousPageName(): void
    {
        $css = self::UNIFORM.'@page Notes:right {width:20px} @page Report {width:30px} body {page:Report} p {page:Notes}';
        $this->assertPdfPages($css, 'ABCDEF<p>ABCDEFGHIJKL</p>ABCDEF',
            ['ABC', 'DEF', 'AB', 'CDEF', 'GH', 'IJKL', 'ABC', 'DEF']);
    }

    public function testGalleySelectsTheNamedHeaderBySheetSide(): void
    {
        $rules = '@page {size:40px 40px;margin:20px 0 0}'
            .'@page Report:left {width:30px;@top-center {content:"L"}}'
            .'@page Report:right {width:20px;@top-center {content:"R"}}'
            .'body {page:Report;break-before:left}';
        $this->assertPdfPages($rules, 'ABCDEFGHIJ', ['ABC'.'L', 'DE'.'R', 'FGH'.'L', 'IJ'.'R']);
    }

    public function testTheFirstSheetCanHaveADifferentWidthWithTheSamePageName(): void
    {
        $rules = self::PAGES.'@page Report:first {width:10px} @page Report:left {width:30px} p {page:Report}';
        $this->assertPdfPages($rules, '<p>ABCDEFGHIJKL</p>', ['A', 'BCD', 'EF', 'GHI', 'JK', 'L']);
    }

    #[TestWith(['inherit'])]
    #[TestWith(['auto'])]
    public function testTheFirstBlockCanInheritThePageName(string $page): void
    {
        $rules = self::PAGES.'@page Report:left {width:30px} section {page:Report} p {page:'.$page.'}';
        $this->assertPdfPages($rules, '<section><p>ABCDEFGHIJ</p></section>', ['AB', 'CDE', 'FG', 'HIJ']);
    }

    public function testAForcedBreakBeforeAParagraphCanPrecedeAnAutomaticWidthChange(): void
    {
        $rules = self::PAGES.'body {page:Report} p {break-before:page}';
        $this->assertPdfPages($rules, 'AB<p>ABCDEFGHIJKL</p>', ['AB', 'ABCD', 'EF', 'GHIJ', 'KL']);
    }

    public function testAForcedBreakCanFollowAnAutomaticWidthChangeWhenTheDocumentStartsOnTheLeft(): void
    {
        $rules = self::PAGES.'body {break-before:left} p {break-before:page}';
        $this->assertPdfPages($rules, 'ABCDEFGHIJKL<p>Z</p>', ['ABCD', 'EF', 'GHIJ', 'KL', 'Z']);
    }

    public function testASectionCanEndWithARightBreakAfterAnAutomaticWidthChange(): void
    {
        $rules = self::PAGES.'body {page:Report} p {break-after:right}';
        $this->assertPdfPages($rules, '<p>ABCDEFGHIJKL</p>Z', ['AB', 'CDEF', 'GH', 'IJKL', 'Z']);
    }

    public function testFacingPagesStayInOrderAcrossAForcedBreak(): void
    {
        $css = 'p {break-before:page} section {background:yellow}';
        $pages = $this->pages('<section>A<p>ABCDEFGHIJKL</p></section>', $css, self::PAGES);
        self::assertSame([20, 40, 20, 40, 20], array_map(static fn (array $page) => $page[0]->widthPx, $pages));
        self::assertSame([['EF', 0, 14]], $this->lines($pages)[2]);
    }

    #[TestWith(['left'])]
    #[TestWith(['verso'])]
    public function testGalleyInsertsABlankSheetAtALeftBreakAfterAnAutomaticBreak(string $side): void
    {
        $rules = self::PAGES.'p {break-before:'.$side.'}';
        $this->assertPdfPages($rules, 'ABCDEFGHIJKL<p>Z</p>', ['AB', 'CDEF', 'GH', 'IJKL', '', 'Z']);
    }

    #[TestWith(['right'])]
    #[TestWith(['recto'])]
    public function testGalleyInsertsABlankSheetAtARightBreakAfterAnAutomaticBreak(string $side): void
    {
        $rules = self::PAGES.'p {break-before:'.$side.'}';
        $this->assertPdfPages($rules, 'ABCDEFGH<p>Z</p>', ['AB', 'CDEF', 'GH', '', 'Z']);
    }

    public function testGalleyWrapsAnotherParagraphAfterABlankSheet(): void
    {
        $rules = self::PAGES.'p {break-before:right}';
        $this->assertPdfPages($rules, 'A<p>ABCDEFGHIJKL</p>', ['A', '', 'AB', 'CDEF', 'GH', 'IJKL']);
    }

    public function testPrintableWidthsCanAlternateBySheetPosition(): void
    {
        $rules = '@page {size:40px 20px; margin:0} @page:nth(odd) {width:20px} p {break-before:right}';
        $this->assertPdfPages($rules, 'A<p>ABCDEFGHIJKL</p>', ['A', '', 'AB', 'CDEF', 'GH', 'IJKL']);
    }

    public function testGalleyDoesNotReuseTheCoverWidthAfterABreak(): void
    {
        $rules = self::PAGES.'@page:first {width:10px} p {break-before:page}';
        $pdf = Pdf::html('<style>'.$rules.'</style>A<p>ABCDEFGHIJKL</p>');
        self::assertSame([10, 40, 20, 40, 20], array_column($pdf->papers, 'printableWidthPx'));
    }

    public function testGalleyKeepsTheTopMarginAtAForcedBreakBetweenFacingPages(): void
    {
        $pages = $this->pages('A<p>ABCDEFGHIJKL</p>', 'p {break-before:page; margin-top:1px}', self::TWO_LINES);
        self::assertSame([
            [['A', 0, 14]], [['ABCD', 0, 15]], [['EF', 0, 14], ['GH', 0, 34]], [['IJKL', 0, 14]],
        ], $this->lines($pages));
    }

    public function testGalleyCanDiscardTheTopMarginAtAForcedBreakBetweenFacingPages(): void
    {
        $css = 'p {break-before:page; margin-top:1px; margin-break:discard}';
        $pages = $this->pages('A<p>ABCDEFGHIJKL</p>', $css, self::TWO_LINES);
        self::assertSame([
            [['A', 0, 14]], [['ABCD', 0, 14], ['EFGH', 0, 34]], [['IJ', 0, 14], ['KL', 0, 34]],
        ], $this->lines($pages));
    }

    public function testNamedPageHeadersAppearOnBothSidesOfAForcedBreak(): void
    {
        $rules = self::PAGES.'@page {size:40px 40px; margin:20px 0 0}'
            .'@page Report:left {@top-center {content:"L"}} @page Report:right {@top-center {content:"R"}}'
            .'body {page:Report} p {break-after:right}';
        $this->assertPdfPages($rules, '<p>ABCDEFGHIJKL</p>Z', ['ABR', 'CDEFL', 'GHR', 'IJKLL', 'ZR']);
    }

    public function testANewSheetCanStartWithAnEmptyBlockAfterAForcedBreak(): void
    {
        $css = 'div {height:20px; break-before:left; background:lime}';
        $pages = $this->pages('ABCDEFGHIJKL<div></div>Z', $css, self::PAGES);
        self::assertSame([], $pages[4]);
        self::assertEquals([new Rectangle('00ff00', 0, 0, 40, 20)], $pages[5]);
        self::assertSame([['Z', 0, 14]], $this->lines($pages)[6]);
    }

    public function testGalleyCanForceABreakAtAGeneratedBlockBetweenFacingPages(): void
    {
        $rules = self::PAGES.'p::before {display:block; content:"A"; break-after:page}';
        $this->assertPdfPages($rules, '<p>ABCDEFGHIJKL</p>', ['A', 'ABCD', 'EF', 'GHIJ', 'KL']);
    }

    public function testThePageNameCanChangeAfterAForcedBreakAndAnAutomaticBreak(): void
    {
        $rules = self::PAGES.'p {break-before:page} div {page:Notes}';
        $this->assertPdfPages($rules, 'A<p>ABCDEFGHIJKL</p><div>Z</div>', ['A', 'ABCD', 'EF', 'GHIJ', 'KL', 'Z']);
    }

    #[TestWith(['break-inside:avoid'])]
    #[TestWith(['break-after:avoid'])]
    #[TestWith(['widows:2'])]
    #[TestWith(['orphans:2'])]
    public function testBreakRestrictionsOnFacingPagesStillApplyAfterAForcedBreak(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('automatic page break');
        Pdf::html('<style>'.self::PAGES.'p {break-before:page; '.$rule.'}</style>A<p>ABCDEFGHIJKL</p>');
    }

    public function testGalleyUsesTheRegularPlannerWhenAForcedBreakIsUnused(): void
    {
        $this->assertPdfPages(self::PAGES.'p {break-after:page; break-inside:avoid}', '<p>A</p>', ['A']);
    }

    public function testAnAutomaticBreakCanFollowAnEmptyBlockOnANarrowerSheet(): void
    {
        $rules = self::PAGES.'div {height:20px; break-before:right; background:lime}';
        $body = 'A<div></div>ABCDEFGHIJKL';
        $this->assertPdfPages($rules, $body, ['A', '', '', 'ABCD', 'EF', 'GHIJ', 'KL']);
        self::assertEquals([new Rectangle('00ff00', 0, 0, 20, 20)], $this->pages($body, '', $rules)[2]);
    }

    public function testPageHeightCanChangeAfterAForcedBreak(): void
    {
        $rules = self::PAGES.'@page:left {height:40px} p {break-before:page}';
        $this->assertPdfPages($rules, 'A<p>ABCDEFGHIJKL</p>', ['A', 'ABCDEFGH', 'IJ', 'KL']);
    }

    public function testANamedPageCanStartOnTheLeftAndContinueAfterARightBreak(): void
    {
        $rules = self::PAGES.'body {page:Report; break-before:left} p {break-before:right}';
        $this->assertPdfPages($rules, 'A<p>ABCDEFGHIJKL</p>', ['A', 'AB', 'CDEF', 'GH', 'IJKL']);
    }

    public function testPageReferencesIncludeBlankSheetsBetweenFacingPages(): void
    {
        $rules = self::PAGES.'nav::before {content:target-counter("#t",page)} p {break-before:right}';
        $this->assertPdfPages($rules, '<nav></nav><p>ABCDEFGHIJKL</p><div id=t>Z</div>',
            ['7', '', 'AB', 'CDEF', 'GH', 'IJKL', 'Z']);
    }

    public function testPageNumbersIncludeBlankSheetsAfterAnAutomaticWidthChange(): void
    {
        $rules = self::PAGES.'@page {size:40px 40px; margin:0 0 20px; @bottom-center {content:counter(page)}}'
            .'p {break-before:right}';
        $this->assertPdfPages($rules, 'ABCDEFGH<p>Z</p>', ['AB1', 'CDEF2', 'GH3', '4', 'Z5']);
    }

    public function testANewSheetCanStartAtAForcedBreakOnTheLastParagraph(): void
    {
        $rules = self::PAGES.'p {break-before:page}';
        $this->assertPdfPages($rules, 'A<p>ABCDEFGHIJKL</p><p>Z</p>', ['A', 'ABCD', 'EF', 'GHIJ', 'KL', 'Z']);
    }

    public function testGalleyDoesNotAddASheetForATrailingBreak(): void
    {
        $this->assertPdfPages(self::PAGES.'p {break-after:page}', '<p>ABCDEFGHIJKL</p>', ['AB', 'CDEF', 'GH', 'IJKL']);
    }

    public function testABlankSheetCanHaveItsOwnPrintableWidth(): void
    {
        $rules = self::PAGES.'p {break-before:right} @page:blank {width:10px}';
        $pdf = Pdf::html('<style>'.$rules.'</style>A<p>ABCDEFGHIJKL</p>');
        self::assertSame([20, 10, 20, 40, 20, 40], array_column($pdf->papers, 'printableWidthPx'));
    }

    public function testPrintableWidthsCanAlternateAtAutomaticAndForcedBreaks(): void
    {
        $rules = self::PAGES.'p {break-before:left} div {break-before:right}';
        $this->assertPdfPages($rules, 'ABCDEFGHIJKL<p>ABCDEFGHIJKL</p><div>ABCDEFGHIJKL</div>',
            ['AB', 'CDEF', 'GH', 'IJKL', '', 'ABCD', 'EF', 'GHIJ', 'KL', '', 'AB', 'CDEF', 'GH', 'IJKL']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testBlankSheetsCountTowardThePageLimitWhenTextWrapsAcrossFacingPages(): void
    {
        $start = '<style>'.self::PAGES.'p {break-before:right}</style>A<p>'.str_repeat('ABCDEF', 4094).'AB';
        self::assertCount(8191, Pdf::html($start.'</p>')->papers);

        $this->expectException(PageLimitExceeded::class);
        Pdf::html($start.'X</p>');
    }

    #[TestWith(['break-inside:avoid'])]
    #[TestWith(['widows:2'])]
    #[TestWith(['height:20px'])]
    #[TestWith(['min-height:20px'])]
    public function testGalleyUsesTheRegularPlannerForABreakRestrictionOnALaterBlock(string $rule): void
    {
        $rules = self::PAGES.'p {break-before:page} div {'.$rule.'}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('automatic page break');
        Pdf::html('<style>'.$rules.'</style>A<p>ABCDEFGHIJKL</p><div>Z</div>');
    }

    public function testGalleyUsesOneRuleToSetTheStartingSideAndForceALaterPageBreak(): void
    {
        $rules = self::PAGES.'p {break-before:right}';
        $this->assertPdfPages($rules, '<p>A</p><p>ABCDEFGHIJKL</p>', ['A', '', 'AB', 'CDEF', 'GH', 'IJKL']);
    }

    public function testGalleyCalculatesTheRetainedPercentageMarginFromThePrintableWidthAfterTheBlankSheet(): void
    {
        $css = 'p {break-before:right; margin-top:25%}';
        $pages = $this->pages('A<p>ABCDEFGHIJKL</p>', $css, self::TWO_LINES);
        self::assertSame([], $pages[1]);
        self::assertSame([['AB', 0, 19]], $this->lines($pages)[2]);
        self::assertSame([['CDEF', 0, 14], ['GHIJ', 0, 34]], $this->lines($pages)[3]);
    }

    public function testWidthCanChangeForTheFirstTimeOnTheThirdSheet(): void
    {
        $this->assertPdfPages(self::PAGES.'@page:first {width:40px}', 'ABCDEFGHIJKL', ['ABCD', 'EFGH', 'IJ', 'KL']);
    }

    public function testTheFirstPageCanBeNarrowerThanBothFacingPages(): void
    {
        $this->assertPdfPages(self::PAGES.'@page:first {width:10px}', 'ABCDEFGHIJKL', ['A', 'BCDE', 'FG', 'HIJK', 'L']);
    }

    public function testGalleyAppliesBlockWidthAndTextAlignmentForEachSheet(): void
    {
        $pages = $this->pages('<p>ABCDEF</p>', 'p {text-align:right;width:50%;margin-left:auto;background:red}', self::PAGES);
        self::assertSame([
            [['A', 10.4, 14]], [['BC', 20.8, 14]], [['D', 10.4, 14]], [['EF', 20.8, 14]],
        ], $this->lines($pages));
        foreach ($pages as $index => $page) {
            $width = $index % 2 === 0 ? 10 : 20;
            self::assertContainsEquals(new Rectangle('ff0000', $width, 0, $width, 20), $page);
        }
    }

    public function testGalleyDoesNotRepeatTheFirstLineIndentWhenASheetStartsMidWord(): void
    {
        $pages = $this->pages('<p>ABCDEFGHIJKL<br>XYZ</p>', 'p {text-indent:10px each-line}', self::PAGES);
        self::assertSame([
            [['A', 10, 14]], [['BCDE', 0, 14]], [['FG', 0, 14]], [['HIJK', 0, 14]], [['L', 0, 14]], [['XYZ', 10, 14]],
        ], $this->lines($pages));
    }

    public function testRemainingSpaceOnEachSheetReflectsEachParagraphsLineHeight(): void
    {
        $pages = $this->pages('A<p>B</p>CD<br>EF<p>GH</p>IJ', '@page {height:40px} p {line-height:30px}', self::PAGES);
        self::assertSame([
            [['A', 0, 14]], [['B', 0, 19]], [['CD', 0, 14], ['EF', 0, 34]], [['GH', 0, 19]], [['IJ', 0, 14]],
        ], $this->lines($pages));
    }

    public function testGalleyPreservesInlineStylesAndSpacesAcrossRepeatedWidthChanges(): void
    {
        $pages = $this->pages('AB C <span style="color:red">DE FG H IJK</span> L', '', self::PAGES);
        $lines = array_merge(...$pages);
        self::assertSame(['AB', 'C DE', 'FG', 'H', 'IJ', 'K L'], array_column($lines, 'text'));
        self::assertSame([true, true, true, true, false, false], array_column($lines, 'spaceAfter'));
        self::assertSame(['000000', '000000', 'ff0000', 'ff0000', 'ff0000', 'ff0000'], array_column($lines, 'color'));
        self::assertSame([2 => 'ff0000'], $lines[1]->colorChanges);
        self::assertSame([1 => '000000'], $lines[5]->colorChanges);
    }

    public function testOneWordCanBreakAtSoftHyphensOnSuccessiveSheets(): void
    {
        $pages = $this->pages('A&shy;BCD&shy;E&shy;FGH&shy;IJK', '', self::PAGES);
        $lines = array_merge(...$pages);
        self::assertSame(['A-', 'BCD-', 'E-', 'FGH-', 'IJ', 'K'], array_column($lines, 'text'));
        self::assertSame('ABCDEFGHIJK', implode('', array_map(static fn ($line) => $line->sourceText(), $lines)));
    }

    public function testGalleyUsesOneParagraphTagAcrossAutomaticBreaksAtDifferentWidths(): void
    {
        $pdf = Pdf::html('<style>'.self::PAGES.'</style><p>ABCDEFGHIJKL</p>');
        self::assertSame([20, 40, 20, 40], array_column($pdf->papers, 'printableWidthPx'));
        self::assertSame(1, substr_count($pdf->output(), '/S /P '));
        self::assertSame(4, substr_count($pdf->output(), '/Type /MCR '));
    }

    public function testGalleyChecksBlockWidthsOnTheSheetWhereTheyAppear(): void
    {
        $this->assertPdfPages(self::PAGES, 'ABCDEFGH<div style="width:30px">X</div>', ['AB', 'CDEF', 'GH', 'X']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The block must fit within the available width');
        Pdf::html('<style>'.self::PAGES.'</style>ABCDEF<div style="width:30px">X</div>');
    }

    public function testGalleyDoesNotReadTheNextPageStyleForAShortFinalSheet(): void
    {
        $this->assertPdfPages(self::PAGES.'@page:nth(4) {height:1px}', 'ABCDEFGH', ['AB', 'CDEF', 'GH']);
    }

    public function testTheGapBetweenParagraphsEqualsTheLargerMarginOnEachSheet(): void
    {
        $css = '@page {height:47px} p {margin-bottom:7px} p+p {margin-top:5px}';
        $pages = $this->pages('<p>A</p><p>B</p><p>C</p><p>D</p><p>E</p><p>F</p>', $css, self::PAGES);
        self::assertSame([
            [['A', 0, 14], ['B', 0, 41]], [['C', 0, 14], ['D', 0, 41]], [['E', 0, 14], ['F', 0, 41]],
        ], $this->lines($pages));
    }

    public function testKeptPercentageMarginsAreCalculatedUsingTheWidthOfEachNewSheet(): void
    {
        $css = '@page {height:30px} p {margin-top:25%;margin-break:keep;background:red}';
        $pages = $this->pages('<p>A</p><p>B</p><p>C</p><p>D</p>', $css, self::PAGES);
        self::assertSame([
            [['A', 0, 19]], [['B', 0, 24]], [['C', 0, 19]], [['D', 0, 24]],
        ], $this->lines($pages));
        self::assertEquals(new Rectangle('ff0000', 0, 5, 20, 20), $pages[2][0]);
        self::assertEquals(new Rectangle('ff0000', 0, 10, 40, 20), $pages[3][0]);
    }

    public function testAParagraphHasATopMarginOnlyOnItsFirstSheet(): void
    {
        $css = '@page {height:40px} p {margin-top:8px;margin-break:keep}';
        $pages = $this->pages('A<br>B<p>ABCDEFGHIJKLMN</p>', $css, self::PAGES);
        self::assertSame([
            [['A', 0, 14], ['B', 0, 34]], [['ABCD', 0, 22]],
            [['EF', 0, 14], ['GH', 0, 34]], [['IJKL', 0, 14], ['MN', 0, 34]],
        ], $this->lines($pages));
    }

    public function testAnEmptySiblingCanShiftTheNextLineWithoutCarryingAMarginAcrossTheBreak(): void
    {
        $css = '@page {height:40px} div {margin-top:10px;margin-break:keep}';
        $pages = $this->pages('A<br>B<br>C<div></div>D<br>E<div></div>F', $css, self::PAGES);
        self::assertSame([
            [['A', 0, 14], ['B', 0, 34]], [['C', 0, 14]], [['D', 0, 14], ['E', 0, 34]], [['F', 0, 14]],
        ], $this->lines($pages));
    }

    public function testTheFirstChildsTopMarginIsInsideTheFlowRootBackground(): void
    {
        $css = '@page {height:45px} section {display:flow-root;background:red;margin-top:10%;margin-break:keep}'
            .'p {margin-top:20%}';
        $pages = $this->pages('A<br>B<br>C<section><p>ABCDEFGHIJKLMN</p></section>', $css, self::PAGES);
        self::assertSame([
            [['A', 0, 14], ['B', 0, 34]], [['C', 0, 14]], [['AB', 0, 20]],
            [['CDEF', 0, 14], ['GHIJ', 0, 34]], [['KL', 0, 14], ['MN', 0, 34]],
        ], $this->lines($pages));
        self::assertEquals(new Rectangle('ff0000', 0, 2, 20, 24), $pages[2][0]);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 40), $pages[3][0]);
    }

    public function testAFractionalMarginOnThePreviousSheetDoesNotInvalidateTheNewSheet(): void
    {
        $css = '@page {height:30px} @page:left {width:42px} p {margin-top:25%;margin-break:keep}';
        $pages = $this->pages('ABCDEF<p>G</p>', $css, self::PAGES);
        self::assertSame([[['AB', 0, 14]], [['CDEF', 0, 14]], [['G', 0, 19]]], $this->lines($pages));
    }

    public function testGalleyRejectsAFractionalMarginOnTheDestinationSheet(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        $css = '@page {height:30px} @page:right {width:22px} p {margin-top:25%;margin-break:keep}';
        $this->pages('ABCDEF<p>G</p>', $css, self::PAGES);
    }

    public function testGalleyMovesTheLastLineOfAFlowRootToFitAnEnclosedBottomMargin(): void
    {
        $css = 'section {display:flow-root; background:red} p {margin-bottom:1px}';
        $pages = $this->pages('ABCDEFGHIJKL<section><p>ABCD</p></section>', $css, self::TWO_LINES);
        self::assertSame([[['AB', 0, 14]], [['CD', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 20, 20), $pages[2][0]);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 21), $pages[3][0]);
    }

    public function testChildMarginsStayInsideAnEmptyFlowRoot(): void
    {
        $css = 'section {display:flow-root; background:lime} p {margin-block:5px 7px}';
        $pages = $this->pages('ABCDEFGHIJKL<section><p></p></section>MNOPQ', $css, self::TWO_LINES);
        self::assertEquals(new Rectangle('00ff00', 0, 0, 20, 7), $pages[2][0]);
        self::assertSame([[['MN', 0, 21]], [['OPQ', 0, 14]]], $this->lines(array_slice($pages, 2)));
    }

    public function testTheChildMarginStaysInsideTheFlowRootOnTheNewSheet(): void
    {
        $css = 'section {display:flow-root; background:lime} p {margin-bottom:25%}';
        $pages = $this->pages('A<br>B<br>C<br>D<section><p></p></section>EFGHIJ', $css, self::TWO_LINES);
        self::assertEquals(new Rectangle('00ff00', 0, 0, 20, 5), $pages[2][0]);
        self::assertSame([['EF', 0, 19]], $this->lines($pages)[2]);
    }

    public function testAnEmptyBlockWithAPercentageMarginMustHavePositiveHeightOnTheNewSheet(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('automatic page break');
        $css = 'section {display:flow-root} p {margin-bottom:calc(25% - 5px)}';
        $this->pages('A<br>B<br>C<br>D<section><p></p></section>EFGHIJ', $css, self::TWO_LINES);
    }

    public function testTheNextLineMustFitBelowTheKeptMargin(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not fit in the printable area');
        $css = '@page {height:30px} p {margin-top:11px;margin-break:keep}';
        $this->pages('ABCDEF<p>G</p>', $css, self::PAGES);
    }

    public function testPercentageMarginsAreRelativeToTheWidthOfTheContainingBlock(): void
    {
        $css = '@page {height:30px} section {width:50%} p {margin-top:50%;margin-break:keep}';
        $pages = $this->pages('ABCDEF<section><p>G</p><p>H</p></section>', $css, self::PAGES);
        self::assertSame([
            [['AB', 0, 14]], [['CDEF', 0, 14]], [['G', 0, 19]], [['H', 0, 24]],
        ], $this->lines($pages));
    }

    #[TestWith(['margin-top:3px;margin-bottom:7px'])]
    #[TestWith(['margin-top:7px;margin-bottom:3px;margin-break:keep'])]
    #[TestWith(['margin-block:5px;margin-break:discard'])]
    public function testTheSameMarginsGiveTheSameLinePositionsAtBothWidths(string $rule): void
    {
        $body = str_repeat('<p>A</p><p>B</p><p>C</p>', 8);
        $css = '@page {height:48px} @page:left {height:75px} p {'.$rule.'}';
        $same = $this->pages($body, $css, '@page {width:40px;margin:0}');
        self::assertSame($this->lines($same), $this->lines($this->pages($body, $css, self::PAGES)));
    }

    #[TestWith(['auto', 18, 14])]
    #[TestWith(['discard', 14, 14])]
    #[TestWith(['keep', 18, 18])]
    public function testGalleyAppliesTheMarginBreakRuleAtLaterWidthChanges(string $rule, int $first, int $next): void
    {
        $css = '@page {height:30px} p {margin-top:4px;margin-break:'.$rule.'}';
        $pages = $this->pages('<p>A</p><p>B</p><p>C</p><p>D</p>', $css, self::PAGES);
        self::assertSame([
            [['A', 0, $first]], [['B', 0, $next]], [['C', 0, $next]], [['D', 0, $next]],
        ], $this->lines($pages));
    }

    public function testTheLastChildsBottomMarginStaysInsideTheFlowRootWhenItFits(): void
    {
        $css = '@page {height:40px} section {display:flow-root;background:red} p {margin-bottom:7px}';
        $pages = $this->pages('ABCDEFGHIJKL<section><p>AB</p></section>CD', $css, self::PAGES);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 20, 27), $pages[2][0]);
        self::assertSame([[['AB', 0, 14]], [['CD', 0, 14]]], $this->lines(array_slice($pages, 2)));
    }

    public function testTopBorderAndPaddingAppearOnlyOnTheBlocksFirstSheet(): void
    {
        $css = 'p {border-top:2px solid navy; padding-top:3px; background:red}';
        $pages = $this->pages('<p>ABCDEFGHIJKLMN</p>', $css, self::TWO_LINES);
        self::assertSame([
            [['AB', 0, 19]], [['CDEF', 0, 14], ['GHIJ', 0, 34]], [['KL', 0, 14], ['MN', 0, 34]],
        ], $this->lines($pages));
        self::assertEquals(new Rectangle('000080', 0, 0, 20, 2), $pages[0][0]);
        self::assertEquals(new Rectangle('ff0000', 0, 2, 20, 23), $pages[0][1]);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 40), $pages[1][0]);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 20, 40), $pages[2][0]);
    }

    public function testFirstLineCanStartOnANarrowerSheetWithTopPadding(): void
    {
        $pages = $this->pages('A<br>B<br>C<p>ABCDEFGHIJKLMN</p>', 'p {padding-top:3px}', self::TWO_LINES);
        self::assertSame([
            [['A', 0, 14], ['B', 0, 34]], [['C', 0, 14]], [['AB', 0, 17]],
            [['CDEF', 0, 14], ['GHIJ', 0, 34]], [['KL', 0, 14], ['MN', 0, 34]],
        ], $this->lines($pages));
    }

    #[TestWith(['padding-top:50%'])]
    #[TestWith(['padding-block-start:calc(25% + 25%)'])]
    public function testPercentageTopPaddingUsesTheContainingBlocksWidthOnTheDestinationSheet(string $padding): void
    {
        $css = 'section {width:50%} p {'.$padding.'}';
        $pages = $this->pages('A<br>B<br>C<section><p>G</p><p>H</p></section>', $css, self::TWO_LINES);
        self::assertSame([[['G', 0, 19]], [['H', 0, 24]]], $this->lines(array_slice($pages, 2)));
    }

    public function testTopPaddingCanSeparateMarginsOnTheDestinationSheet(): void
    {
        $css = self::KEPT.'section {padding-top:calc(10px - 25%)}';
        $pages = $this->pages(self::NESTED, $css, self::TWO_LINES);
        self::assertEquals(new Rectangle('ff0000', 0, 3, 20, 32), $pages[2][0]);
        self::assertSame([['AB', 0, 29]], $this->lines($pages)[2]);
    }

    public function testMarginsCollapseWhenTopPaddingResolvesToZero(): void
    {
        $css = self::KEPT.'section {padding-top:calc(25% - 5px)}';
        $pages = $this->pages(self::NESTED, $css, self::TWO_LINES);
        self::assertEquals(new Rectangle('ff0000', 0, 7, 20, 20), $pages[2][0]);
        self::assertSame([['AB', 0, 21]], $this->lines($pages)[2]);
    }

    public function testTopBorderRemainsWhenTopPaddingResolvesToZero(): void
    {
        $css = self::KEPT.'section {padding-top:calc(25% - 5px); border-top:2px solid navy}';
        $pages = $this->pages(self::NESTED, $css, self::TWO_LINES);
        self::assertEquals(new Rectangle('000080', 0, 3, 20, 2), $pages[2][0]);
        self::assertEquals(new Rectangle('ff0000', 0, 5, 20, 27), $pages[2][1]);
        self::assertSame([['AB', 0, 26]], $this->lines($pages)[2]);
    }

    public function testChildMarginStaysInsideAFlowRootWithoutPadding(): void
    {
        $css = self::KEPT.'section {padding-top:calc(25% - 5px); display:flow-root}';
        $pages = $this->pages(self::NESTED, $css, self::TWO_LINES);
        self::assertEquals(new Rectangle('ff0000', 0, 3, 20, 27), $pages[2][0]);
        self::assertSame([['AB', 0, 24]], $this->lines($pages)[2]);
    }

    public function testFractionalTopPaddingOnThePreviousSheetDoesNotInvalidateTheFirstLine(): void
    {
        $css = '@page {height:30px} @page :left {width:42px} p {padding-top:25%}';
        $pages = $this->pages('ABCDEF<p>G</p>', $css, self::PAGES);
        self::assertSame([[['AB', 0, 14]], [['CDEF', 0, 14]], [['G', 0, 19]]], $this->lines($pages));
    }

    public function testGalleyRejectsFractionalTopPaddingOnTheDestinationSheet(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        $css = '@page {height:30px} @page :right {width:22px} p {padding-top:25%}';
        $this->pages('ABCDEF<p>G</p>', $css, self::PAGES);
    }

    public function testTopBorderAndPaddingMustFitWithTheFirstLine(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not fit in the printable area');
        $this->pages('A<br>B<br>C<p>D</p>', 'p {padding-top:19px; border-top:2px solid}', self::TWO_LINES);
    }

    #[TestWith(['padding-top:3px', 3])]
    #[TestWith(['border-top:1px solid', 1])]
    #[TestWith(['padding-top:25%', 5])]
    public function testAnEmptyBlockCanStartASheetWithOnlyItsTopEdge(string $rule, int $height): void
    {
        $pages = $this->pages('ABCDEFGHIJKL<p></p>MNOP', 'p {background:red;'.$rule.'}', self::TWO_LINES);
        self::assertEquals($height, $pages[2][0]->heightPx);
        self::assertSame([[['MN', 0, 14 + $height]], [['OP', 0, 14]]], $this->lines(array_slice($pages, 2)));
    }

    public function testSpaceForTheFirstLineIncludesTheKeptMarginAndBothTopEdges(): void
    {
        $css = 'section {padding-top:10%; margin-top:4px; margin-break:keep}'
            .'p {padding-top:20%; border-top:1px solid; margin-top:3px}';
        $pages = $this->pages(self::NESTED, $css, self::TWO_LINES);
        self::assertEquals(new Rectangle('000000', 0, 9, 20, 1), $pages[2][0]);
        self::assertSame([['AB', 0, 28]], $this->lines($pages)[2]);
    }

    #[TestWith(['display:flow-root; margin:5px 0 6px', 40])]
    #[TestWith(['margin:8px 0 7px; padding-top:calc(10% - 4px)', 42])]
    public function testCollapsedGapIncludesBothMarginsOfAnEmptyChildWithZeroPadding(string $rule, int $baseline): void
    {
        $css = '@page {height:50px} div {'.$rule.'} p {margin-top:4px}';
        $pages = $this->pages('A<br>B<br>C<br>D<br>E<div></div><p>F</p>', $css, self::PAGES);
        self::assertSame([['E', 0, 14], ['F', 0, $baseline]], $this->lines($pages)[2]);
    }

    public function testNestedPercentagePaddingMatchesFixedPaddingAtTheSameWidths(): void
    {
        $body = 'A<br>B<br>C<section><p>G</p><p>H</p></section>';
        $css = 'section {padding-top:10%; width:50%} p {padding-top:20%}';
        $fixed = 'section {padding-top:2px; width:50%} p {padding-top:2px} p+p {padding-top:4px}';
        self::assertSame($this->lines($this->pages($body, $fixed, self::TWO_LINES)),
            $this->lines($this->pages($body, $css, self::TWO_LINES)));
    }

    public function testFirstChildsMarginStaysInsideABlockWithATopBorder(): void
    {
        $css = 'section {border-top:2px solid navy; background:red} p {margin-top:5px}';
        $pages = $this->pages(self::NESTED, $css, self::TWO_LINES);
        self::assertEquals(new Rectangle('ff0000', 0, 2, 20, 25), $pages[2][1]);
        self::assertSame([['AB', 0, 21]], $this->lines($pages)[2]);
    }

    public function testTopPaddingAndTheMarkerMustFitTogether(): void
    {
        $css = '@page {size:120px 58px} @page :right {width:80px}'
            .'ol {padding-left:36px; padding-top:5px} li::marker {line-height:36px}';
        $pages = $this->pages('A<br>B<br>C<ol><li>D</li></ol>', $css, self::PAGES);
        self::assertSame([[['A', 0, 14], ['B', 0, 34]], [['C', 0, 14]], [['D', 36, 27]]], $this->lines($pages));
        self::assertSame('1.', $pages[2][0]->markers[0]->text);
    }

    public function testGalleyIncludesTheTopEdgeWhenTwoBlocksShareASheet(): void
    {
        $css = '@page {height:50px} p {padding-top:10%; border-top:2px solid}';
        $pages = $this->pages('<p>A</p><p>B</p><p>C</p><p>D</p><p>E</p><p>F</p>', $css, self::PAGES);
        self::assertSame([
            [['A', 0, 18], ['B', 0, 42]], [['C', 0, 20]], [['D', 0, 18], ['E', 0, 42]], [['F', 0, 20]],
        ], $this->lines($pages));
    }

    public function testContentBackgroundStartsBelowTheTopPadding(): void
    {
        $pages = $this->pages(self::NESTED, 'p {padding-top:5px; background:red content-box}', self::TWO_LINES);
        self::assertEquals(new Rectangle('ff0000', 0, 5, 20, 20), $pages[2][0]);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 40), $pages[3][0]);
    }

    public function testAnEmptyBlockWithZeroPaddingLosesItsMarginAtAPageBreak(): void
    {
        $css = '@page {height:50px} div {padding-top:calc(25% - 10px); margin-top:75%; margin-break:keep}'
            .'section {margin-top:5%}';
        $pages = $this->pages('A<br>B<br>C<br>D<br>E<div><section></section></div>F', $css, self::PAGES);
        self::assertSame([[['E', 0, 14]], [['F', 0, 14]]], $this->lines(array_slice($pages, 2)));
    }

    public function testBottomPaddingAndBorderAppearOnlyOnTheLastSheetOfTheBlock(): void
    {
        $pages = $this->pages('<p>ABCDEFGHIJKLMN</p>', self::BOTTOM, self::FIFTY);
        self::assertSame([
            [['AB', 0, 14], ['CD', 0, 34]], [['EFGH', 0, 14], ['IJKL', 0, 34]], [['MN', 0, 14]],
        ], $this->lines($pages));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 20, 40), $pages[0][0]);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 40), $pages[1][0]);
        self::assertEquals(new Rectangle('000080', 0, 25, 20, 2), $pages[2][0]);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 20, 25), $pages[2][1]);
    }

    public function testGalleyCalculatesBottomPaddingFromTheContainingBlockWidthOnTheLastSheet(): void
    {
        $pages = $this->pages('<p>ABCDEFGHIJKLMNOPQ</p>', self::BOTTOM, self::FIFTY);
        self::assertEquals(new Rectangle('000080', 0, 30, 40, 2), $pages[3][0]);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 30), $pages[3][1]);
    }

    public function testGalleyCalculatesTopAndBottomPaddingFromDifferentContainingBlockWidths(): void
    {
        $css = 'p {padding-block:10% 25%; background:red}';
        $pages = $this->pages('<p>ABCDEFGHIJKLMNOPQ</p>', $css, self::FIFTY);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 20, 42), $pages[0][0]);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 40), $pages[1][0]);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 20, 40), $pages[2][0]);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 30), $pages[3][0]);
    }

    public function testTheNextBlockStartsBelowTheBottomBorder(): void
    {
        $pages = $this->pages('<p>ABCDEFGHIJKLMN</p>Z', self::BOTTOM, self::FIFTY);
        self::assertSame([['MN', 0, 14], ['Z', 0, 41]], $this->lines($pages)[2]);
    }

    public function testTheLastChildsBottomMarginStaysInsideTheBackgroundWhenTheParentHasBottomPadding(): void
    {
        $css = 'section {background:red; padding-bottom:5px} p {margin-bottom:3px}';
        $pages = $this->pages(self::LAST_CHILD, $css, self::FIFTY);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 20, 28), $pages[2][0]);
        self::assertSame([['E', 0, 14], ['F', 0, 42]], $this->lines($pages)[2]);
    }

    public function testTheLastChildsBottomMarginCanCollapseWhenBottomPaddingIsZero(): void
    {
        $css = 'section {background:red; padding-bottom:calc(25% - 5px)} p {margin-bottom:7px}';
        $pages = $this->pages(self::LAST_CHILD, $css, self::FIFTY);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 20, 20), $pages[2][0]);
        self::assertSame([['E', 0, 14], ['F', 0, 41]], $this->lines($pages)[2]);
    }

    public function testNestedBottomEdgesMustFitTogetherOnTheLastSheet(): void
    {
        $css = 'section {border-bottom:3px solid; padding-bottom:2px}';
        $pages = $this->pages(self::LAST_CHILD, $css.'p {padding-bottom:25px}', self::FIFTY);
        self::assertEquals(new Rectangle('000000', 0, 47, 20, 3), $pages[2][0]);
        self::assertSame([[['E', 0, 14]], [['F', 0, 14]]], $this->lines(array_slice($pages, 2)));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('automatic page break');
        $this->pages(self::LAST_CHILD, $css.'p {padding-bottom:26px}', self::FIFTY);
    }

    public function testTheBottomBorderFitsExactlyBelowTheLastLine(): void
    {
        $pages = $this->pages('<p>ABCDEFGHIJKLMNOP</p>', 'p {border-bottom:10px solid navy}', self::FIFTY);
        self::assertEquals(new Rectangle('000080', 0, 40, 20, 10), $pages[2][0]);
        self::assertSame([['MN', 0, 14], ['OP', 0, 34]], $this->lines($pages)[2]);
    }

    #[TestWith(['border-bottom:11px solid'])]
    #[TestWith(['padding-bottom:11px'])]
    #[TestWith(['padding-block-end:10px; border-bottom:1px solid'])]
    public function testGalleyMovesTheLastLineWithTheBottomPaddingAndBorder(string $rule): void
    {
        $pages = $this->pages('<p>ABCDEFGHIJKLMNOP</p>', 'p {'.$rule.'}', self::FIFTY);
        self::assertSame([
            [['AB', 0, 14], ['CD', 0, 34]], [['EFGH', 0, 14], ['IJKL', 0, 34]], [['MN', 0, 14]], [['OP', 0, 14]],
        ], $this->lines($pages));
    }

    public function testGalleyRecalculatesBottomPaddingOnAWiderSheet(): void
    {
        $css = 'p {padding-bottom:50%; border-bottom:1px solid navy; background:red}';
        $pages = $this->pages('<p>ABCDEFGHIJKLMNOP</p>Z', $css, self::FIFTY);
        self::assertSame([[['MN', 0, 14]], [['OP', 0, 14]], [['Z', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 20, 20), $pages[2][0]);
        self::assertEquals(new Rectangle('000080', 0, 40, 40, 1), $pages[3][0]);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 40), $pages[3][1]);
    }

    public function testGalleyRewrapsTheLastLineAcrossNarrowerSheets(): void
    {
        $pages = $this->pages('<p>ABCDEFGHIJKL</p>', 'p {border-bottom:11px solid navy}', self::FIFTY);
        self::assertSame([
            [['AB', 0, 14], ['CD', 0, 34]], [['EFGH', 0, 14]], [['IJ', 0, 14]], [['KL', 0, 14]],
        ], $this->lines($pages));
        self::assertCount(1, $pages[2]);
        self::assertEquals(new Rectangle('000080', 0, 20, 40, 11), $pages[3][0]);
    }

    public function testGalleyBreaksTheLastLineBeforeALinkOnANarrowerSheet(): void
    {
        $css = self::FIFTY.'p {padding-bottom:11px} a {color:red}';
        $body = '<p>ABCDEFGHIJ<a href="https://example.org/">KL</a></p>';
        $pages = $this->pages($body, '', $css);
        self::assertSame([[['IJ', 0, 14]], [['KL', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertSame([], $pages[2][0]->colorChanges);
        self::assertSame('ff0000', $pages[3][0]->color);
        $pdf = Pdf::html('<style>'.$css.'</style>'.$body, externalLinks: true)->output();
        self::assertSame(1, substr_count($pdf, '/Subtype /Link '));
        self::assertStringContainsString('/Rect [0.000000 22.500000 14.400000 37.500000]', $pdf);
    }

    public function testGalleyMovesASingleLineWithItsIndentAndBothEdges(): void
    {
        $css = 'p {padding-block:2px 9px; text-indent:25%; background:red}';
        $pages = $this->pages('A<br>B<br>C<p>E</p>', $css, self::FIFTY);
        self::assertSame([[['C', 0, 14]], [['E', 5, 16]]], $this->lines(array_slice($pages, 1)));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 20, 31), $pages[2][0]);
    }

    public function testGalleyMovesTheListMarkerWithTheItemsOnlyLine(): void
    {
        $css = '@page {width:120px} @page:right {width:80px} ol {padding:0; list-style:inside decimal}'
            .'li {padding-bottom:11px}';
        $pages = $this->pages('A<br>B<br>C<ol><li>EF</li></ol>', $css, self::FIFTY);
        self::assertSame([[['C', 0, 14]], [['EF', 28.8, 14]]], $this->lines(array_slice($pages, 1)));
        self::assertSame(['1.'], array_column($pages[2][0]->markers, 'text'));
    }

    public function testGalleyMovesAnEmptyListItemWithItsMarkerAndBottomPadding(): void
    {
        $css = '@page {width:120px} @page:right {width:80px} ol {padding-left:40px} li {padding-bottom:11px}';
        $pages = $this->pages('A<br>B<br>C<ol><li></li></ol>', $css, self::FIFTY);
        self::assertSame([[['C', 0, 14]], [['', 40, 14]]], $this->lines(array_slice($pages, 1)));
        self::assertSame(['1.'], array_column($pages[2][0]->markers, 'text'));
    }

    #[TestWith(['F<br>G'])]
    #[TestWith(['F<p>G</p>'])]
    public function testGalleyReservesBottomPaddingOnlyForTheLastRun(string $content): void
    {
        $body = 'A<br>B<br>C<br>D<br>E<section>'.$content.'</section>';
        $pages = $this->pages($body, 'section {padding-bottom:11px}', self::FIFTY);
        self::assertSame([[['E', 0, 14], ['F', 0, 34]], [['G', 0, 14]]], $this->lines(array_slice($pages, 2)));
    }

    public function testGalleyMovesAChildBlocksLastLineWithItsOwnBottomEdge(): void
    {
        $css = 'p {padding-bottom:11px} section {background:red; border-bottom:3px solid navy}';
        $pages = $this->pages('A<br>B<br>C<br>D<br>E<section><p>EF</p></section>', $css, self::FIFTY);
        self::assertSame([[['E', 0, 14]], [['EF', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('000080', 0, 31, 40, 3), $pages[3][0]);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 31), $pages[3][1]);
    }

    public function testGalleyMovesALineWithATallSpanWhenTheBottomBorderDoesNotFit(): void
    {
        $css = 'p {border-bottom:3px solid navy} span {color:red; line-height:28px}';
        $pages = $this->pages('A<br>B<br>C<br>D<br>E<p><span>F</span></p>', $css, self::FIFTY);
        self::assertSame([[['E', 0, 14]], [['F', 0, 18]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('000080', 0, 28, 40, 3), $pages[3][0]);
        self::assertSame('ff0000', $pages[3][1]->color);
    }

    public function testGalleyMovesTheLastLineToASheetWithADifferentHeight(): void
    {
        $css = '@page :nth(4) {height:31px} p {border-bottom:11px solid navy}';
        $pages = $this->pages('<p>ABCDEFGHIJKLMNOP</p>', $css, self::FIFTY);
        self::assertSame([[['MN', 0, 14]], [['OP', 0, 14]]], $this->lines(array_slice($pages, 2)));
        self::assertEquals(new Rectangle('000080', 0, 20, 40, 11), $pages[3][0]);
    }

    public function testTheLastLineMustFitWithTheBottomEdgeOnAFreshSheet(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('automatic page break');
        $this->pages('<p>ABCDEFGHIJKLMNOP</p>', 'p {padding-bottom:31px}', self::FIFTY);
    }

    #[TestWith(['border-bottom:1px solid', 1])]
    #[TestWith(['padding-bottom:1px', 1])]
    #[TestWith(['padding-bottom:25%', 5])]
    public function testAnEmptyBlockCanStartASheetWithOnlyItsBottomEdge(string $rule, int $height): void
    {
        $pages = $this->pages('ABCDEFGHIJKL<p></p>MNOP', 'p {background:red;'.$rule.'}', self::TWO_LINES);
        self::assertEquals($height, $pages[2][0]->heightPx);
        self::assertSame([[['MN', 0, 14 + $height]], [['OP', 0, 14]]], $this->lines(array_slice($pages, 2)));
    }

    public function testGalleyCentersARuleAtTheNewSheetsWidth(): void
    {
        $css = 'hr {width:50%; border:0; border-top:2px solid navy}';
        $pages = $this->pages('A<br>B<br>C<br>D<hr>EFGHIJ', $css, self::TWO_LINES);
        self::assertEquals(new Rectangle('000080', 5, 0, 10, 2), $pages[2][0]);
        self::assertSame([[['EF', 0, 16]], [['GHIJ', 0, 14]]], $this->lines(array_slice($pages, 2)));
    }

    public function testARuleFitsAboveTheFirstLineOnTheNextSheet(): void
    {
        $pages = $this->pages('A<br>B<br>C<hr>DEFGHIJ', '@page:right {height:22px}', self::TWO_LINES);
        self::assertContainsEquals(new Rectangle('808080', 0, 0, 20, 1), $pages[2]);
        self::assertContainsEquals(new Rectangle('808080', 0, 1, 20, 1), $pages[2]);
        self::assertSame([['DE', 0, 16]], $this->lines($pages)[2]);
    }

    public function testARuleOnTheFirstSheetDoesNotChangeLaterLineBreaks(): void
    {
        $pages = $this->pages('<hr>ABCDEFGHIJKLMNOP', '', self::TWO_LINES);
        self::assertSame([
            [['AB', 0, 16]], [['CDEF', 0, 14], ['GHIJ', 0, 34]], [['KL', 0, 14], ['MN', 0, 34]], [['OP', 0, 14]],
        ], $this->lines($pages));
    }

    public function testGalleyDoesNotAddAParagraphTagForAHorizontalRule(): void
    {
        $pdf = Pdf::html('<style>'.self::TWO_LINES.'</style><p>ABCDEFGHIJKL</p><hr><p>MNOP</p>');
        self::assertCount(4, $pdf->papers);
        self::assertSame(2, substr_count($pdf->output(), '/S /P '));
    }

    public function testPaddingOnAnEmptyBlockCanFillTheRestOfASheet(): void
    {
        $css = 'p {padding-block:25%; background:red}';
        $pages = $this->pages('A<br>B<br>C<p></p>DEFGHIJ', $css, self::TWO_LINES);
        self::assertContainsEquals(new Rectangle('ff0000', 0, 20, 40, 20), $pages[1]);
        self::assertSame([['DE', 0, 14], ['FG', 0, 34]], $this->lines($pages)[2]);
    }

    public function testGalleyMovesTheEntireBlockAndRecalculatesItsPaddingWhenItIsOnePixelTooTall(): void
    {
        $css = 'p {padding-block:25%; background:red; border-bottom:1px solid navy}';
        $pages = $this->pages('A<br>B<br>C<p></p>DEFGHIJ', $css, self::TWO_LINES);
        self::assertCount(1, $pages[1]);
        self::assertContainsEquals(new Rectangle('000080', 0, 10, 20, 1), $pages[2]);
        self::assertContainsEquals(new Rectangle('ff0000', 0, 0, 20, 10), $pages[2]);
        self::assertSame([['DE', 0, 25]], $this->lines($pages)[2]);
    }

    #[TestWith(['auto', 0])]
    #[TestWith(['keep', 5])]
    #[TestWith(['discard', 0])]
    public function testGalleyRetainsOnlyTheRequestedTopMarginOnAnEmptyBlock(string $rule, int $top): void
    {
        $css = 'p {padding-block:25%; background:red; margin-top:25%; margin-break:'.$rule.'}';
        $pages = $this->pages('A<br>B<br>C<p></p>DEFGHIJ', $css, self::TWO_LINES);
        self::assertEquals(new Rectangle('ff0000', 0, $top, 20, 10), $pages[2][0]);
        self::assertSame([['DE', 0, 24 + $top]], $this->lines($pages)[2]);
    }

    public function testAnEmptyBlockAndItsParentStartOnTheSameSheet(): void
    {
        $css = 'p {padding-block:25%; background:red} section {padding-top:5px; background:lime}';
        $pages = $this->pages('A<br>B<br>C<section><p></p>DEFGHIJ</section>', $css, self::TWO_LINES);
        self::assertEquals(new Rectangle('00ff00', 0, 0, 20, 35), $pages[2][0]);
        self::assertEquals(new Rectangle('ff0000', 0, 5, 20, 10), $pages[2][1]);
        self::assertSame([['DE', 0, 29]], $this->lines($pages)[2]);
    }

    public function testATopBorderDoesNotPreventTheLastChildsBottomMarginFromCollapsingWithTheNextBlocksTopMargin(): void
    {
        $css = 'section {border-top:1px solid navy} p {margin-bottom:24px} div {margin-top:4px}';
        $body = 'A<br>B<br>C<section><p></p></section><div>DEFGHIJ</div>';
        $pages = $this->pages($body, $css, self::TWO_LINES);
        self::assertContainsEquals(new Rectangle('000080', 0, 20, 40, 1), $pages[1]);
        self::assertSame([['DE', 0, 14], ['FG', 0, 34]], $this->lines($pages)[2]);
    }

    public function testGalleyCanMoveAnEmptyBlockToAWiderSheet(): void
    {
        $css = 'p {padding-block:25%; background:red}';
        $pages = $this->pages('A<br>B<br>C<br>D<br>E<br>F<p></p>GHIJKL', $css, self::TWO_LINES);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 20), $pages[3][0]);
        self::assertSame([[['GHIJ', 0, 34]], [['KL', 0, 14]]], $this->lines(array_slice($pages, 3)));
    }

    public function testGalleyUsesTheParentsContentWidthForEmptyBlocks(): void
    {
        $css = 'section {width:50%} p {padding-top:50%; background:red}';
        $pages = $this->pages('A<br>B<br>C<br>D<section><p></p></section>EFGHIJ', $css, self::TWO_LINES);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 10, 5), $pages[2][0]);
    }

    public function testTheBackgroundOfAnEmptyBlockCoversItsPadding(): void
    {
        $css = '@page:left {width:42px} p {padding-top:25%; background:red}';
        $pages = $this->pages('A<br>B<br>C<br>D<p></p>EFGHIJ', $css, self::TWO_LINES);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 20, 5), $pages[2][0]);
    }

    public function testPaddingAtTheNewWidthMustBeAWholeNumberOfPixels(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        $this->pages('A<br>B<br>C<br>D<p></p>EFGHIJ', '@page:right {width:22px} p {padding-top:25%}', self::TWO_LINES);
    }

    public function testAnEmptyBlockMustFitOnTheNewSheet(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not fit in the printable area');
        $this->pages('A<br>B<br>C<br>D<p></p>EFGHIJ', 'p {padding-top:41px}', self::TWO_LINES);
    }

    public function testAnEmptyBlockMustHavePositiveHeightOnTheNewSheet(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('automatic page break');
        $this->pages('A<br>B<br>C<br>D<p></p>EFGHIJ', 'p {padding-top:calc(25% - 5px)}', self::TWO_LINES);
    }

    public function testAdjacentEmptyBlocksCanFillAnEntireSheet(): void
    {
        $body = 'A<br>B<br>C<br>D'.str_repeat('<p></p>', 9).'EFGHIJKLMN';
        $pages = $this->pages($body, 'p {padding-top:25%; background:red}', self::TWO_LINES);
        self::assertCount(8, $pages[2]);
        foreach ($pages[2] as $index => $band) {
            self::assertEquals(new Rectangle('ff0000', 0, $index * 5, 20, 5), $band);
        }
        self::assertEquals(new Rectangle('ff0000', 0, 0, 40, 10), $pages[3][0]);
        self::assertSame([['EFGH', 0, 24]], $this->lines($pages)[3]);
    }

    public function testAnEmptyBlockCanEndTheDocument(): void
    {
        $pages = $this->pages('A<br>B<br>C<br>D<p></p>', 'p {padding-top:25%; background:red}', self::TWO_LINES);
        self::assertCount(3, $pages);
        self::assertEquals([new Rectangle('ff0000', 0, 0, 20, 5)], $pages[2]);
    }

    public function testGalleySkipsTheWholePixelCheckForBottomPaddingOnEarlierSheets(): void
    {
        $css = '@page :left {width:42px} p {padding-bottom:25%}';
        $pages = $this->pages('<p>ABCDEFGHIJKLMN</p>Z', $css, self::FIFTY);
        self::assertSame([['MN', 0, 14], ['Z', 0, 39]], $this->lines($pages)[2]);
    }

    public function testGalleyChecksBottomPaddingForWholePixelsUsingTheContentWidthOnTheLastSheet(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        $this->pages('<p>ABCDEFGHIJKLMN</p>', '@page :right {width:22px} p {padding-bottom:25%}', self::FIFTY);
    }

    public function testTheBackgroundCanEndAboveTheBottomPadding(): void
    {
        $css = 'p {padding-bottom:25%; background:red content-box}';
        $pages = $this->pages('<p>ABCDEFGHIJKLMN</p>Z', $css, self::FIFTY);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 20, 20), $pages[2][0]);
        self::assertSame([['MN', 0, 14], ['Z', 0, 39]], $this->lines($pages)[2]);
    }

    public function testGalleyCalculatesPercentageBottomPaddingFromTheParentsContentWidth(): void
    {
        $css = 'section {width:50%} p {padding-bottom:50%; background:red}';
        $pages = $this->pages(self::LAST_CHILD, $css, self::FIFTY);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 10, 25), $pages[2][0]);
        self::assertSame([['E', 0, 14], ['F', 0, 39]], $this->lines($pages)[2]);
    }

    public function testTopAndBottomPaddingAndBordersMustFitWithASingleLine(): void
    {
        $css = 'p {padding-block:30% 10%; border-block:1px solid}';
        $pages = $this->pages('A<br>B<br>C<br>D<p>E</p>F', $css, self::FIFTY);
        self::assertEquals(new Rectangle('000000', 0, 0, 20, 1), $pages[2][0]);
        self::assertEquals(new Rectangle('000000', 0, 29, 20, 1), $pages[2][1]);
        self::assertSame([['E', 0, 21], ['F', 0, 44]], $this->lines($pages)[2]);
    }

    public function testTheNextBlockCanStartOnTheSameSheetAsTheBottomPadding(): void
    {
        $pages = $this->pages('<p>ABCDEFGHIJKLMNOPQ</p>Z', 'p {padding-bottom:25%}', self::FIFTY);
        self::assertSame([['Q', 0, 14], ['Z', 0, 44]], $this->lines($pages)[3]);
    }

    public function testTheNextParagraphStartsOnANarrowerSheetWhenItCannotFitBelowTheBottomEdge(): void
    {
        $css = 'p {padding-bottom:25%; border-bottom:1px solid}';
        $pages = $this->pages('<p>ABCDEFGHIJKLMNOPQ</p>Z', $css, self::FIFTY);
        self::assertSame([[['Q', 0, 14]], [['Z', 0, 14]]], $this->lines(array_slice($pages, 3)));
    }

    #[TestWith(['widows:2'])]
    #[TestWith(['orphans:2'])]
    #[TestWith(['break-inside:avoid'])]
    #[TestWith(['break-after:avoid'])]
    #[TestWith(['min-height:10px'])]
    public function testGalleyRejectsLaterWidthChangesForRowsThatRequireBreakPlanning(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('automatic page break');
        Pdf::html('<style>'.self::PAGES.'@page {height:40px} p {'.$rule.'}</style><p>ABCDEFGHIJKLMNOPQRSTUVWXYZ</p>');
    }

    public function testLargerLettersCanChangeLineHeightAndWhereTextWraps(): void
    {
        $pages = $this->pages('<p>ABCD<span>EFGH</span>IJKLMNOPQRSTUVWXYZ</p>', 'span {font-size:20px}', self::TWO_LINES);
        self::assertSame([
            [['AB', 0, 14], ['CD', 0, 34]], [['EFG', 0, 18]], [['H', 0, 18]],
            [['IJKL', 0, 14], ['MNOP', 0, 34]], [['QR', 0, 14], ['ST', 0, 34]], [['UVWX', 0, 14], ['YZ', 0, 34]],
        ], $this->lines($pages));
        self::assertSame(20, $pages[2][0]->fontSizePx);
        self::assertSame(16, $pages[3][0]->fontSizePx);
    }

    public function testATallSpanCanStartOnANarrowerSheet(): void
    {
        $pages = $this->pages('A<br>B<br>C<br><span>D</span>EFGHIJKLMN', self::TALL, self::TWO_LINES);
        self::assertSame([
            [['A', 0, 14], ['B', 0, 34]], [['C', 0, 14]], [['DE', 0, 20]],
            [['FGHI', 0, 14], ['JKLM', 0, 34]], [['N', 0, 14]],
        ], $this->lines($pages));
        self::assertSame('ff0000', $pages[2][0]->color);
        self::assertSame([1 => '000000'], $pages[2][0]->colorChanges);
    }

    public function testATallSpanCanStartOnAWiderSheet(): void
    {
        $pages = $this->pages('A<br>B<br>C<br>D<br>E<br><span>F</span>GHIJKLMN', self::TALL, self::TWO_LINES);
        self::assertSame([
            [['E', 0, 14]], [['FGHI', 0, 20]], [['JK', 0, 14], ['LM', 0, 34]], [['N', 0, 14]],
        ], $this->lines(array_slice($pages, 2)));
        self::assertSame('ff0000', $pages[3][0]->color);
        self::assertSame([1 => '000000'], $pages[3][0]->colorChanges);
    }

    public function testLineHeightDependsOnWhichSpansFitAtTheNewWidth(): void
    {
        $pages = $this->pages('ABCDEFGHIJ<span>K</span>LMNOPQRST', self::TALL, self::TWO_LINES);
        self::assertSame([
            [['AB', 0, 14], ['CD', 0, 34]], [['EFGH', 0, 14]], [['IJ', 0, 14]],
            [['KLMN', 0, 20]], [['OP', 0, 14], ['QR', 0, 34]], [['ST', 0, 14]],
        ], $this->lines($pages));
        self::assertSame([], $pages[2][0]->colorChanges);
        self::assertSame('ff0000', $pages[3][0]->color);
        self::assertSame([1 => '000000'], $pages[3][0]->colorChanges);
    }

    public function testTheLineCanWrapBeforeTheTallSpanOnTheNewSheet(): void
    {
        $css = 'span {font-size:20px; line-height:32px; color:red}';
        $pages = $this->pages('A<br>B<br>C<br>AB<span>CD</span>EFGH', $css, self::TWO_LINES);
        self::assertSame([
            [['AB', 0, 14]], [['CDE', 0, 22]], [['FG', 0, 14], ['H', 0, 34]],
        ], $this->lines(array_slice($pages, 2)));
        self::assertSame(20, $pages[3][0]->fontSizePx);
        self::assertSame([2 => 16], $pages[3][0]->sizeChanges);
        self::assertSame([2 => '000000'], $pages[3][0]->colorChanges);
    }

    public function testLineHeightIncludesBothRaisedAndLoweredText(): void
    {
        $css = 'span {vertical-align:6px} i {vertical-align:-5px}';
        $pages = $this->pages('A<br>B<br>C<br><span>D</span><i>E</i>FGHIJ', $css, self::TWO_LINES);
        self::assertSame([['DE', 0, 20]], $this->lines($pages)[2]);
        self::assertSame([6, -5], $pages[2][0]->riseChanges);
        self::assertSame(11, $pages[2][0]->belowBaselinePx);
        self::assertSame([], $pages[3][0]->riseChanges);
    }

    public function testAnEmptySpanAffectsOnlyItsOwnLineHeight(): void
    {
        $pages = $this->pages('A<br>B<br>C<br>D<span></span>EFGHIJKLMN', self::TALL, self::TWO_LINES);
        self::assertSame([['DE', 0, 20]], $this->lines($pages)[2]);
        self::assertSame('000000', $pages[2][0]->color);
        self::assertSame([], $pages[2][0]->colorChanges);
        self::assertSame([['FGHI', 0, 14], ['JKLM', 0, 34]], $this->lines($pages)[3]);
    }

    public function testAnInsideListMarkerStaysWithTheFirstLineOnTheNextSheet(): void
    {
        $css = self::TALL.'@page {width:120px} @page:right {width:80px} ol {list-style:inside decimal; padding:0}';
        $pages = $this->pages('A<br>B<br>C<ol><li><span>AB</span> CD</li></ol>', $css, self::TWO_LINES);
        self::assertSame([[['C', 0, 14]], [['AB CD', 28.8, 20]]], $this->lines(array_slice($pages, 1)));
        self::assertSame(['1.'], array_column($pages[2][0]->markers, 'text'));
        self::assertSame([2 => '000000'], $pages[2][0]->colorChanges);
    }

    public function testTheFirstLineKeepsItsIndentOnTheNextSheet(): void
    {
        $pages = $this->pages('A<br>B<br>C<p><span>ABCD</span>EFGH</p>', self::TALL.'p {text-indent:10px}', self::TWO_LINES);
        self::assertSame([
            [['A', 10, 20]], [['BCDE', 0, 20]], [['FG', 0, 14], ['H', 0, 34]],
        ], $this->lines(array_slice($pages, 2)));
        self::assertSame([3 => '000000'], $pages[3][0]->colorChanges);
    }

    public function testAContinuationLineKeepsItsHangingIndentOnTheNextSheet(): void
    {
        $css = self::TALL.'p {text-indent:10px hanging}';
        $pages = $this->pages('A<br>B<p>ABCD<span>EFGH</span>IJKL</p>', $css, self::TWO_LINES);
        self::assertSame([
            [['ABCD', 0, 14]], [['E', 10, 20]], [['FGH', 10, 20]], [['I', 10, 14], ['J', 10, 34]], [['KL', 10, 14]],
        ], $this->lines(array_slice($pages, 1)));
    }

    public function testTheFirstLineIncludesTopPaddingAndTheHeightOfTheTallestSpan(): void
    {
        $css = self::TALL.'p {padding-top:5px}';
        $pages = $this->pages('A<br>B<br>C<p><span>ABCD</span>EFGH</p>', $css, self::TWO_LINES);
        self::assertSame([
            [['C', 0, 14]], [['AB', 0, 25]], [['CDEF', 0, 20]], [['GH', 0, 14]],
        ], $this->lines(array_slice($pages, 1)));
    }

    public function testLinkAndColorStayWithTheRewrappedText(): void
    {
        $css = self::TWO_LINES.'a {line-height:32px; color:red}';
        $body = 'A<br>B<br>C<br><a href="https://example.org/">DEFG</a>HIJKL';
        $pages = $this->pages($body, '', $css);
        self::assertSame([['DE', 0, 20]], $this->lines($pages)[2]);
        self::assertSame([['FGHI', 0, 20]], $this->lines($pages)[3]);
        self::assertSame('ff0000', $pages[3][0]->color);
        self::assertSame([2 => '000000'], $pages[3][0]->colorChanges);
        $pdf = Pdf::html('<style>'.$css.'</style>'.$body, externalLinks: true)->output();
        self::assertSame(1, substr_count($pdf, '/S /Link '));
        self::assertSame(2, substr_count($pdf, '/Subtype /Link '));
        self::assertSame(2, substr_count($pdf, '/Rect [0.000000 6.000000 14.400000 30.000000]'));
    }

    public function testTallTextMustFitOnTheNewSheet(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not fit in the printable area');
        $this->pages('A<br>B<br><span>C</span>', self::TALL.'@page:right {height:30px}', self::TWO_LINES);
    }

    public function testARepeatedSpanKeepsItsSizeAndColorAcrossPageBreaks(): void
    {
        $body = str_repeat('AB<span>CD</span>EF', 200);
        $pages = $this->pages($body, self::TALL.'span {font-size:20px}', self::TWO_LINES);
        $text = '';
        $styles = [];
        foreach (array_merge(...$pages) as $line) {
            $size = $line->fontSizePx;
            $color = $line->color;
            foreach (str_split($line->text) as $index => $character) {
                $size = $line->sizeChanges[$index] ?? $size;
                $color = $line->colorChanges[$index] ?? $color;
                $text .= $character;
                $styles[] = [$size, $color];
            }
        }
        $plain = [16, '000000'];
        $tall = [20, 'ff0000'];
        self::assertSame(str_repeat('ABCDEF', 200), $text);
        self::assertSame(array_merge(...array_fill(0, 200, [$plain, $plain, $tall, $tall, $plain, $plain])), $styles);
    }

    public function testTheLeaderStaysWithItsLabelWhenATallLineIsRewrapped(): void
    {
        $css = self::TALL.'@page {width:120px} @page:right {width:60px} p::after {content:leader(dotted) "1"}';
        $pages = $this->pages('A<br>B<br>C<p><span>Q</span></p>', $css, self::TWO_LINES);
        self::assertSame([[['C', 0, 14]], [['Q....1', 0, 20]]], $this->lines(array_slice($pages, 1)));
        self::assertSame([1 => '000000'], $pages[2][0]->colorChanges);
    }

    public function testAnInlineHeightChangePreservesTheOriginalTextAndParagraphTag(): void
    {
        $body = '<p>ABCDEFGHIJ<span>K</span>LMNOPQRST</p>';
        $pages = $this->pages($body, self::TALL, self::TWO_LINES);
        $lines = array_merge(...$pages);
        self::assertSame('ABCDEFGHIJKLMNOPQRST', implode('', array_map(static fn ($line) => $line->sourceText(), $lines)));
        $pdf = Pdf::html('<style>'.self::TWO_LINES.self::TALL.'</style>'.$body);
        self::assertSame(1, substr_count($pdf->output(), '/S /P '));
    }

    public function testATallLineThatFitsExactlyStaysOnTheCurrentSheet(): void
    {
        $pages = $this->pages('A<br>B<br>C<br><span>D</span>EFGHIJKLMN', self::TALL.'@page {height:52px}', self::TWO_LINES);
        self::assertSame([['C', 0, 14], ['DEFG', 0, 40]], $this->lines($pages)[1]);
    }

    public function testLineHeightIncludesTheDisplayedHyphen(): void
    {
        $pages = $this->pages('A<br>B<br>C<br>AB<span>&shy;</span>CDEFGHIJ', self::TALL.'@page:right {width:30px}',
            self::TWO_LINES);
        self::assertSame([['AB-', 0, 20]], $this->lines($pages)[2]);
        self::assertSame('AB', $pages[2][0]->sourceText());
        self::assertSame([2 => 'ff0000'], $pages[2][0]->colorChanges);
        self::assertSame([['CDEF', 0, 14], ['GHIJ', 0, 34]], $this->lines($pages)[3]);
    }

    public function testOffsetsForRepeatedStyleChangesStayTheSameAcrossSheets(): void
    {
        $html = str_repeat('AB<span style="font-family:Times">CD</span>EF', 200);
        $pages = $this->pages($html, '', self::PAGES);
        $text = '';
        $fonts = [];
        foreach (array_merge(...$pages) as $line) {
            $font = $line->font;
            foreach (str_split($line->text) as $index => $character) {
                $font = $line->fontChanges[$index] ?? $font;
                $text .= $character;
                $fonts[] = $font;
            }
        }
        self::assertSame(str_repeat('ABCDEF', 200), $text);
        self::assertSame(array_merge(...array_fill(0, 200, [
            Font::Courier, Font::Courier, Font::TimesRoman, Font::TimesRoman, Font::Courier, Font::Courier,
        ])), $fonts);
    }

    #[TestWith(['auto'])]
    #[TestWith(['stable'])]
    #[TestWith(['balance'])]
    #[TestWith(['pretty'])]
    #[TestWith(['avoid-short-last-line'])]
    public function testLineBreaksAtAlternatingWidthsMatchThoseCalculatedSeparatelyForEachWrappingStyle(string $style): void
    {
        $text = 'one two three four five six seven eight nine ten';
        $css = '@page {size:96px 20px;margin:0} @page:right {width:60px} p {text-wrap-style:'.$style.'}';
        $pages = $this->pages('<p>'.$text.'</p>', '', $css);
        $breaker = new LineBreaker(Font::Courier, 16);
        foreach ($pages as $index => [$line]) {
            $width = $index % 2 === 0 ? 60 : 96;
            [$expected, $space] = $breaker->wrap($text, $width, false, wrapStyle: $style)->current();
            self::assertSame([$expected, $space], [$line->text, $line->spaceAfter]);
            $text = substr($text, strlen($expected) + ($space ? 1 : 0));
        }
        self::assertSame('', $text);
    }

    public function testHangingIndentsAreCalculatedFromTheContentWidthOfEachSheet(): void
    {
        $pages = $this->pages('<p>ABCDEFGH</p>', 'p {text-indent:50% hanging}', self::PAGES);
        self::assertSame([
            [['AB', 0, 14]], [['CD', 20, 14]], [['E', 10, 14]], [['FG', 20, 14]], [['H', 10, 14]],
        ], $this->lines($pages));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[TestWith(['', 'AB'])]
    #[TestWith(['body {page:Report;break-before:left}', 'ABCD'])]
    #[TestWith(['body {page:Report;break-before:right}', 'AB'])]
    public function testThePageLimitIsTheSameForEitherStartingSide(string $rules, string $last): void
    {
        $html = '<style>'.self::PAGES.$rules.'</style>'.str_repeat('ABCDEF', 4095).$last;
        self::assertCount(8191, Pdf::html($html)->papers);

        $this->expectException(PageLimitExceeded::class);
        Pdf::html($html.'X');
    }
}
