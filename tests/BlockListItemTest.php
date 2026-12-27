<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\ListSymbol;
use PocketArc\Galley\Font;
use PocketArc\Galley\Layout\Bullet;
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
        self::assertSame(1, substr_count($pdf, '/S /H2 '));
        self::assertSame(2, substr_count($pdf, '/S /P '));
        self::assertStringContainsString('/Title <'.bin2hex('Start').'>', $pdf);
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

    public function testRunningTitleSeparatesBlockListItems(): void
    {
        $css = '@page {@top-center {content:string(label)}} div {string-set:label content()}'
            .'span {display:list-item;list-style:decimal inside}';
        $pdf = Pdf::html('<style>'.$css.'</style><div>One<span>Two</span>Three</div>')->output();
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
