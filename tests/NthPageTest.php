<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class NthPageTest extends PaginationTestCase
{
    private const string CSS = '@page {size:160px 100px;margin:24px 0} p+p {break-before:page}';
    private const string BODY = '<p>A</p><p>B</p><p>C</p><p>D</p><p>E</p><p>F</p>';

    public function testNthCountsPhysicalSheetsAcrossPageNameChangesAndCounterResets(): void
    {
        $css = self::CSS.'@page {@bottom-center {content:counter(page)}}'
            .'@page:nth(2) {counter-set:page 7}@page:nth(3n) {@top-center {content:"X"}}'
            .'p:nth-child(n + 3) {page:Notes} p:first-child::after {content:target-counter("#n",page)}';
        $body = str_replace('<p>C', '<p id="n">C', self::BODY);
        $this->assertPdfPages($css, $body, ['A81', 'B7', 'CX8', 'D9', 'E10', 'FX11']);
    }

    public function testNthCountsBlankSheetsAndCombinesWithSideSelectors(): void
    {
        $css = self::CSS.'p+p {break-before:right}@page :nth(even) {@bottom-center {content:"Y"}}'
            .'@page :blank:nth(4):left {size:140px 160px;@top-center {content:"X"}}'
            .'@page :right:nth(3n) {@top-center {content:"R"}}';
        $body = '<p>A</p><p>B</p><p>C</p>';
        $this->assertPdfPages($css, $body, ['A', 'Y', 'BR', 'XY', 'C']);
        $sheets = Pdf::html('<style>'.$css.'</style>'.$body)->papers;
        self::assertSame([160, 160, 160, 140, 160], array_column($sheets, 'widthPx'));
    }

    public function testOddMatchesOddSheetNumbersRegardlessOfTheStartingSide(): void
    {
        $css = self::CSS.'p:first-child {break-before:left}'
            .'@page:nth(odd):left {@top-left {content:"L"}}@page:right:nth(2n) {@top-left {content:"R"}}';
        $this->assertPdfPages($css, self::BODY, ['AL', 'BR', 'CL', 'DR', 'EL', 'FR']);
    }

    #[TestWith([':nth(0)', []])]
    #[TestWith([':nth(-1)', []])]
    #[TestWith([':nth(3)', [3]])]
    #[TestWith([':nth(3n + 1)', [1, 4]])]
    #[TestWith([':nth(-2n + 5)', [1, 3, 5]])]
    #[TestWith([':nth(3n - 5)', [1, 4]])]
    #[TestWith([':nth(-n+4):nth(n+2)', [2, 3, 4]])]
    #[TestWith([':nth(2n):nth(3n)', [6]])]
    #[TestWith([':nth(1), :nth(4)', [1, 4]])]
    #[TestWith([':nth(2):first', []])]
    #[TestWith([':first:NTH( ODD )', [1]])]
    #[TestWith([':n\74 h(\65 ven)', [2, 4, 6]])]
    #[TestWith([':nth(2\6e + 1)', [1, 3, 5]])]
    public function testNthCountsSheetsFromOne(string $selector, array $positions): void
    {
        $css = self::CSS.'@page '.$selector.' {@top-left {content:"X"}}';
        $expected = [];
        foreach (range('A', 'F') as $index => $text) {
            $expected[] = $text.(in_array($index + 1, $positions, true) ? 'X' : '');
        }
        $this->assertPdfPages($css, self::BODY, $expected);
    }

    #[TestWith([':first', ':nth(1)', 'Y'])]
    #[TestWith([':nth(1)', ':first', 'Y'])]
    #[TestWith([':nth(1)', ':right:right', 'X'])]
    #[TestWith([':nth(1):right', ':first', 'X'])]
    #[TestWith([':nth(1):nth(odd)', ':first:right', 'X'])]
    #[TestWith([':nth(n):nth(n)', 'Notes', 'Y'])]
    #[TestWith([':nth(n), :nth(1):right', ':first', 'X'])]
    public function testNthHasTheSameSpecificityAsFirstAndFollowsTheCascade(string $first, string $second, string $winner): void
    {
        $css = self::CSS.'p {page:Notes}@page '.$first.' {@top-left {content:"X"}}'
            .'@page '.$second.' {@top-left {content:"Y"}}';
        $this->assertPdfPages($css, '<p>A</p>', ['A'.$winner]);
        $this->assertPdfPages($css.'@page {@top-left {content:"Z" !important}}', '<p>A</p>', ['AZ']);
    }

    #[TestWith([':nth(3)', ':nth(odd)'])]
    #[TestWith([':nth(odd)', ':nth(3)'])]
    #[TestWith([':nth(3)', ':nth(0n+3)'])]
    #[TestWith([':nth(n):nth(3)', ':nth(odd):nth(3n)'])]
    public function testLaterDeclarationTakesPrecedenceWhenSingleSheetAndRecurringRulesHaveEqualSpecificity(string $first, string $second): void
    {
        $css = self::CSS.'@page '.$first.' {@top-left {content:"X"}}'
            .'@page '.$second.' {@top-left {content:"Y"}}';
        $css .= '@page:nth(1), :nth(2), :nth(4), :nth(5), :nth(6) {@top-left {content:none !important}}';
        $this->assertPdfPages($css, self::BODY, ['A', 'B', 'CY', 'D', 'E', 'F']);
    }

    #[TestWith([':nth(3):nth(odd)', 'CX'])]
    #[TestWith([':nth(-2n+5):nth(3)', 'CX'])]
    #[TestWith([':nth(0n+3):nth(3)', 'CX'])]
    #[TestWith([':nth(3):nth(5)', 'C'])]
    #[TestWith([':nth(even):nth(3)', 'C'])]
    public function testNumberedSheetMustMatchEveryNthFormula(string $selector, string $third): void
    {
        $css = self::CSS.'@page '.$selector.' {@top-left {content:"X"}}';
        $this->assertPdfPages($css, self::BODY, ['A', 'B', $third, 'D', 'E', 'F']);
    }

    public function testSingleSheetRuleCanMatchABlankSheetOnTheSpecifiedSide(): void
    {
        $css = self::CSS.'p:first-child {break-before:left} p+p {break-before:left}'
            .'@page:blank:nth(2):right {@top-left {content:"R"}}'
            .'@page:blank:nth(2):left {@top-left {content:"L"}}'
            .'@page:blank:nth(3) {@top-left {content:"X"}}';
        $this->assertPdfPages($css, '<p>A</p><p>B</p><p>C</p>', ['A', 'R', 'B', '', 'C']);
    }

    public function testSingleSheetRulesAndEquivalentFormulasProduceTheSamePdf(): void
    {
        $single = $recurring = self::CSS;
        foreach (range(1, 128) as $number) {
            $style = ' {width:'.(120 + $number).'px; @top-left {content:counter(page)}}';
            $single .= '@page:nth('.$number.')'.$style;
            $recurring .= '@page:nth(128n+'.$number.')'.$style;
        }
        $body = str_repeat('<p>A</p>', 128);
        $expected = Pdf::html('<style>'.$recurring.'</style>'.$body);
        $actual = Pdf::html('<style>'.$single.'</style>'.$body);
        self::assertSame(range(121, 248), array_column($actual->papers, 'printableWidthPx'));
        self::assertSame($expected->output(), $actual->output());
    }

    #[TestWith([':nth(0)'])]
    #[TestWith([':nth(-1)'])]
    #[TestWith([':nth(3):nth(4)'])]
    #[TestWith([':nth(odd):nth(2)'])]
    public function testImpossibleSheetNumberCannotChangeThePaperSize(string $selector): void
    {
        $flow = Flow::read('<style>'.self::CSS.'@page '.$selector.' {width:10px}</style>'.self::BODY, new Paper());
        self::assertFalse($flow->sizeMayVaryByPosition());
    }

    public function testSingleSheetRuleCanOverrideARecurringRuleInTheSameLayer(): void
    {
        $css = self::CSS.'@layer first, second; @layer first {@page:nth(3) {@top-left {content:"X"}}}'
            .'@layer second {@page:nth(odd) {@top-left {content:"Y"}} @page:nth(3) {@top-left {content:"Z"}}'
            .'@page:nth(5) {@top-left {content:revert-layer}}}';
        $this->assertPdfPages($css, self::BODY, ['AY', 'B', 'CZ', 'D', 'E', 'F']);
    }

    public function testSingleSheetCanHaveItsOwnPageVariable(): void
    {
        $css = self::CSS.'@page {--label:"X"; @top-left {content:var(--label)}}'
            .'@page:nth(odd) {--label:"Y"} @page:nth(3) {--label:"Z"}';
        $this->assertPdfPages($css, self::BODY, ['AY', 'BX', 'CZ', 'DX', 'EY', 'FX']);
    }

    public function testSheetsOnTheSameSideCanHaveDifferentNthStyles(): void
    {
        $css = self::CSS.'@layer base, labels; @layer base {@page {@top-center {content:"X"}}}'
            .'@layer labels {@page {--label:"Y";@top-center {content:var(--label)}}'
            .'@page:nth(3) {--label:"Z";page-orientation:rotate-right}'
            .'@page:nth(5) {@top-center {content:revert-layer}}}';
        $this->assertPdfPages($css, self::BODY, ['AY', 'BY', 'CZ', 'DY', 'EX', 'FY']);
        $pdf = Pdf::html('<style>'.$css.'</style>'.self::BODY);
        self::assertSame(1, substr_count($pdf->output(), '/Rotate 90'));
    }

    public function testTheFirstSheetAndEachSideCanHaveDifferentPrintableSizes(): void
    {
        $css = self::CSS.'@page:nth(1) {width:200px}@page:nth(even) {width:120px}'
            .'@page:nth(2n + 3) {width:140px}@page:nth(6) {margin:20px 0 28px}';
        $html = '<style>'.$css.'</style>'.self::BODY;
        self::assertTrue(Flow::read($html, new Paper())->needsSectionPlan());
        $papers = Pdf::html($html)->papers;
        self::assertSame([200, 120, 140, 120, 140, 120], array_column($papers, 'printableWidthPx'));
        self::assertSame([24, 24, 24, 24, 24, 20], array_column($papers, 'marginTopPx'));
    }

    #[TestWith(['@page:nth(4) {margin-left:10px}', 4, 150, 52])]
    #[TestWith(['@page:nth(2) {height:60px}', 2, 160, 60])]
    #[TestWith(['@page:nth(5) {border-top:2px solid}', 5, 160, 50])]
    #[TestWith(['@page {margin:1em}@page:nth(4) {font-size:20px}', 4, 120, 60])]
    #[TestWith(['@page {--size:160px;width:var(--size)}@page:nth(4) {--size:140px}', 4, 140, 52])]
    public function testWidthCanChangeAtAForcedBreakWithBreakRestrictions(
        string $rule, int $sheet, int $width, int $height,
    ): void {
        $css = self::CSS.$rule.'p:nth-child(n + 4) {page:Notes;break-inside:avoid}';
        $pdf = Pdf::html('<style>'.$css.'</style>'.self::BODY);
        self::assertCount(6, $pdf->papers);
        $paper = $pdf->papers[$sheet - 1];
        self::assertSame([$width, $height], [$paper->printableWidthPx, $paper->printableHeightPx]);
        $this->assertPdfPages($css, self::BODY, ['A', 'B', 'C', 'D', 'E', 'F']);
    }

    #[TestWith([':nth()'])]
    #[TestWith([':nth (2)'])]
    #[TestWith([':nth(2n+1'])]
    #[TestWith([':nth(2.5)'])]
    #[TestWith([':nth(1,2)'])]
    #[TestWith([':nth(2n + -1)'])]
    #[TestWith([':nth(calc(2))'])]
    #[TestWith([':nth(odd) :left'])]
    #[TestWith([':nth(2 of Notes)'])]
    #[TestWith(['Notes:nth(2)'])]
    #[TestWith([':first, :nth(2147483648)'])]
    public function testGalleyRejectsMalformedAndGroupedPageSelectors(string $selector): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">@page '.$selector.' {color:navy}</style>X');
    }

    public function testPositionalPageRulesProduceTheSamePdfAsFixedPageStyles(): void
    {
        $css = self::CSS.'@page:nth(1) {margin-top:30px}@page:nth(even) {background:navy}'
            .'@page:nth(3n+1) {@top-left {content:"Notes"}}@page:nth(5) {counter-set:page 9}'
            .'@page {@bottom-center {content:counter(page)}}';
        $reference = self::CSS.'@page:first {margin-top:30px}@page:left {background:navy}'
            .'@page:first, Notes {@top-left {content:"Notes"}}@page N {counter-set:page 9}'
            .'@page {@bottom-center {content:counter(page)}}p:nth-child(4) {page:Notes}p:nth-child(5) {page:N}';
        $render = static fn (string $rules) => Pdf::html('<style>'.$rules.'</style>'.self::BODY)->output();
        self::assertSame($render($reference), $render($css));
    }
}
