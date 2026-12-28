<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\PageLimitExceeded;
use PocketArc\Galley\Pdf;

final class NthPageSizeTest extends PaginationTestCase
{
    private const string PAGES = '@page {size:40px 20px; margin:0}';
    private const string NARROW = self::PAGES.'@page:nth(4) {width:20px}';
    private const string TALL = self::PAGES.'@page:nth(4) {height:40px}';
    private const string TEXT = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    private const array BREAKS = ['ABCD', 'EFGH', 'IJKL', 'MN', 'OPQR', 'STUV', 'WXYZ'];
    private const string SIZE_ERROR = 'A :nth() rule changes the printable width or height';

    public function testOnlyTheFourthSheetIsNarrower(): void
    {
        $this->assertPdfPages(self::NARROW, self::TEXT, self::BREAKS);
        $pdf = Pdf::html('<style>'.self::NARROW.'</style>'.self::TEXT);
        self::assertSame([40, 40, 40, 20, 40, 40, 40], array_column($pdf->papers, 'printableWidthPx'));
    }

    public function testAnExtraLineFitsAfterAHeightChange(): void
    {
        $this->assertPdfPages(self::TALL, self::TEXT, ['ABCD', 'EFGH', 'IJKL', 'MNOPQRST', 'UVWX', 'YZ']);
    }

    public function testOnlyOneLineFitsAfterAHeightChange(): void
    {
        $rules = self::PAGES.'@page {height:40px} @page:nth(4) {height:20px}';
        $pages = $this->pages(self::TEXT.'ABCDEFGH', '', $rules);
        self::assertSame([2, 2, 2, 1, 2], array_map('count', $pages));
        self::assertSame([['YZAB', 0, 14]], $this->lines($pages)[3]);
    }

    public function testWidthAndHeightCanChangeOnSuccessiveSheets(): void
    {
        $rules = self::NARROW.'@page:nth(5) {height:40px}';
        $this->assertPdfPages($rules, self::TEXT, ['ABCD', 'EFGH', 'IJKL', 'MN', 'OPQRSTUV', 'WXYZ']);
    }

    #[TestWith([2, ['ABCD', 'EF', 'GHIJ', 'KLMN', 'OPQR', 'STUV', 'WXYZ']])]
    #[TestWith([3, ['ABCD', 'EFGH', 'IJ', 'KLMN', 'OPQR', 'STUV', 'WXYZ']])]
    public function testASizeChangeOnSheetTwoOrThreeDoesNotRepeat(int $position, array $expected): void
    {
        $this->assertPdfPages(self::PAGES.'@page:nth('.$position.') {width:20px}', self::TEXT, $expected);
    }

    public function testEveryThirdSheetCanHaveItsOwnSize(): void
    {
        $rules = self::PAGES.'@page:nth(3n+1) {size:20px 40px}';
        $pages = $this->pages(self::TEXT, '', $rules);
        self::assertSame([2, 1, 1, 2, 1, 1, 1], array_map('count', $pages));
        self::assertSame([['MN', 0, 14], ['OP', 0, 34]], $this->lines($pages)[3]);
    }

    public function testTextResumesAtTheCorrectLetterAfterASizeChangeWithADifferentCoverWidth(): void
    {
        $rules = self::PAGES.'@page:first {width:20px} @page:nth(6) {width:60px}';
        $this->assertPdfPages($rules, '<p>'.self::TEXT.'</p>', ['AB', 'CDEF', 'GHIJ', 'KLMN', 'OPQR', 'STUVWX', 'YZ']);
        $rules = self::PAGES.'@page:first {size:20px 40px} @page:nth(2) {height:60px}'
            .'@page:nth(3) {height:40px} @page:nth(4) {width:20px}';
        $this->assertPdfPages($rules, self::TEXT, ['ABCD', 'EFGHIJKLMNOP', 'QRSTUVWX', 'YZ']);
    }

    public function testSheetPositionsStayTheSameWithANamedPageAndALeftStart(): void
    {
        $rules = self::PAGES.'@page:nth(4):right {width:20px} body {page:Report; break-before:left}';
        $this->assertPdfPages($rules, self::TEXT, self::BREAKS);
    }

    public function testBlockPaddingIsRecalculatedOnANarrowerSheet(): void
    {
        $css = '@page {height:40px} div {height:10px; padding-block:25%; background:red}';
        $pages = $this->pages('A<br>B<br>C<br>D<br>E<br>F<div></div>GHIJKLMN', $css, self::NARROW);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 20, 20), $pages[3][0]);
        self::assertSame([[['GH', 0, 34]], [['IJKL', 0, 14], ['MN', 0, 34]]], $this->lines(array_slice($pages, 3)));
    }

    public function testTheFourthSheetCanHaveDifferentPageMargins(): void
    {
        $rules = self::PAGES.'@page:nth(4) {margin-left:20px}';
        $lines = $this->lines($this->pages(self::TEXT, '', $rules));
        self::assertSame([['MN', 20, 14]], $lines[3]);
        self::assertSame([['OPQR', 0, 14]], $lines[4]);
    }

    public function testAnUnusedSheetCanBeTooSmallForOneLine(): void
    {
        $this->assertPdfPages(self::NARROW.'@page:nth(5) {height:4px}', 'ABCDEFGHIJKLMN', array_slice(self::BREAKS, 0, 4));
    }

    #[TestWith([4])]
    #[TestWith([5])]
    public function testAUsedSheetMustBeWideEnoughForOneCharacter(int $position): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at least one character wide');
        Pdf::html('<style>'.self::NARROW.'@page:nth('.$position.') {width:4px}</style>ABCDEFGHIJKLMNOP');
    }

    public function testChangingThePageCounterDoesNotChangeSheetPositions(): void
    {
        $rules = self::NARROW.'@page {size:40px 40px; margin:0 0 20px; @bottom-center {content:counter(page)}}'
            .'@page:nth(3) {counter-set:page 7}';
        $this->assertPdfPages($rules, self::TEXT, ['ABCD1', 'EFGH2', 'IJKL7', 'MN8', 'OPQR9', 'STUV10', 'WXYZ11']);
    }

    public function testAPageReferenceUsesTheNewPageBreaks(): void
    {
        $rules = self::NARROW.'nav::before {content:target-counter("#t",page)}';
        $this->assertPdfPages($rules, '<nav></nav>ABCDEFGHIJK<p id=t>Z</p>', ['6', 'ABCD', 'EFGH', 'IJ', 'K', 'Z']);
    }

    public function testLinesStayOnTheCoverWhenTheFourthSheetHasATallLine(): void
    {
        $rules = self::PAGES.'@page:first {size:60px 120px} @page:nth(2) {size:80px 80px}'
            .'@page:nth(3) {size:80px 40px} @page:nth(4) {size:80px 200px}'
            .'p {line-height:40px} div {line-height:80px}';
        $body = '<p>A<br>B<br>C</p>D<br>E<br>F<br>G<p>H</p><div>I<br>J</div><p>K</p>';
        $this->assertPdfPages($rules, $body, ['ABC', 'DEFG', 'H', 'IJK']);
    }

    public function testBreakAvoidanceStillAppliesWhenTheFourthSheetIsUnused(): void
    {
        $rules = self::NARROW.'@page {height:40px} p {break-inside:avoid}';
        $this->assertPdfPages($rules, 'A<p>B<br>C</p>D', ['A', 'BC', 'D']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheLastAllowedSheetCanHaveADifferentPrintableWidth(): void
    {
        $rules = self::PAGES.'@page {width:10px} @page:nth(8191) {width:20px}';
        $this->assertPdfPages($rules, str_repeat('A', 8190).'MN', [...array_fill(0, 8190, 'A'), 'MN']);
    }

    public function testAPageVariableCanAffectOnlyTheFourthSheet(): void
    {
        $rules = self::PAGES.'@page {--w:40px; width:var(--w)} @page:nth(4) {--w:20px}';
        $this->assertPdfPages($rules, self::TEXT, self::BREAKS);
    }

    public function testThePageLimitAppliesWhenSheetSizesChange(): void
    {
        $rules = self::PAGES.'@page {width:10px} @page:nth(4) {width:20px}';
        $this->expectException(PageLimitExceeded::class);
        Pdf::html('<style>'.$rules.'</style>'.str_repeat('A', 8193));
    }

    #[TestWith(['break-inside:avoid'])]
    #[TestWith(['break-before:avoid'])]
    #[TestWith(['break-after:avoid'])]
    #[TestWith(['orphans:2'])]
    #[TestWith(['widows:2'])]
    #[TestWith(['height:20px'])]
    #[TestWith(['min-height:20px'])]
    public function testTheBreakPlannerRejectsSizesThatDoNotRepeatBySide(string $style): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(self::SIZE_ERROR);
        Pdf::html('<style>'.self::TALL.'p {'.$style.'}</style><p>A</p>'.self::TEXT);
    }

    public function testSizesMustRepeatBySideAfterAnEarlierForcedBreak(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(self::SIZE_ERROR);
        Pdf::html('<style>'.self::NARROW.'p {break-before:page}</style>A<p>'.self::TEXT.'</p>');
    }

    public function testGalleyRejectsAPageNameChangeAfterASizeChange(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(self::SIZE_ERROR);
        Pdf::html('<style>'.self::NARROW.'p {page:Notes}</style>'.self::TEXT.'<p>Z</p>');
    }

    public function testTheBreakPlannerAcceptsSizesThatRepeatBySide(): void
    {
        $rules = self::PAGES.'@page:nth(even) {height:40px} p {break-inside:avoid}';
        $this->assertPdfPages($rules, '<p>'.self::TEXT.'</p>', ['ABCD', 'EFGHIJKL', 'MNOP', 'QRSTUVWX', 'YZ']);
    }

    public function testTheFirstSizeChangeCanOccurLateInAParagraph(): void
    {
        $rules = self::PAGES.'@page:nth(501) {width:20px}';
        $pages = $this->pages(str_repeat('ABCD', 500).'MNOPQR', '', $rules);
        self::assertCount(502, $pages);
        self::assertSame([[['MN', 0, 14]], [['OPQR', 0, 14]]], $this->lines(array_slice($pages, -2)));
    }

    public function testMarginsAtTheStartOfTheDocumentTakeUpSpace(): void
    {
        $rules = self::NARROW.'@page {height:40px} p {margin-top:10px}';
        $this->assertPdfPages($rules, '<p>'.self::TEXT.'</p>', ['ABCD', 'EFGHIJKL', 'MNOPQRST', 'UVWX', 'YZ']);
    }

    public function testLineHeightCanChangeOnANarrowerSheet(): void
    {
        $rules = self::NARROW.'@page {height:40px} span {line-height:32px}';
        $pages = $this->pages('A<br>B<br>C<br>D<br>E<br>F<br>GH<span>I</span>JKLMN', '', $rules);
        self::assertSame([[['GH', 0, 14]], [['IJKL', 0, 20]], [['MN', 0, 14]]], $this->lines(array_slice($pages, 3)));
    }
}
