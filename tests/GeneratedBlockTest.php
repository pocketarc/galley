<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class GeneratedBlockTest extends PaginationTestCase
{
    public function testOriginalBookmarkAndRunningTitleForGeneratedBlocks(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/generated-blocks-print.html');
        self::assertIsString($html);
        $pages = $this->pages($html, '', '');
        self::assertSame([[['A4', 22, 42], ['Shipping', 10, 66]], [['Next', 10, 42]]], $this->lines($pages));
        $bytes = Pdf::html($html)->output();
        self::assertSame(['Document', 'H2', 'P'], $this->structure($bytes, [1, 1]));
        self::assertSame(1, substr_count($bytes, '/Title <'));
        self::assertStringContainsString('/Title <'.bin2hex('Shipping').'>', $bytes);
        $this->assertPdfPages('', $html, ['A4ShippingShipping', 'NextShipping']);
    }

    #[TestWith(['before', 'block'])]
    #[TestWith(['before', 'flow block'])]
    #[TestWith(['after', 'flow'])]
    #[TestWith(['after', 'block flow'])]
    public function testGeneratedBlockMatchesAChildSpan(string $side, string $display): void
    {
        $rule = 'display:'.$display.';width:60px; padding:2px;border:1px solid navy; text-align:right';
        $input = '<style>strong::'.$side.' {content:"Pack it well";'.$rule.'}</style>';
        $span = '<span style="'.$rule.'">Pack it well</span>';
        $text = $side === 'before' ? $span.'Code' : 'Code'.$span;
        $expected = '<p>Item <strong>'.$text.'</strong> here.</p>';
        self::assertSame(Pdf::html($expected)->output(), Pdf::html($input.'<p>Item <strong>Code</strong> here.</p>')->output());
    }

    #[TestWith(['<style media="screen">p::before {display:block;content:"Code";padding:2px}</style>'])]
    #[TestWith(['<style>@media screen {p::before {padding:2px;content:"Code";display:block}}</style>'])]
    #[TestWith(['<style>@media screen {p::after {display:flow!important;display:inline;border:1px solid;break-before:page}}</style>'])]
    public function testScreenOnlyBlockRulesDoNotChangePrintLayout(string $screen): void
    {
        $html = '<style>p::before {content:"Print "}</style><p>Text</p>';
        self::assertSame(Pdf::html($html)->output(), Pdf::html($html.$screen)->output());
    }

    public function testScreenOnlyBlockPropertiesStillRequireBlockDisplay(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {p::before {display:inline!important;display:block;padding:2px}}</style><p>Text</p>');
    }

    public function testInlineTitleFollowsItsGeneratedPrefixOntoTheNextPage(): void
    {
        $css = '@page {@top-center {content:string(t)}} span {string-set:t content()}'
            .'span::before {content:"A";display:block;break-before:page}';
        $this->assertPdfPages($css, '<p>Intro<span>Book</span></p>', ['Intro', 'ABookBook']);
    }

    #[TestWith(['content:"A"', 'A'])]
    #[TestWith(['content:"";height:12px', ''])]
    public function testTitleStartsOnThePrefixPageEvenWhenTheTextStartsLater(string $prefix, string $text): void
    {
        $css = '@page {@top-center {content:string(t,start) "/" string(t)}} span {string-set:t content() counter(page)}'
            .'span::before {display:block;break-before:page;break-after:page;'.$prefix.'}';
        $this->assertPdfPages($css, '<p>Intro<span>Book</span></p>', ['Intro/', $text.'Book2/Book2', 'BookBook2/Book2']);
    }

    public function testEmptyStringRendersABorder(): void
    {
        $html = '<style>p:after {content:"";display:block;border-top:3px solid navy}</style><p>A</p><p>B</p>';
        $reference = '<p>A<span style="display:block;border-top:3px solid navy"></span></p>'
            .'<p>B<span style="display:block;border-top:3px solid navy"></span></p>';
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
        $this->assertPdfPages('', $html, ['AB']);
    }

    #[TestWith(['none'])]
    #[TestWith(['normal'])]
    #[TestWith(['attr(title raw-string)'])]
    public function testAbsentContentReservesNoSpaceAndDoesNotCount(string $content): void
    {
        $html = '<style>body {counter-reset:n} p:before {content:'.$content.';counter-increment:n;'
            .'display:block;min-height:32px;break-after:page} p:after {content:counter(n)}</style><p>A</p>';
        self::assertSame(Pdf::html('<p>A0</p>')->output(), Pdf::html($html)->output());
    }

    public function testPaginationIncludesGeneratedBlocksWithHiddenSiblings(): void
    {
        $style = '<style>@page {size:200px 120px;margin:12px} @page :left {height:80px}'
            .'p::after {content:"Next";display:block;break-before:page;break-inside:avoid}</style>';
        $html = $style.'<p>First</p>';
        $hidden = '<i hidden>Hidden</i>';
        $flow = Flow::read($html.$hidden, new Paper());
        self::assertTrue($flow->needsSectionPlan());
        self::assertNotNull($flow->withoutAvoidance());
        self::assertSame(Pdf::html($html)->output(), Pdf::html($html.$hidden)->output());
        $this->assertPdfPages('', $html.$hidden, ['First', 'Next']);
    }

    public function testGeneratedPrefixSelectsTheFirstPage(): void
    {
        $css = '@page {size:144px 96px;margin:12px} @page Label {size:168px 72px}'
            .'p::before {content:"Ship";display:block;page:Label}';
        $pdf = Pdf::html('<style>'.$css.'</style><p>Order</p>');
        self::assertEquals([new Paper(168, 72, 12), new Paper(144, 96, 12)], $pdf->papers);
        self::assertSame(1, substr_count($pdf->output(), '/S /P '));
    }

    public function testEmptyGeneratedBlockCanSelectTheFirstPage(): void
    {
        $css = '@page {size:144px 96px;margin:12px} @page Label {size:168px 72px}'
            .'p::before {content:"";display:block;border-top:1px solid;page:Label}';
        $pdf = Pdf::html('<style>'.$css.'</style><p>Order</p>');
        self::assertEquals([new Paper(168, 72, 12), new Paper(144, 96, 12)], $pdf->papers);
        self::assertSame(['Document', 'P'], $this->structure($pdf->output(), [0, 1]));
    }

    public function testHiddenAndSuppressedPrefixesDoNotRequirePaginationRules(): void
    {
        $html = '<style>@page :left {height:80px;margin:4px}'
            .'p::before {content:"Label";display:block;break-before:page;break-inside:avoid}'
            .'.skip::before {content:none}</style><div hidden><p>Hidden</p></div><p class=skip>Text</p>';
        $flow = Flow::read($html, new Paper());
        self::assertFalse($flow->needsSectionPlan());
        self::assertNull($flow->withoutAvoidance());
    }

    public function testGeneratedBlockAndTermShareTheSameDescriptionListLabel(): void
    {
        $html = '<style>dt::before {display:block;content:"Item"}</style><dl><dt>Tag<dd>Def</dl>';
        self::assertSame(['Document', ['L', ['LI', ['Lbl', 'P', 'P'], ['LBody', 'P']]]],
            $this->structure(Pdf::html($html)->output(), [3]));
    }

    public function testBlockPropertiesMatchTheWinningDisplayValue(): void
    {
        $css = 'p::before {width:60px;content:"A"} p::after {content:"B"}'
            .'p::before {display:block!important} p:before,p:after {display:inline} span {display:none}';
        $pdf = Pdf::html('<style>'.$css.'</style><p>Text</p>');
        self::assertSame(Pdf::html('<p>A<br>TextB</p>')->output(), $pdf->output());
    }

    public function testGeneratedSidesUseSeparateCounterValues(): void
    {
        $css = 'body {counter-reset:n} h2::before,h2::after {display:block;counter-increment:n;content:counter(n)}'
            .'h2 {bookmark-label:content(before) " " content() " " content(after)}';
        $body = '<h2>First</h2><h2>Second</h2>';
        $this->assertPdfPages($css, $body, ['1First23Second4']);
        $bytes = Pdf::html('<style>'.$css.'</style>'.$body)->output();
        self::assertStringContainsString('/Title <'.bin2hex('1 First 2').'>', $bytes);
        self::assertStringContainsString('/Title <'.bin2hex('3 Second 4').'>', $bytes);
    }

    #[TestWith(['p::before {content:"A";width:20px} p::after {display:block}'])]
    #[TestWith(['p::after {display:block;border:1px solid} p::after {display:inline}'])]
    #[TestWith(['p::before {display:block;string-set:n content()}'])]
    #[TestWith(['p::before {display:block;bookmark-level:1}'])]
    #[TestWith(['p::marker {display:block}'])]
    #[TestWith(['p::before {display:inline list-item}'])]
    #[TestWith(['p::after {content:"S";display:block;list-style-image:url(icon.png)}'])]
    #[TestWith(['p::before {display:block;content:"A"} p::after {display:none;padding:2px}'])]
    public function testRejectsUnsupportedProperties(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p>Text</p>');
    }
}
