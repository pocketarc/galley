<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\ListSymbol;
use PocketArc\Galley\Font;
use PocketArc\Galley\Layout\Bullet;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class BlockListItemTest extends PaginationTestCase
{
    public function testNumberedHeadingsKeepTheirTagsAndBookmarkText(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/block-list-items-print.html');
        self::assertIsString($html);
        $pages = $this->pages($html, '', '');
        self::assertSame([
            [['Start', 46, 28], ['Pack it', 58, 52]],
            [['well', 10, 28], ['Send', 46, 52]],
        ], $this->lines($pages));
        $markers = array_merge(...array_column(array_merge(...$pages), 'markers'));
        self::assertSame(['A.', '(2)', 'C.'], array_column($markers, 'text'));
        self::assertSame(['000080', '000080', '000080'], array_column($markers, 'color'));

        $pdf = Pdf::html($html)->output();
        $paragraph = ['LI', 'Lbl', ['LBody', 'P']];
        self::assertSame(['Document', ['L',
            ['LI', 'Lbl', ['LBody', 'H2']], $paragraph, $paragraph,
        ]], $this->structure($pdf, [4, 3]));
        self::assertSame(1, substr_count($pdf, '/Title <'));
        self::assertStringContainsString('/Title <'.bin2hex('Start').'>', $pdf);
    }

    public function testHeadingWithNestedListItemsKeepsOneBookmarkAcrossSheets(): void
    {
        $html = '<style>@page {size:160px 40px;margin:0} span {display:list-item;list-style:decimal inside}</style>'
            .'<h2>One<em><span>Two</span><span>Three</span></em>Four</h2>';
        $pdf = Pdf::html($html)->output();
        $item = ['LI', 'Lbl', ['LBody', 'P']];
        self::assertSame(['Document', ['H2', 'P', ['L', $item, $item], 'P']], $this->structure($pdf, [3, 3]));
        self::assertSame(1, substr_count($pdf, '/Title <'));
        self::assertSame(1, preg_match('~(\d+) 0 obj\n<< /Type /StructElem /S /H2 ~', $pdf, $heading));
        self::assertMatchesRegularExpression('~/Title <'.bin2hex('One Two Three Four').'> /Parent \d+ 0 R /SE '
            .$heading[1].' 0 R~', $pdf);
    }

    public function testNumberedSpansCanSupplyTheEntireHeading(): void
    {
        $html = '<style>span {display:list-item;list-style:decimal inside}</style><h1><span>A</span><span>B</span></h1>';
        $pdf = Pdf::html($html)->output();
        self::assertSame(1, substr_count($pdf, '/S /H1 '));
        self::assertSame(1, substr_count($pdf, '/Title <'));
        self::assertStringContainsString('/Title <'.bin2hex('A B').'>', $pdf);
    }

    public function testLabelsPrecedeGroupedContentAndRules(): void
    {
        $html = '<style>blockquote,hr,figure {display:list-item;list-style:decimal inside}</style>'
            .'<blockquote>Quote</blockquote><hr><figure>Image<figcaption>Caption</figcaption></figure>';
        self::assertSame(['Document', ['L',
            ['LI', 'Lbl', ['LBody', ['BlockQuote', 'P']]],
            ['LI', 'Lbl', ['LBody', 'Figure']],
            ['LI', 'Lbl', ['LBody', ['Div', 'P', ['Caption', 'P']]]],
        ]], $this->structure(Pdf::html($html)->output(), [7]));
    }

    #[TestWith(['background:red', ''])]
    #[TestWith(['', 'background:navy;font:20px/8px Courier'])]
    #[TestWith(['background:red;text-decoration:underline', 'background:yellow;text-decoration:overline'])]
    public function testInlineListItemsPaintLikeBlocks(string $parent, string $item): void
    {
        $html = '<em style="'.$parent.'">Before<span style="display:list-item;list-style:none;'.$item.'">'
            .'Text</span>After</em>';
        $reference = str_replace(['<span', '</span>'], ['<div', '</div>'], $html);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['decimal inside', ['Lbl']])]
    #[TestWith(['none', []])]
    public function testListItemBetweenDescriptionGroupsKeepsReadingOrder(string $style, array $labels): void
    {
        $html = '<style>dl > div:nth-child(2) {display:list-item;list-style:'.$style.'}</style>'
            .'<dl><div><dt>A</dt><dd>One</dd></div><div><dt>B</dt><dd>Two</dd></div>'
            .'<div><dt>C</dt><dd>Three</dd></div></dl>';
        $list = ['L', ['LI', 'Lbl', ['LBody', 'P']]];
        $middle = ['L', ['LI', ...$labels, ['LBody', $list]]];
        self::assertSame(['Document', $list, $middle, $list],
            $this->structure(Pdf::html($html)->output(), [6 + count($labels)]));
    }

    public function testListItemInsideATermStaysWithItsDescription(): void
    {
        $html = '<dl><dt><em><span style="display:list-item;list-style:decimal inside">Tag</span></em>'
            .'<dd>Value</dl>';
        $term = ['Lbl', ['L', ['LI', 'Lbl', ['LBody', 'P']]]];
        self::assertSame(['Document', ['L', ['LI', $term, ['LBody', 'P']]]],
            $this->structure(Pdf::html($html)->output(), [3]));
    }

    public function testHtmlAndCssItemsShareTheCounterAndKeepTheirLanguages(): void
    {
        $css = 'ol {list-style:decimal inside} span {display:list-item}';
        $body = '<ol><li>One<span lang=fr>Deux</span><li>Three</ol>';
        $this->assertPdfPages($css, $body, ['1.One2.Deux3.Three']);
        $pdf = Pdf::html('<html lang=en><style>'.$css.'</style>'.$body)->output();
        $item = ['LI', 'Lbl', ['LBody', 'P']];
        self::assertSame(['Document', ['L', ['LI', 'Lbl', ['LBody', 'P', ['L', $item]]], $item]],
            $this->structure($pdf, [6]));
        self::assertMatchesRegularExpression('~/S /Lbl /P \d+ 0 R /Lang \(fr\) /K \[.* /MCID 2 ~', $pdf);
    }

    public function testTheFirstItemCanSetThePageSizeBeforeItsTextWraps(): void
    {
        $html = '<style>span {page:Cover;display:list-item;list-style:decimal inside}'
            .'@page Cover {size:216px 100px;margin:8px}</style><span>Start</span>';
        self::assertEquals([new Paper(216, 100, 8)], Pdf::html($html)->papers);
    }

    public function testDefaultMarkerWithoutListOrGeneratedContent(): void
    {
        [$bullet, $line] = $this->pages('<p style="display:list-item">A</p>', '', '')[0];
        self::assertInstanceOf(Bullet::class, $bullet);
        self::assertSame(ListSymbol::Disc, $bullet->symbol);
        self::assertSame('A', $line->text);
        self::assertSame(48, $line->leftPx);
    }

    public function testDisplayAfterTheCascadeDeterminesWhichItemsCount(): void
    {
        $css = 'body {list-style:decimal inside;counter-reset:reversed(list-item)}'
            .'p,span,h2 {display:list-item} p {display:block!important} .hide {display:none}'
            .'@media screen {span {display:inline}}';
        $body = '<p style="display:list-item">A</p><span>B</span><h2 class=hide>C</h2><span hidden>D</span>';
        $this->assertPdfPages($css, $body, ['A2.B1.D']);
    }

    public function testBlockPropertiesCanPrecedeDisplay(): void
    {
        $css = 'span {width:48px} em {list-style:decimal inside} .x {display:flow list-item block}';
        $pages = $this->pages('<em><span class=x>X XX</span></em>', $css, '');
        self::assertSame([[['X', 76.8, 62], ['XX', 48, 82]]], $this->lines($pages));
        self::assertSame('1.', $pages[0][0]->markers[0]->text);
        self::assertSame(Font::CourierOblique, $pages[0][0]->font);
    }

    #[TestWith(['div', ''])]
    #[TestWith(['div', 'display:none'])]
    #[TestWith(['em', ''])]
    public function testRunningTitleSeparatesBlockListItems(string $parent, string $rule): void
    {
        $css = '@page {@top-center {content:string(label)}} '.$parent.' {string-set:label content();'.$rule.'}'
            .'span {display:list-item;list-style:decimal inside}';
        $pdf = Pdf::html('<style>'.$css.'</style><'.$parent.'>One<span>Two</span>Three</'.$parent.'><p>Body</p>')->output();
        self::assertStringContainsString('<'.bin2hex('One Two Three').'> Tj', $pdf);
    }

    #[TestWith(['span::marker {content:none}'])]
    #[TestWith(['span {list-style:none}'])]
    public function testSuppressedMarkersStillStartBlocks(string $rule): void
    {
        $css = $rule.'span {display:list-item} p::after {content:counter(list-item)}';
        $html = '<p>Before<span>X</span>After</p>';
        $pages = $this->pages($html, $css, '');
        self::assertSame([[['Before', 48, 62], ['X', 48, 82], ['After1', 48, 102]]], $this->lines($pages));
    }

    public function testMarkerRulesIgnoreOrdinaryElementsAndPrecedeGeneratedText(): void
    {
        $css = '::marker {content:counter(list-item) "] "} .step::before {counter-increment:list-item;content:"+"}';
        $html = '<div>Start</div><span class=step style="display:list-item">A</span>'
            .'<span>B</span><p style="display:list-item">C</p>';
        $this->assertPdfPages($css, $html, ['Start1]+AB3]C']);
    }

    public function testNumberingStartsAtOneWithoutAnExplicitReset(): void
    {
        $css = 'html {list-style:decimal inside} h2,p {display:list-item}';
        $this->assertPdfPages($css, '<h2>A</h2><p>B</p><p>C</p>', ['1.A2.B3.C']);
    }

    #[TestWith(['<style>span {display:list-item;width:1px}</style><span style="display:inline">A</span>'])]
    #[TestWith(['<span style="display:list-item;display:none;height:0"></span>'])]
    #[TestWith(['<style>@media screen {span {width:1px}}</style><span>A</span>'])]
    #[TestWith(['<style>p::before {display:inline list-item;content:"x"}</style><p>A</p>'])]
    #[TestWith(['<style>html {display:list-item}</style>'])]
    #[TestWith(['<br style="display:list-item">'])]
    #[TestWith(['<wbr style="display:list-item">'])]
    #[TestWith(['<span style="display:list-item;bookmark-level:1">A</span>'])]
    public function testUnsupportedDisplayAndPropertyCombinations(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }
}
