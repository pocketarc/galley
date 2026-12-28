<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\PageLimitExceeded;
use PocketArc\Galley\Pdf;
use PocketArc\Galley\PdfWriter;

final class PageSideBreakTest extends PaginationTestCase
{
    #[TestWith(['break-before: right'])]
    #[TestWith(['break-before: recto'])]
    #[TestWith(['page-break-before: RIGHT'])]
    #[TestWith(['break-before: var(--side, r\\69 ght)'])]
    #[TestWith(['page-break-before: right !important; break-before: left'])]
    public function testSideBreaksInsertOnlyTheRequiredBlankPages(string $rule): void
    {
        $body = '<p>A</p><p>B</p><p>C</p>';
        $this->assertPdfPages('p{'.$rule.'}', $body, ['A', '', 'B', '', 'C']);
        $this->assertPdfPages('p+p{'.$rule.'}p{break-after:avoid}', $body, ['A', '', 'B', '', 'C']);
        $this->assertPdfPages('p+p{'.$rule.'}', '<p>A<br>B</p><p>C</p>', ['AB', '', 'C']);
        $this->assertPdfPages('@page{size:96px 20px;margin:0}p+p{'.$rule.'}', '<p>A<br>B</p><p>C</p>', ['A', 'B', 'C']);
    }

    public function testTheLastSideInFlowOrderWins(): void
    {
        $body = '<p>A</p><div><p>B</p></div>';
        $this->assertPdfPages('p{break-after:right}div{break-before:left}', $body, ['A', 'B']);
        $this->assertPdfPages('p{break-after:left}div{break-before:right}', $body, ['A', '', 'B']);
        $this->assertPdfPages('p{break-after:right}div{break-before:page}', $body, ['A', '', 'B']);
        $this->assertPdfPages('div{break-before:left}div p{break-before:recto}', $body, ['A', '', 'B']);
        $this->assertPdfPages('div{break-after:right}p{break-after:verso}', '<div><p>A</p></div>B', ['A', 'B']);
        $this->assertPdfPages('p{break-before:left;break-after:right}', 'A<p></p>B', ['A', '', 'B']);
        $this->assertPdfPages('p{page-break-after:left}', '<p>A</p><p>B</p><p>C</p>', ['A', 'B', '', 'C']);
    }

    #[TestWith(['html{break-before:left}'])]
    #[TestWith(['body{break-before:verso}'])]
    #[TestWith(['div{page-break-before:left}'])]
    #[TestWith(['div{break-before:right}div p{break-before:left}'])]
    public function testTheFirstPrintedPageCanStartOnTheLeft(string $css): void
    {
        $html = '<style>@page{size:100px 60px;margin:0}@page:left{width:120px}@page:right{width:80px}'
            .'@page:first:left{width:140px}@page:right:first{width:160px}section{break-before:right;break-after:verso}'
            .$css.'</style><p hidden>X</p><div><p>A</p></div><section>B</section>C';
        self::assertSame([140, 80, 120], array_column(Pdf::html($html)->papers, 'widthPx'));
    }

    public function testPageNamesAndCountersDoNotChangeTheRequestedSide(): void
    {
        $rules = '@page{size:120px 100px;margin:20px 0;@bottom-center{content:counter(page) "/" counter(pages)}}'
            .'@page:left{size:140px 100px;counter-set:page 7}@page Notes:right{size:180px 100px}'
            .'@page Notes:left{size:200px 100px;counter-set:page 12}'
            .'nav::after{content:target-counter("#n",page)}section{page:Notes;break-before:right}';
        $body = '<nav>A</nav><section id="n">N</section>';
        $this->assertPdfPages($rules, $body, ['A81/3', '7/3', 'N8/3']);
        self::assertSame([120, 140, 180], array_column(Pdf::html('<style>'.$rules.'</style>'.$body)->papers, 'widthPx'));
    }

    public function testTheSectionPlanUsesTheRequestedSideAfterTheCoverRewraps(): void
    {
        $rules = '@page{size:96px 40px;margin:0}@page:first{size:20px 20px}@page Notes:left{size:96px 60px}'
            .'section{page:Notes;break-before:left;height:60px}';
        $this->assertPdfPages($rules, 'ABCDEFGHIJ<section>X</section>', ['AB', 'CDEFGHIJ', '', 'X']);
        $this->assertPdfPages($rules, 'A<section>X</section>', ['A', 'X']);
    }

    public function testTheBlockUsesTheWidthOfTheRequestedSide(): void
    {
        $pages = $this->pages('A<div><p>B</p></div>', 'div{padding-top:10%}p{break-before:right}',
            '@page{size:120px 100px;margin:0}@page:left{width:50px}');
        self::assertSame([[['A', 0, 14]], [], [['B', 0, 26]]], $this->lines($pages));
    }

    public function testTheSectionCannotMoveToTheOtherSideToFit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not fit');
        Pdf::html('<style>@page{size:96px 40px;margin:0}@page:left{height:60px}'
            .'p{height:60px;break-before:right}</style>A<p>B</p>');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheInsertedSheetCountsTowardThePageLimit(): void
    {
        $this->expectException(PageLimitExceeded::class);
        Pdf::html('<style>p{break-before:right}</style>'.str_repeat('<p>A</p>', intdiv(PdfWriter::MAX_PAGES, 2) + 2));
    }

    public function testTheFacingPagesMatchTheReference(): void
    {
        $path = __DIR__.'/../proof/fixtures/page-sides-';
        $test = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($test);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($test)->output());
    }

    public function testTheFirstPageUsesItsOwnSideForViewportUnits(): void
    {
        $pages = $this->pages('<div></div><p>X</p>', 'div{height:10vh;break-before:left}',
            '@page{size:100px 100px;margin:0}@page:left{height:200px}');
        self::assertSame([[['X', 0, 34]]], $this->lines($pages));
    }
}
