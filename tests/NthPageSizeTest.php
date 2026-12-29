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
    private const string SHORT = self::PAGES.'@page {height:60px} @page:nth(4) {height:40px}';
    private const string THREE = 'A<br>B<br>C';
    private const string FIVE = self::THREE.'<br>D<br>E';
    private const string HEADING = 'A<br>H<br>B<br>C<br>D<div>X</div>';
    private const string FOURTH = self::PAGES.'@page {height:40px} @page:left {height:60px} @page:nth(4) {height:80px}';
    private const string FIFTH = self::PAGES.'@page {height:40px} @page:nth(4) {height:60px}'
        .'@page:nth(5) {height:20px} div {height:40px}';
    private const string PAIR = '<p>X<br>Y</p><div>Z</div>';
    private const string EIGHT = self::THREE.'<br>D<br>E<br>F<br>G<br>H';
    private const string EDGE = self::NARROW.'@page:nth(4) {height:40px} @page:nth(3) {height:22px}'
        .'section {break-inside:avoid; border-bottom:2px solid red}';
    private const string EMPTY = 'A<br>B<section>C<div></div></section>';
    private const string GAIN = 'div {break-before:page; padding-top:calc(10px - 25%); background:lime}';
    private const string LOSE = 'div {break-before:page; padding-top:calc(25% - 5px); background:lime}';
    private const string TEXT = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    private const array BREAKS = ['ABCD', 'EFGH', 'IJKL', 'MN', 'OPQR', 'STUV', 'WXYZ'];
    private const string NO_FIT = 'does not fit in the printable area';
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
    public function testTheFourthSheetCanHaveADifferentHeightWithBreakRestrictions(string $style): void
    {
        $this->assertPdfPages(self::TALL.'p {'.$style.'}', '<p>A</p>'.self::TEXT,
            ['A', 'ABCD', 'EFGH', 'IJKLMNOP', 'QRST', 'UVWX', 'YZ']);
    }

    #[TestWith(['break-inside:avoid'])]
    #[TestWith(['break-before:avoid'])]
    #[TestWith(['break-after:avoid'])]
    #[TestWith(['orphans:2'])]
    #[TestWith(['widows:2'])]
    #[TestWith(['height:20px'])]
    #[TestWith(['min-height:20px'])]
    public function testWidthMustStayConstantAtAutomaticBreaksWithBreakRestrictions(string $style): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(self::SIZE_ERROR);
        Pdf::html('<style>'.self::NARROW.'p {'.$style.'}</style><p>A</p>'.self::TEXT);
    }

    public function testGalleyMovesBothLinesToTheShorterFourthSheetWithAvoid(): void
    {
        $this->assertPdfPages(self::SHORT.'p {break-inside:avoid}', self::EIGHT.'<p>X<br>Y</p>',
            ['ABC', 'DEF', 'GH', 'XY']);
    }

    public function testGalleyMovesTheLastTwoLinesTogetherToTheFourthSheetForWidows(): void
    {
        $this->assertPdfPages(self::SHORT.'p {widows:2}', self::THREE.'<br>D<br>E<br>F<br>G<p>X<br>Y<br>Z</p>',
            ['ABC', 'DEF', 'GX', 'YZ']);
    }

    public function testGalleyMovesTheFirstTwoLinesTogetherToTheFourthSheetForOrphans(): void
    {
        $this->assertPdfPages(self::SHORT.'p {orphans:2}', self::EIGHT.'<p>X<br>Y<br>Z</p>',
            ['ABC', 'DEF', 'GH', 'XY', 'Z']);
    }

    #[TestWith(['div {break-after:avoid}'])]
    #[TestWith(['p {break-before:avoid}'])]
    public function testAdjacentBlocksStayTogetherWhenTheFourthSheetIsShorter(string $rule): void
    {
        $this->assertPdfPages(self::SHORT.$rule, self::EIGHT.'<div>I</div><p>X</p>',
            ['ABC', 'DEF', 'GH', 'IX']);
    }

    public function testTwoLinesCannotFitOnAFourthSheetWithRoomForOne(): void
    {
        $css = self::PAGES.'@page {height:40px} @page:nth(4) {height:20px} p {break-inside:avoid}';
        $this->assertPdfPages($css, self::THREE.'<br>D<br>E<p>X<br>Y</p>', ['AB', 'CD', 'EX', 'Y']);
    }

    #[TestWith(['break-inside:avoid'])]
    #[TestWith(['widows:2'])]
    #[TestWith(['orphans:2'])]
    public function testAFixedHeightBlockFitsOnTheFourthSheetAfterALaterBreak(string $style): void
    {
        $this->assertPdfPages(self::FIFTH.'p {'.$style.'}', self::FIVE.self::PAIR, ['AB', 'CD', 'EX', 'YZ']);
    }

    #[TestWith(['p {break-before:avoid}'])]
    #[TestWith(['section {break-after:avoid}'])]
    public function testGalleyCanSeparateAdjacentBlocksToMakeRoomForATallerBlock(string $rule): void
    {
        $body = self::FIVE.'<section>X</section><p>Y</p><div>Z</div>';
        $this->assertPdfPages(self::FIFTH.$rule, $body, ['AB', 'CD', 'EX', 'YZ']);
    }

    public function testGalleyKeepsThePreferredBreakWhenTheBlockFitsOnTheNextSheet(): void
    {
        $css = self::FIFTH.'@page:nth(5) {height:40px} p {break-inside:avoid}';
        $this->assertPdfPages($css, self::FIVE.self::PAIR, ['AB', 'CD', 'E', 'XY', 'Z']);
    }

    public function testOtherParagraphsStayTogetherWhenOneMustSplit(): void
    {
        $body = 'A<p>B<br>C</p>E'.self::PAIR.'W<br>A<p>B<br>C</p>';
        $this->assertPdfPages(self::FIFTH.'p {break-inside:avoid}', $body, ['A', 'BC', 'EX', 'YZ', 'W', 'A', 'BC']);
    }

    public function testGalleyCanAdjustMultipleBreaksInOneDocument(): void
    {
        $css = self::FIFTH.'@page:nth(8) {height:60px} @page:nth(9) {height:20px} p {break-inside:avoid}';
        $body = self::FIVE.self::PAIR.'A<br>B<br>C<br>E'.self::PAIR;
        $this->assertPdfPages($css, $body, ['AB', 'CD', 'EX', 'YZ', 'A', 'BC', 'EX', 'YZ']);
    }

    public function testSheetWidthCanChangeAtAForcedBreakAfterAnAdjustedBreak(): void
    {
        $css = self::FIFTH.'p {break-inside:avoid} @page Notes {width:20px} section {page:Notes}';
        $body = self::FIVE.self::PAIR.'<section>ABCD</section>';
        $this->assertPdfPages($css, $body, ['AB', 'CD', 'EX', 'YZ', 'AB', 'CD']);
    }

    public function testGalleyCannotMoveRowsBackAcrossAForcedBreak(): void
    {
        $css = self::FIFTH.'p {break-before:page}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(self::NO_FIT);
        Pdf::html('<style>'.$css.'</style>'.self::FIVE.self::PAIR);
    }

    public function testMovingOneLineBackStillLeavesTooLittleRoomForTheBlock(): void
    {
        $css = self::FIFTH.'p {break-inside:avoid} div {height:60px}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(self::NO_FIT);
        Pdf::html('<style>'.$css.'</style>'.self::FIVE.self::PAIR);
    }

    public function testGalleyRelaxesTheLineCountBeforeSplittingAnAdjacentPair(): void
    {
        $css = self::FIFTH.'@page:nth(3) {height:60px} @page:nth(4) {height:80px}'
            .'p {orphans:2} section {break-before:avoid}';
        $body = self::FIVE.'<p>X<br>Y</p><section>W</section><div>Z</div>';
        $this->assertPdfPages($css, $body, ['AB', 'CD', 'EX', 'YWZ']);
    }

    #[TestWith(['height'])]
    #[TestWith(['min-height'])]
    public function testTheBlockMustFitOnTheTallerFourthSheet(string $property): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(self::NO_FIT);
        Pdf::html('<style>'.self::TALL.'p {'.$property.':60px}</style>'.self::THREE.'<p>X</p>');
    }

    #[TestWith([''])]
    #[TestWith(['break-inside:avoid'])]
    public function testBothLinesMustFitWithinTheFixedHeightOnTheTallerSheet(string $style): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("The content exceeds the block's fixed height.");
        Pdf::html('<style>'.self::TALL.'p {height:20px;'.$style.'}</style>'.self::THREE.'<p>X<br>Y</p>');
    }

    public function testGalleyReportsTheBlockWidthErrorWhenTheSheetHeightChanges(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The block must fit within the available width');
        Pdf::html('<style>'.self::TALL.'p {break-inside:avoid; width:50px}</style>'.self::THREE.'<p>X</p>');
    }

    #[TestWith(['height'])]
    #[TestWith(['min-height'])]
    public function testTheNextBlockIsTooTallForTheFifthSheet(string $property): void
    {
        $css = self::TALL.'p {break-inside:avoid} div {'.$property.':40px}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(self::NO_FIT);
        Pdf::html('<style>'.$css.'</style>'.self::THREE.'<p>X</p><div>Z</div>');
    }

    public function testTheRegularPlannerCanFitATallBlockWhenTheResizedSheetIsUnused(): void
    {
        $css = self::PAGES.'@page {height:40px} @page:left {height:60px} @page:nth(8) {height:100px}'
            .'div {height:60px}';
        $this->assertPdfPages($css, 'A<br>H<br>B<br>C<br>D<div>X</div>', ['A', 'HBC', 'D', 'X']);
    }

    public function testTheBlockIsTooWideForTheSheetAfterAForcedPageBreak(): void
    {
        $css = self::NARROW.'p {break-before:page; break-inside:avoid; width:40px}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The block must fit within the available width');
        Pdf::html('<style>'.$css.'</style>'.self::THREE.'<p>X</p>');
    }

    #[TestWith(['height'])]
    #[TestWith(['min-height'])]
    public function testATallBlockFitsOnTheFourthSheetAfterAnEarlierBreak(string $property): void
    {
        $css = self::FOURTH.'div {'.$property.':60px}';
        $this->assertPdfPages($css, self::HEADING, ['A', 'HBC', 'D', 'X']);
    }

    #[TestWith(['height'])]
    #[TestWith(['min-height'])]
    public function testATallBlockStartsOnTheSixthSheetAfterAnEarlierBreak(string $property): void
    {
        $css = self::PAGES.'@page {height:40px} @page:nth(4) {height:60px} @page:nth(6) {height:80px}'
            .'div {'.$property.':60px}';
        $this->assertPdfPages($css, self::EIGHT.'<br>I<div>X</div>', ['AB', 'CD', 'E', 'FGH', 'I', 'X']);
    }

    public function testTheHeadingStaysWithTheNextLineAfterAnEarlierBreak(): void
    {
        $css = self::FOURTH.'div {height:60px} p {break-after:avoid}';
        $this->assertPdfPages($css, 'A<p>H</p>B<br>C<br>D<div>X</div>', ['A', 'HBC', 'D', 'X']);
    }

    public function testGalleyCannotSkipAShortSheetToReachATallerFourthSheet(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(self::NO_FIT);
        Pdf::html('<style>'.self::FOURTH.'div {height:60px}</style>A<br>H<br>B<br>C<div>X</div>');
    }

    public function testGalleyCannotSplitAFixedHeightBlockToFillAShortSheet(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(self::NO_FIT);
        Pdf::html('<style>'.self::FOURTH.'div, p {height:60px}</style>A<br>H<p>B<br>C<br>D</p><div>X</div>');
    }

    public function testGalleyCannotMoveATallBlockAcrossAForcedBreak(): void
    {
        $css = self::FOURTH.'div {height:60px} p {break-before:page}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(self::NO_FIT);
        Pdf::html('<style>'.$css.'</style>A<br>H<p>B<br>C<br>D</p><div>X</div>');
    }

    public function testMultipleRowsOverflowOntoAShortSheetAfterAnEarlierBreak(): void
    {
        $css = self::FOURTH.'div {height:60px} p {break-before:avoid}';
        $this->assertPdfPages($css, 'A<br>H<br>B<br>C<p>D</p><div>X</div>', ['A', 'HB', 'CD', 'X']);
    }

    public function testAShortSheetCanHaveItsOwnMarginsAfterAnEarlierBreak(): void
    {
        $css = self::FOURTH.'@page:nth(3) {margin-top:20px} div {height:60px}';
        $pages = $this->pages(self::HEADING, '', $css);
        self::assertSame([['D', 0, 34]], $this->lines($pages)[2]);
        self::assertSame([['X', 0, 14]], $this->lines($pages)[3]);
    }

    public function testGalleyMovesAFixedHeightBlockToTheFourthSheet(): void
    {
        $this->assertPdfPages(self::SHORT.'p {height:40px}', self::EIGHT.'<p>X<br>Y</p>',
            ['ABC', 'DEF', 'GH', 'XY']);
    }

    public function testGalleyReservesTheMinimumBlockHeightOnTheFourthSheet(): void
    {
        $css = 'p {min-height:40px; background:lime}';
        $pages = $this->pages(self::THREE.'<p>X</p>Z', $css, self::TALL);
        self::assertEquals(new Rectangle('00ff00', 0, 0, 40, 40), $pages[3][0]);
        self::assertSame([[['X', 0, 14]], [['Z', 0, 14]]], $this->lines(array_slice($pages, 3)));
    }

    public function testTheFourthSheetCanHaveADifferentHeightInANamedSection(): void
    {
        $css = self::TALL.'@page Notes {width:20px} p {page:Notes; widows:2}';
        $this->assertPdfPages($css, 'A<p>ABCDEFGHIJKL</p>Z', ['A', 'AB', 'CD', 'EFGH', 'IJ', 'KL', 'Z']);
    }

    public function testABlankSheetCountsTowardThePositionOfTheTallerSheet(): void
    {
        $css = self::TALL.'p {page:Notes; break-before:right; widows:2}';
        $this->assertPdfPages($css, 'A<p>ABCDEFGHIJKL</p>Z', ['A', '', 'ABCD', 'EFGHIJKL', 'Z']);
    }

    public function testSheetHeightCanVaryByPositionAtAForcedBreak(): void
    {
        $css = self::TALL.'p {break-before:page; break-inside:avoid}';
        $this->assertPdfPages($css, self::THREE.'<p>X<br>Y</p>', ['A', 'B', 'C', 'XY']);
    }

    public function testGalleyMustRewrapTextWhenThePrintableWidthChangesAtAnAutomaticPageBreakAfterAHeightChange(): void
    {
        $css = self::SHORT.'@page:nth(5) {width:20px} p {orphans:2}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(self::SIZE_ERROR);
        Pdf::html('<style>'.$css.'</style>'.self::EIGHT.'<p>X<br>Y<br>Z</p>');
    }

    public function testThePageReferenceAccountsForTheBreakBeforeATallerSheet(): void
    {
        $css = self::TALL.'p {break-inside:avoid} nav::before {content:target-counter("#t",page)}';
        $this->assertPdfPages($css, '<nav></nav>B<br>C<p id=t>X<br>Y</p>', ['4', 'B', 'C', 'XY']);
    }

    public function testThePageLimitAppliesWithBreakRestrictions(): void
    {
        $css = self::TALL.'@page {width:10px} p {widows:2}';
        $this->expectException(PageLimitExceeded::class);
        Pdf::html('<style>'.$css.'</style><p>'.str_repeat('A', 8193).'</p>');
    }

    public function testAnEmptyChildCanOccupyItsOwnRowAtTheNewSheetWidthAfterAForcedBreak(): void
    {
        $pages = $this->pages(self::EMPTY.'DE', self::GAIN, self::EDGE);
        self::assertEquals(new Rectangle('ff0000', 0, 5, 20, 2), $pages[3][0]);
        self::assertEquals(new Rectangle('00ff00', 0, 0, 20, 5), $pages[3][1]);
        self::assertSame([['DE', 0, 21]], $this->lines($pages)[3]);
    }

    public function testAnEmptyChildCanTakeUpNoSpaceAtTheNewSheetWidthAfterAForcedBreak(): void
    {
        $pages = $this->pages(self::EMPTY.'DE', self::LOSE, self::EDGE);
        self::assertEquals(new Rectangle('ff0000', 0, 20, 40, 2), $pages[2][0]);
        self::assertSame([['DE', 0, 14]], $this->lines($pages)[3]);
    }

    public function testTheNextSheetWidthCanAffectTheInnerMarginOfAnEmptyFlowRoot(): void
    {
        $css = 'div {display:flow-root; break-before:page; background:lime} p {margin-top:calc(10px - 25%)}';
        $pages = $this->pages('A<br>B<section>C<div><p></p></div></section>DE', $css, self::EDGE);
        self::assertEquals(new Rectangle('ff0000', 0, 5, 20, 2), $pages[3][0]);
        self::assertEquals(new Rectangle('00ff00', 0, 0, 20, 5), $pages[3][1]);
        self::assertSame([['DE', 0, 21]], $this->lines($pages)[3]);
    }

    public function testANamedSectionStartsAtTheWidthOfTheSheetAfterAnInsertedBlankSheet(): void
    {
        $css = self::GAIN.'@page:nth(2) {height:22px} div {break-before:left; page:Notes}';
        $pages = $this->pages('A<section>B<div></div></section>DE', $css, self::EDGE);
        self::assertSame([], $pages[2]);
        self::assertEquals([new Rectangle('ff0000', 0, 5, 20, 2), new Rectangle('00ff00', 0, 0, 20, 5)], $pages[3]);
        self::assertSame([['DE', 0, 14]], $this->lines($pages)[4]);
    }

    public function testTheNextSheetWidthCanAffectTheHeightOfAnEmptyChildAtTheEndOfTheDocument(): void
    {
        $this->assertPdfPages(self::EDGE.self::GAIN, self::EMPTY, ['A', 'B', 'C', '']);
        $this->assertPdfPages(self::EDGE.self::LOSE, self::EMPTY, ['A', 'B', 'C']);
    }

    public function testAForcedBreakCanPrecedeANarrowerFourthSheet(): void
    {
        $this->assertPdfPages(self::NARROW.'p {break-before:page}', 'A<p>'.self::TEXT.'</p>',
            ['A', 'ABCD', 'EFGH', 'IJ', 'KLMN', 'OPQR', 'STUV', 'WXYZ']);
    }

    public function testAForcedBreakCanFollowANarrowerFourthSheet(): void
    {
        $this->assertPdfPages(self::NARROW.'div {break-after:page}', '<div>ABCDEFGHIJKLMN</div>Z',
            ['ABCD', 'EFGH', 'IJKL', 'MN', 'Z']);
    }

    public function testContentAfterAForcedBreakStartsOnTheResizedSheet(): void
    {
        $this->assertPdfPages(self::NARROW.'p {break-before:page}', self::THREE.'<p>DEFGHI</p>',
            ['A', 'B', 'C', 'DE', 'FGHI']);
    }

    public function testABlankSheetAfterARightBreakCountsTowardThePositionOfTheNarrowerSheet(): void
    {
        $this->assertPdfPages(self::NARROW.'p {break-before:right}', 'A<p>ABCDEFGHIJ</p>',
            ['A', '', 'ABCD', 'EF', 'GHIJ']);
    }

    public function testABlankSheetAfterALeftBreakCountsWhenTheFirstSheetIsOnTheLeft(): void
    {
        $rules = self::NARROW.'body {break-before:left} p {break-before:left}';
        $this->assertPdfPages($rules, 'A<p>ABCDEFGHIJ</p>', ['A', '', 'ABCD', 'EF', 'GHIJ']);
    }

    public function testNoBlankSheetIsInsertedWhenTheNextSheetIsOnTheRequestedSide(): void
    {
        $this->assertPdfPages(self::NARROW.'p {break-before:left}', 'A<p>ABCDEFGHIJ</p>', ['A', 'ABCD', 'EFGH', 'IJ']);
    }

    public function testTheFirstTopMarginAfterAForcedBreakCountsTowardTheSheetHeight(): void
    {
        $css = '@page:nth(4) {height:40px} p {break-before:page; margin-top:1px}';
        $pages = $this->pages(self::THREE.'<p>DEFGHI</p>', $css, self::NARROW);
        self::assertSame([[['DE', 0, 15]], [['FGHI', 0, 14]]], $this->lines(array_slice($pages, 3)));
    }

    public function testTheFirstTopMarginAfterAForcedBreakCanBeDiscarded(): void
    {
        $css = '@page:nth(4) {height:40px} p {break-before:page; margin-top:1px; margin-break:discard}';
        $pages = $this->pages(self::THREE.'<p>DEFGHI</p>', $css, self::NARROW);
        self::assertSame([[['DE', 0, 14], ['FG', 0, 34]], [['HI', 0, 14]]], $this->lines(array_slice($pages, 3)));
    }

    public function testTheFirstRowAfterAForcedBreakCanBeEmpty(): void
    {
        $css = 'div {height:20px; background:lime; break-before:page}';
        $pages = $this->pages(self::THREE.'<div></div>DE', $css, self::NARROW);
        self::assertEquals([new Rectangle('00ff00', 0, 0, 20, 20)], $pages[3]);
        self::assertSame([['DE', 0, 14]], $this->lines($pages)[4]);
    }

    public function testThePageNameAndFootersStayTheSameAfterAForcedBreak(): void
    {
        $rules = self::NARROW.'@page {size:40px 40px; margin:0 0 20px} @page Report {@bottom-center {content:counter(page)}}'
            .'body {page:Report} p {break-before:page}';
        $this->assertPdfPages($rules, self::THREE.'<p>DEFGHI</p>', ['A1', 'B2', 'C3', 'DE4', 'FGHI5']);
    }

    public function testRestartingThePageCounterAfterAForcedBreakDoesNotChangeSheetPositions(): void
    {
        $rules = self::NARROW.'@page {size:40px 40px; margin:0 0 20px; @bottom-center {content:counter(page)}}'
            .'@page:nth(4) {counter-set:page 1} p {break-before:page}';
        $this->assertPdfPages($rules, self::THREE.'<p>DEFGHI</p>', ['A1', 'B2', 'C3', 'DE1', 'FGHI2']);
    }

    public function testThePageNameCanChangeBeforeTheSheetSizeChanges(): void
    {
        $this->assertPdfPages(self::NARROW.'p {break-before:page; page:Notes}', 'A<p>'.self::TEXT.'</p>',
            ['A', 'ABCD', 'EFGH', 'IJ', 'KLMN', 'OPQR', 'STUV', 'WXYZ']);
    }

    public function testTextMustBeSplittableWhenTheSheetSizeChangesAfterAForcedBreak(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(self::SIZE_ERROR);
        Pdf::html('<style>'.self::NARROW.'p {break-before:page; orphans:2}</style>A<p>'.self::TEXT.'</p>');
    }

    public function testTheSheetAfterABlankSheetKeepsItsOwnWidth(): void
    {
        $rules = self::PAGES.'@page:blank {width:10px} @page:nth(5) {width:20px} p {break-before:right}';
        $body = 'A<p>ABCDEFGHIJKL</p>';
        $this->assertPdfPages($rules, $body, ['A', '', 'ABCD', 'EFGH', 'IJ', 'KL']);
        $pdf = Pdf::html('<style>'.$rules.'</style>'.$body);
        self::assertSame([40, 10, 40, 40, 20, 40], array_column($pdf->papers, 'printableWidthPx'));
    }

    public function testTheSheetAfterALaterBreakCanHaveADifferentHeight(): void
    {
        $rules = self::NARROW.'@page:nth(5) {height:40px} p {break-before:page}';
        $this->assertPdfPages($rules, 'ABCDEFGHIJKLMN<p>ABCDEFGH</p>', ['ABCD', 'EFGH', 'IJKL', 'MN', 'ABCDEFGH']);
    }

    public function testANestedBlockCanSpanSheetsOfDifferentWidthsAtAForcedBreak(): void
    {
        $css = 'p {break-before:page} section {background:yellow}';
        $pages = $this->pages('<section>'.self::THREE.'<p>DEFGHI</p></section>', $css, self::NARROW);
        self::assertEquals(new Rectangle('ffff00', 0, 0, 20, 20), $pages[3][0]);
        self::assertEquals(new Rectangle('ffff00', 0, 0, 40, 20), $pages[4][0]);
    }

    public function testAnEmptyBlockGainsPercentagePaddingAfterAForcedPageBreak(): void
    {
        $css = 'div {padding-top:calc(10px - 25%); background:lime; break-before:page}';
        $pages = $this->pages(self::THREE.'<div></div>DE', $css, self::NARROW);
        self::assertEquals([new Rectangle('00ff00', 0, 0, 20, 5)], $pages[3]);
        self::assertSame([['DE', 0, 14]], $this->lines($pages)[4]);
    }

    public function testAnEmptyBlockLosesPercentagePaddingAfterAForcedPageBreak(): void
    {
        $rules = self::NARROW.'div {padding-top:calc(25% - 5px); break-before:page}';
        $this->assertPdfPages($rules, self::THREE.'<div></div>DE', ['A', 'B', 'C', 'DE']);
    }

    public function testAnEmptyFlowRootLosesItsOnlyInnerMarginAfterAForcedPageBreak(): void
    {
        $rules = self::NARROW.'div {display:flow-root; break-before:page} p {margin-top:calc(25% - 5px)}';
        $this->assertPdfPages($rules, self::THREE.'<div><p></p></div>DE', ['A', 'B', 'C', 'DE']);
    }

    public function testPercentageMarginsUseTheNewSheetWidthAfterAForcedPageBreak(): void
    {
        $css = '@page:nth(4) {height:40px} p {break-before:page; margin-top:10%}';
        $pages = $this->pages(self::THREE.'<p>DEFGHI</p>', $css, self::NARROW);
        self::assertSame([[['DE', 0, 16]], [['FGHI', 0, 14]]], $this->lines(array_slice($pages, 3)));
    }

    public function testAForcedPageBreakBeforeTheLastBlockShiftsTheParentBorder(): void
    {
        $css = '@page:nth(3) {height:40px} section {border-bottom:2px solid red}'
            .'div {padding-top:calc(10px - 25%); background:lime; break-before:page}';
        $pages = $this->pages('A<br>B<section>C<br>D<div></div></section>DE', $css, self::NARROW);
        self::assertSame([['C', 0, 14], ['D', 0, 34]], $this->lines($pages)[2]);
        self::assertEquals([new Rectangle('ff0000', 0, 5, 20, 2), new Rectangle('00ff00', 0, 0, 20, 5)], $pages[3]);
    }

    public function testAnEmptyBlockAfterABlankSheetUsesItsOwnSheetWidthForPercentageLengths(): void
    {
        $css = 'div {padding-top:calc(10px - 25%); background:lime; break-before:left}';
        $pages = $this->pages('A<br>B<div></div>DE', $css, self::NARROW);
        self::assertSame([], $pages[2]);
        self::assertEquals([new Rectangle('00ff00', 0, 0, 20, 5)], $pages[3]);
    }

    public function testAnEmptyBlockGainsPaddingWithBreakAfterOnThePreviousBlock(): void
    {
        $css = 'p {break-after:page} div {padding-top:calc(10px - 25%); background:lime}';
        $pages = $this->pages('<p>'.self::THREE.'</p><div></div>DE', $css, self::NARROW);
        self::assertEquals([new Rectangle('00ff00', 0, 0, 20, 5)], $pages[3]);
    }

    public function testAnEmptyFlowRootGainsAnInnerMarginAfterAForcedPageBreak(): void
    {
        $css = 'div {display:flow-root; background:lime; break-before:page} p {margin-top:calc(10px - 25%)}';
        $pages = $this->pages(self::THREE.'<div><p></p></div>DE', $css, self::NARROW);
        self::assertEquals([new Rectangle('00ff00', 0, 0, 20, 5)], $pages[3]);
    }

    public function testNoSheetIsAddedWhenTheLastBlocksPaddingResolvesToZeroOnTheNextSheet(): void
    {
        $rules = self::NARROW.'div {padding-top:calc(25% - 5px); break-before:page}';
        $this->assertPdfPages($rules, self::THREE.'<div></div>', ['A', 'B', 'C']);
    }

    public function testTheParentBorderFitsWithTheLastLineWhenPaddingResolvesToZeroAfterAForcedBreak(): void
    {
        $css = '@page:nth(3) {height:22px} section {border-bottom:2px solid red}'
            .'div {padding-top:calc(25% - 5px); break-before:page}';
        $pages = $this->pages('A<br>B<section>C<div></div></section>DE', $css, self::NARROW);
        self::assertEquals(new Rectangle('ff0000', 0, 20, 40, 2), $pages[2][0]);
        self::assertSame([['DE', 0, 14]], $this->lines($pages)[3]);
    }

    public function testTheLastLineFitsBeforeAnEmptyBlockWhenThePrecedingParagraphForcesABreak(): void
    {
        $rules = self::NARROW.'@page:nth(3) {height:40px} section {border-bottom:2px solid red}'
            .'p {break-after:page} div {padding-top:calc(10px - 25%)}';
        $this->assertPdfPages($rules, 'A<br>B<section>C<p>D</p><div></div></section>DE', ['A', 'B', 'CD', '', 'DE']);
    }

    public function testTheParentBorderFollowsAnEmptyFlowRootWhoseMarginChangesAfterAForcedBreak(): void
    {
        $css = '@page:nth(3) {height:40px} section {border-bottom:2px solid red}'
            .'div {break-before:page; display:flow-root} p {margin-top:calc(10px - 25%)}';
        $pages = $this->pages('A<br>B<section>C<br>D<div><p></p></div></section>DE', $css, self::NARROW);
        self::assertSame([['C', 0, 14], ['D', 0, 34]], $this->lines($pages)[2]);
        self::assertEquals([new Rectangle('ff0000', 0, 5, 20, 2)], $pages[3]);
    }

    public function testTheFirstBlockOnTheFourthSheetCanFollowAForcedBreakInsideItsParent(): void
    {
        $rules = self::NARROW.'@page:nth(3) {height:40px} section {border-bottom:2px solid red}'
            .'div {padding-top:calc(10px - 25%)} p {break-before:page}';
        $this->assertPdfPages($rules, 'A<br>B<section>C<br>D<div><p></p></div></section>DE', ['A', 'B', 'CD', '', 'DE']);
    }

    public function testThePageNameCanChangeAfterTheSheetSizeChanges(): void
    {
        $this->assertPdfPages(self::NARROW.'p {page:Notes}', self::TEXT.'<p>Z</p>', [...self::BREAKS, 'Z']);
    }

    public function testThePageNameAndSheetSizeCanChangeOnTheSameSheet(): void
    {
        $rules = self::NARROW.'@page Report {width:30px} body {page:Report} p {page:Notes}';
        $this->assertPdfPages($rules, 'ABCDEFGHI<p>ABCDEF</p>Z', ['ABC', 'DEF', 'GHI', 'AB', 'CDEF', 'Z']);
    }

    public function testGalleyCountsABlankSheetWhenThePageNameChanges(): void
    {
        $rules = self::NARROW.'body {page:Report} p {page:Notes;break-before:right}';
        $this->assertPdfPages($rules, 'A<p>ABCDEFGHIJ</p>Z', ['A', '', 'ABCD', 'EF', 'GHIJ', 'Z']);
    }

    public function testANamedPageCanHaveACustomWidthOnTheFourthSheet(): void
    {
        $rules = self::NARROW.'@page Notes {width:30px} p {page:Notes}';
        $this->assertPdfPages($rules, self::THREE.'<p>ABCDEF</p>Z', ['A', 'B', 'C', 'ABC', 'DEF', 'Z']);
    }

    public function testThePageHeightAndNameCanChangeOnTheSameSheet(): void
    {
        $this->assertPdfPages(self::TALL.'p {page:Notes}', self::THREE.'<p>ABCDEFGHIJKL</p>',
            ['A', 'B', 'C', 'ABCDEFGH', 'IJKL']);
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
