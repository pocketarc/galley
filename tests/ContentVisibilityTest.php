<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Pdf;

final class ContentVisibilityTest extends PaginationTestCase
{
    public function testHiddenContentsLeaveTheSameBoxAsAnEmptyBlock(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/hidden-content-print.html');
        $reference = file_get_contents(__DIR__.'/../proof/fixtures/hidden-content-ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        self::assertSame([[['Orders', 10, 24], ['Fees', 10, 76], ['Total', 10, 96]]],
            $this->lines($this->pages($html, '', '')));
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['until-found'])]
    #[TestWith(['UnTiL-Found'])]
    #[TestWith(['until&#45;found'])]
    #[TestWith(['unt&#x69l-fo&#117nd'])]
    #[TestWith(['until&#45found'])]
    public function testUntilFoundKeepsTheBlockInTheLayout(string $value): void
    {
        $body = '<p hidden="'.$value.'" style="height:10px;padding:4px;border:2px solid">Hidden</p><p>Total</p>';
        $pages = $this->pages($body, '', '');
        self::assertSame([[['Total', 48, 84]]], $this->lines($pages));
        self::assertCount(5, $pages[0]);
    }

    public function testDisplayAloneDoesNotRevealTheContents(): void
    {
        $body = '<p hidden="until&#45;found" style="display:block">Hidden</p><p hidden>Fees</p><p>Total</p>';
        $this->assertPdfPages('p{display:block}', $body, ['FeesTotal']);
        $this->assertPdfPages('p{content-visibility:visible}', $body, ['HiddenTotal']);
    }

    public function testOnlyTheMatchingPrintRuleRevealsTheText(): void
    {
        $css = '@media screen{p{content-visibility:visible}}@media print{.receipt{content-visibility:visible}}';
        $body = '<p hidden=until-found>Hidden</p><p class=receipt hidden=until-found>Total 42</p>';
        $this->assertPdfPages($css, $body, ['Total 42']);
    }

    #[TestWith(['p{--v:visible;content-visibility:var(--v)}', 'AB'])]
    #[TestWith(['p{--v:hidden;content-visibility:var(--v)}', 'B'])]
    #[TestWith(['p{content-visibility:visible;content-visibility:revert}', 'B'])]
    #[TestWith(['p{content-visibility:initial}', 'AB'])]
    #[TestWith(['p{content-visibility:unset}', 'AB'])]
    #[TestWith(['p{content-visibility:inherit}', 'AB'])]
    #[TestWith(['p{content-visibility:visible!important}#a{content-visibility:hidden}', 'AB'])]
    #[TestWith(['@layer a{p{content-visibility:visible}}@layer b{p{content-visibility:hidden;all:revert-layer}}', 'AB'])]
    public function testVisibilityUsesVariablesAndTheCascade(string $css, string $expected): void
    {
        $this->assertPdfPages($css, '<p hidden=until-found id=a>A</p><div>B</div>', [$expected]);
    }

    public function testSkippedTextCannotGenerateLinksOrBookmarks(): void
    {
        $body = '<section style="content-visibility:hidden"><h1>Hidden</h1><a href="#fees">Fees</a></section>'
            .'<h2 hidden=until-found>Orders</h2><p id=fees>Total</p>';
        $pdf = Pdf::html($body, internalLinks: true)->output();
        self::assertStringNotContainsString('/Outlines', $pdf);
        self::assertStringNotContainsString('/Annots', $pdf);
        self::assertSame(1, substr_count($pdf, ' Tj'));
    }

    public function testReferencesCanReachTheBoxButNotItsChildren(): void
    {
        $body = '<p><a href="#box">A</a> <a href="#fees">B</a></p>'
            .'<section id=box hidden=until-found style="height:20px"><div><h2 id=fees>Hidden</h2></div></section>'
            .'<p>Total</p>';
        $pdf = Pdf::html($body, internalLinks: true)->output();
        self::assertSame(1, substr_count($pdf, '/Subtype /Link'));
        self::assertStringContainsString('/Contents <41>', $pdf);
        $css = 'nav::before{content:"[" target-counter("#box",page) "/" target-counter("#fees",page) "]"}';
        $this->assertPdfPages($css, '<nav></nav>'.$body, ['[1/]ABTotal']);
    }

    public function testSkippedChildrenLeaveCountersAndQuotesAlone(): void
    {
        $css = 'body{counter-reset:n}section,p{counter-increment:n}section::before,p::before{content:counter(n) open-quote}'
            .'section,q,p{quotes:"[" "]" "(" ")"}';
        $body = '<section hidden=until-found><p>Hidden</p></section><q>X</q><p>B</p>';
        $this->assertPdfPages($css, $body, ['[X]2[B']);
    }

    public function testTheBoxKeepsItsOwnBreaks(): void
    {
        $css = 'section{break-before:page;break-after:page;height:8px}h2{break-before:right}';
        $body = '<p>Orders</p><section hidden=until-found><h2>Hidden</h2></section><p>Total</p>';
        $this->assertPdfPages($css, $body, ['Orders', '', 'Total']);
    }

    public function testOnlyVisibleDisclosuresShowTheirSummaries(): void
    {
        $css = 'details::details-content{content-visibility:visible}';
        $body = '<details open hidden=until-found><summary>Hidden</summary>Hidden</details>'
            .'<details><summary hidden=until-found>Orders</summary>Fees</details>';
        $this->assertPdfPages($css, $body, ['Fees']);
        $this->assertPdfPages($css.'summary{content-visibility:visible}', $body, ['OrdersFees']);
        $page = $this->pages($body, $css, '')[0];
        self::assertSame([], array_column($page, 'symbol'));
    }

    public function testHiddenContentsCannotSelectTheFirstSheet(): void
    {
        $style = '<style>@page{size:140px 80px;margin:0}@page Draft{size:1px}'
            .'h1{page:Draft;min-height:200px;break-before:right}</style>';
        $pdf = Pdf::html($style.'<section hidden=until-found><h1>Hidden</h1></section><p>Fees</p>');
        self::assertCount(1, $pdf->papers);
        self::assertSame(140, $pdf->paper->widthPx);
    }

    public function testUntilFoundKeepsItsAttributeForSelectors(): void
    {
        $css = 'p[hidden="until-found" i] + p::before{content:"+"}';
        $this->assertPdfPages($css, '<p hidden=Until-Found>Hidden</p><p>Total</p>', ['+Total']);
    }

    #[TestWith(['p{content-visibility:auto}'])]
    #[TestWith(['p{content-visibility:collapse}'])]
    #[TestWith(['span{content-visibility:hidden}'])]
    #[TestWith(['p::after{content-visibility:hidden}'])]
    #[TestWith(['@page{content-visibility:hidden}'])]
    public function testUnsupportedVisibilityRulesAreRejected(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p><span>Fees</span></p>');
    }

    #[TestWith(['<div hidden=until-found><img></div>'])]
    #[TestWith(['<section style="content-visibility:hidden"><p style="display:grid">Hidden</p></section>'])]
    public function testHiddenBlocksStillValidateMarkupAndStyles(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }

    public function testSkippedTextAndGeneratedLabelsStayOutOfRunningTitles(): void
    {
        $css = '@page{@top-left{content:string(t)}}div{string-set:t "Top " content()}'
            .'section::before,section::after{content:"Hidden"}';
        $body = '<div>Orders<section hidden=until-found>Hidden</section> Fees</div>';
        $this->assertPdfPages($css, $body, ['OrdersFeesTop Orders Fees']);
    }

    public function testUntilFoundLeavesOrdinaryHiddenBlocksAlone(): void
    {
        $body = '<p hidden>Hidden</p><p hidden=false>Hidden</p><p hidden=" until-found">Hidden</p>'
            .'<p hidden=until-found>Fees</p>';
        $this->assertPdfPages('p{content-visibility:visible}', $body, ['Fees']);
    }

    public function testVisibleBlocksKeepTheirText(): void
    {
        $body = '<p>Orders</p><p>Fees</p>';
        self::assertSame(Pdf::html($body)->output(), Pdf::html('<style>p{content-visibility:visible}</style>'.$body)->output());
    }

    public function testSkippedListItemsPreserveNumbering(): void
    {
        $items = '<li>A</li><li hidden=until-found>Hidden</li><li>B</li>';
        $this->assertPdfPages('', '<ol>'.$items.'</ol>', ['1.A3.B']);
        $this->assertPdfPages('', '<ol reversed>'.$items.'</ol>', ['3.A1.B']);
    }
}
