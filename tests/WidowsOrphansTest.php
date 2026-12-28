<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class WidowsOrphansTest extends PaginationTestCase
{
    private const string SHEET = '@page {size:96px 80px;margin:0}';
    private const string FIVE = '<p>A<br>B<br>C<br>D<br>E</p>';

    public function testWidowsMoveTheLastTwoLinesTogether(): void
    {
        $this->assertPdfPages(self::SHEET, self::FIVE, ['ABCD', 'E']);
        $this->assertPdfPages(self::SHEET.'p{widows:2}', self::FIVE, ['ABC', 'DE']);
        $this->assertPdfPages(self::SHEET.'p{widows:3}', self::FIVE, ['AB', 'CDE']);
    }

    public function testOrphansCanMoveAnEntireParagraph(): void
    {
        $body = 'X<br>Y<br>Z<p>A<br>B<br>C</p>';
        $this->assertPdfPages(self::SHEET, $body, ['XYZA', 'BC']);
        $this->assertPdfPages(self::SHEET.'p{orphans:2}', $body, ['XYZ', 'ABC']);
        $this->assertPdfPages(self::SHEET.'p{orphans:234}', $body, ['XYZ', 'ABC']);
    }

    #[TestWith([20, 20, 4, 2, 20])]
    #[TestWith([20, 21, 4, 2, 19])]
    #[TestWith([20, 22, 4, 2, 20])]
    #[TestWith([20, 23, 4, 2, 20])]
    #[TestWith([8, 8, 10, 20, 8])]
    #[TestWith([8, 9, 10, 20, 0])]
    #[TestWith([8, 30, 10, 20, 0])]
    public function testTheCssFragmentationExamplesLeaveEnoughLinesOnBothSheets(
        int $free, int $length, int $orphans, int $widows, int $first,
    ): void {
        $css = '@page {size:10px 640px;margin:0} p{orphans:'.$orphans.';widows:'.$widows.'}';
        $prefix = str_repeat('X', 32 - $free);
        $body = $prefix.'<p>'.str_repeat('A', $length).'</p>';
        $pages = [$prefix.str_repeat('A', $first)];
        if ($first < $length) {
            $pages[] = str_repeat('A', $length - $first);
        }
        $this->assertPdfPages($css, $body, $pages);
    }

    #[TestWith([':root {widows:3}', 'AB'])]
    #[TestWith([':root {widows:inherit}', 'ABC'])]
    #[TestWith([':root {widows:unset}', 'ABC'])]
    #[TestWith(['body {widows:3} p {widows:unset}', 'AB'])]
    #[TestWith(['body {widows:3} p {widows:inherit}', 'AB'])]
    #[TestWith(['body {widows:3} p {widows:initial}', 'ABC'])]
    #[TestWith(['body {widows:3} p {widows:1}', 'ABCD'])]
    #[TestWith(['body {widows:3} p {widows:var(--missing)}', 'AB'])]
    #[TestWith(['* {widows:2}', 'ABC'])]
    public function testLineCountsAreInheritedAndCanBeReset(string $rule, string $first): void
    {
        $this->assertPdfPages(self::SHEET.$rule, self::FIVE, [$first, substr('ABCDE', strlen($first))]);
    }

    public function testAForcedBreakWinsOverLineCounts(): void
    {
        $css = self::SHEET.'div{break-inside:avoid;widows:3;orphans:3}p+p{break-before:page}';
        $this->assertPdfPages($css, '<div><p>A<br>B</p><p>C<br>D</p></div>', ['AB', 'CD']);
    }

    public function testLineCountsGiveWayBeforeAvoidRules(): void
    {
        $css = self::SHEET.'p{widows:3;orphans:2}';
        $body = 'X<p>A<br>B<br>C<br>D</p>';
        $this->assertPdfPages($css, $body, ['X', 'ABCD']);
        $this->assertPdfPages($css.'p{break-before:avoid}', $body, ['XABC', 'D']);
        $this->assertPdfPages(self::SHEET.'p{widows:2;break-inside:avoid}', $body, ['X', 'ABCD']);
    }

    public function testShortPagesStillMakeProgress(): void
    {
        $this->assertPdfPages('@page {size:10px 40px;margin:0} p{widows:3}', '<p>ABCDEF</p>', ['AB', 'CD', 'EF']);
        $this->assertPdfPages('@page {size:10px 20px;margin:0} p{orphans:3;widows:2}', '<p>ABC</p>', ['A', 'B', 'C']);
        $this->assertPdfPages(self::SHEET.'p{orphans:3;widows:3}', self::FIVE, ['ABCD', 'E']);
    }

    public function testLongParagraphsKeepTheirLastLinesTogether(): void
    {
        $this->assertPdfPages(self::SHEET.'p{width:10px;widows:2;orphans:2}',
            '<p>ABCDEFGHIJKLM</p>', ['ABCD', 'EFGH', 'IJK', 'LM']);
    }

    public function testOnlyLinesInTheSameParagraphCount(): void
    {
        $css = self::SHEET.'body {widows:2;orphans:2}';
        $this->assertPdfPages($css, self::FIVE.'<p>F<br>G<br>H</p>', ['ABC', 'DE', 'FGH']);
        $this->assertPdfPages($css, '<div>A<br>B<br>C<p>D<br>E</p>F<br>G<br>H</div>', ['ABC', 'DE', 'FGH']);
        $this->assertPdfPages($css, '<p>A<br>B<br>C<br>D<span hidden>X</span><br>E</p>', ['ABC', 'DE']);
    }

    public function testLineCountsIncludeEmptyLinesAndSoftWraps(): void
    {
        $pages = $this->pages('<p>12345<br><br>6789</p>', 'p{widows:2}', '@page {size:20px 100px;margin:0}');
        self::assertSame(['12', '34', '5', ''], array_column($pages[0], 'text'));
        self::assertSame(['67', '89'], array_column($pages[1], 'text'));
        $this->assertPdfPages(self::SHEET.'p{white-space:pre-line;widows:2}', "<p>A\nB\nC\nD\nE</p>", ['ABC', 'DE']);
    }

    #[TestWith([10, 20, 2, 'ABCDE', ['AB', 'CDE']])]
    #[TestWith([10, 20, 3, 'ABCDE', ['ABCD', 'E']])]
    #[TestWith([10, 20, 3, 'ABCDEF', ['A', 'BCDEF']])]
    #[TestWith([20, 10, 2, 'ABCDEFGHI', ['ABCDEF', 'GHI']])]
    #[TestWith([20, 10, 2, 'ABCDEFGHIJ', ['ABCDEFGH', 'IJ']])]
    public function testTheCoverUsesTheLineCountAtTheNewWidth(int $first, int $next, int $widows, string $text, array $pages): void
    {
        $css = '@page {size:'.$next.'px 80px;margin:0}@page :first {width:'.$first.'px}p{widows:'.$widows.'}';
        $this->assertPdfPages($css, '<p>'.$text.'</p>', $pages);
    }

    public function testLineCountsFollowChangesInPageHeight(): void
    {
        $css = self::SHEET.'p{widows:2;orphans:2}';
        $this->assertPdfPages($css.'@page :left{height:60px}', self::FIVE, ['ABC', 'DE']);
        $this->assertPdfPages($css.'@page :left{height:20px}', self::FIVE, ['ABCD', 'E']);
        $this->assertPdfPages($css.'@page :first{height:40px}', self::FIVE, ['AB', 'CDE']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testThePageLimitRetryRelaxesLineCounts(): void
    {
        $html = '<style>@page {size:96px 40px;margin:0} @page Notes {size:10px 20px} html{orphans:2}</style>'
            .'X<p>A<br>B</p>Y<div style="page:Notes">'.str_repeat('Z', 8189).'</div>';
        self::assertCount(8191, Pdf::html($html)->papers);
    }

    #[DataProvider('invalidCounts')]
    public function testInvalidLineCountsAreRejected(string $declaration): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen{p{'.$declaration.'}}</style>'.self::FIVE);
    }

    public static function invalidCounts(): iterable
    {
        foreach (['widows', 'orphans'] as $property) {
            foreach (['auto', '1 234', '-234', '-1', '0', '1.5', '1px', '2%', '2147483648', 'calc(2px)'] as $value) {
                yield [$property.':'.$value];
            }
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testLargeMinimumsDoNotBufferTheWholeParagraph(): void
    {
        $html = '<style>p{widows:2147483647;orphans:2147483647}</style><p>'.str_repeat('A', 100_000).'</p>';
        $flow = Flow::read($html, new Paper(10, 40, 0));
        $before = memory_get_usage();
        $pages = TextLayout::pages($flow);
        self::assertSame(['A', 'A'], array_column($pages->current(), 'text'));
        self::assertLessThan(8 * 1024 * 1024, memory_get_usage() - $before);
    }

    public function testThePageBreaksMatchTheReference(): void
    {
        $path = __DIR__.'/../proof/fixtures/widows-orphans-';
        $test = file_get_contents($path.'print.html');
        $ref = file_get_contents($path.'ref.html');
        self::assertIsString($test);
        self::assertIsString($ref);
        $pages = $this->pages($test, '', '');
        self::assertSame([['A', 'B', 'C'], ['D', 'E', 'F'], ['G', 'H', 'I']],
            array_map(static fn (array $page) => array_column($page, 'text'), $pages));
        self::assertSame($this->lines($this->pages($ref, '', '')), $this->lines($pages));
    }

    public function testFeatureQueriesRecognizePositiveLineCounts(): void
    {
        $css = '@supports (widows:234) and (orphans:1) and (not (widows:0)) and (not (orphans:-1)) {p{widows:2}}';
        $this->assertPdfPages(self::SHEET.$css, self::FIVE, ['ABC', 'DE']);
    }

    public function testHiddenRulesDoNotTriggerAPaginationRetry(): void
    {
        $flow = Flow::read('<p hidden style="orphans:3">A</p>B', new Paper());
        self::assertNull($flow->withoutAvoidance());
    }

    #[TestWith(['p{ORPHANS:+02!important;orphans:1}'])]
    #[TestWith(['p{--n:3;orphans:calc(var(--n) / 2)}'])]
    #[TestWith(['body{orphans:2}p{orphans:inherit}'])]
    #[TestWith(['body{orphans:2}p{orphans:unset}'])]
    #[TestWith(['@layer base{p{orphans:2}}p{orphans:revert-layer}'])]
    #[TestWith(['p{orphans:var(--lines, 2)}'])]
    #[TestWith(['p{orphans:initial;widows:calc(-2)}'])]
    public function testTheLineCountsRespectTheCascade(string $rule): void
    {
        $this->assertPdfPages(self::SHEET.$rule, 'X<br>Y<br>Z<p>A<br>B</p>', ['XYZ', 'AB']);
    }

    public function testLineCountsUseRenderedLinesAfterBalancing(): void
    {
        $css = 'html{font:20px/24px Courier}p{width:14ch;text-wrap:balance;widows:2}';
        $body = '<p>Next stop Main St<br>Next stop Main St<br>Final</p>';
        $pages = $this->pages($body, $css, '@page {size:200px 96px;margin:0}');
        self::assertSame(['Next stop', 'Main St', 'Next stop'], array_column($pages[0], 'text'));
        self::assertSame(['Main St', 'Final'], array_column($pages[1], 'text'));
    }

    public function testLineCountsDoNotSplitFixedHeightBlocks(): void
    {
        $css = self::SHEET.'p{widows:2;orphans:2;height:80px}';
        $this->assertPdfPages($css, 'X<p>A<br>B<br>C<br>D</p>', ['X', 'ABCD']);
    }
}
