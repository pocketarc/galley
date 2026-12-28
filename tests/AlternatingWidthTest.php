<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Layout\LineBreaker;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\PageLimitExceeded;
use PocketArc\Galley\Pdf;

final class AlternatingWidthTest extends PaginationTestCase
{
    private const string PAGES = '@page {size:40px 20px;margin:0} @page:right {width:20px}';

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
    #[TestWith(['body {break-before:left} p {break-before:page}', 'ABCDEFGHIJKL<p>Z</p>'])]
    #[TestWith(['body {page:Report} p {break-after:right}', '<p>ABCDEFGHIJKL</p>Z'])]
    public function testGalleyRejectsSectionChangesOnceRewrappingStarts(string $rules, string $body): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('automatic page break');
        Pdf::html('<style>'.self::PAGES.$rules.'</style>'.$body);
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

    public function testGalleyRejectsAnAutomaticWidthChangeAfterAForcedBreak(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('automatic page break');
        Pdf::html('<style>'.self::PAGES.'body {page:Report} p {break-before:page}</style>AB<p>ABCDEFGHIJKL</p>');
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

    public function testGalleyCannotMoveTheLastLineOfAFlowRootToFitAnEnclosedBottomMargin(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('automatic page break');
        $css = '@page {height:40px} section {display:flow-root} p {margin-bottom:1px}';
        $this->pages('ABCDEFGHIJKL<section><p>ABCD</p></section>', $css, self::PAGES);
    }

    public function testMarginsAloneCannotOccupyARowInAnEmptyFlowRoot(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('automatic page break');
        $css = '@page {height:40px} section {display:flow-root} p {margin-bottom:1px}';
        $this->pages('ABCDEFGHIJKL<section><p></p></section>', $css, self::PAGES);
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

    #[TestWith(['widows:2'])]
    #[TestWith(['orphans:2'])]
    #[TestWith(['break-inside:avoid'])]
    #[TestWith(['break-after:avoid'])]
    #[TestWith(['min-height:10px'])]
    #[TestWith(['border-top:1px solid'])]
    #[TestWith(['padding-bottom:1px'])]
    public function testGalleyRejectsLaterWidthChangesForRowsThatRequireBreakPlanning(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('automatic page break');
        Pdf::html('<style>'.self::PAGES.'@page {height:40px} p {'.$rule.'}</style><p>ABCDEFGHIJKLMNOPQRSTUVWXYZ</p>');
    }

    public function testGalleyUsesTheRegularBreakPlannerWhenInlineHeightVariesWithinARun(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('automatic page break');
        Pdf::html('<style>'.self::PAGES.'@page {height:40px} span {font-size:20px}</style>'
            .'<p>ABCD<span>EFGH</span>IJKLMNOPQRSTUVWXYZ</p>');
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
