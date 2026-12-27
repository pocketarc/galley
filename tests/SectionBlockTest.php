<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class SectionBlockTest extends TestCase
{
    #[TestWith(['sections-and-headings/headings-styles', ['h1', 'h2', 'h3', 'h4', 'h5', 'h6']])]
    #[TestWith(['sections-and-headings/headings-styles', ['article', 'aside', 'hgroup', 'nav', 'section']])]
    #[TestWith(['flow-content-0/search-styles', ['footer', 'header', 'main', 'search']])]
    #[TestWith(['flow-content-0/search-styles', ['address', 'blockquote', 'figure', 'figcaption']])]
    public function testDefaultBlockLayoutFromUpstreamStyleRules(string $file, array $tags): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/html/rendering/non-replaced-elements/'.$file.'.html');
        self::assertIsString($html);
        self::assertSame(1, preg_match('/\n([a-z0-9,\s]+)\{\s*display:\s*block;\s*\}/', $html, $rule));
        $names = array_map('trim', explode(',', $rule[1]));
        self::assertSame($tags, array_values(array_intersect($names, $tags)));

        foreach ($tags as $tag) {
            $input = 'Before<'.$tag.'>Middle</'.$tag.'>After';
            $pages = iterator_to_array(TextLayout::pages(Flow::read($input, new Paper(200, 80, 10))));
            self::assertCount(1, $pages, $tag);
            self::assertSame(['Before', 'Middle', 'After'], array_column($pages[0], 'text'), $tag);
            self::assertSame([10, 10, 10], array_column($pages[0], 'leftPx'), $tag);
            self::assertSame([24, 44, 64], array_column($pages[0], 'baselinePx'), $tag);
        }
    }

    #[TestWith(['main'])]
    #[TestWith(['article'])]
    #[TestWith(['section'])]
    #[TestWith(['aside'])]
    #[TestWith(['nav'])]
    #[TestWith(['header'])]
    #[TestWith(['footer'])]
    #[TestWith(['hgroup'])]
    #[TestWith(['search'])]
    #[TestWith(['blockquote'])]
    #[TestWith(['figure'])]
    #[TestWith(['figcaption'])]
    public function testBlockStylesAndTypeSelectors(string $tag): void
    {
        $css = 'display:block; width:120px; border:2px solid; padding:4px; background:#eef; text-align:right';
        $html = '<style>'.strtoupper($tag).' {'.$css.'}</style>'
            .'<'.$tag.' hidden style="color:navy"><p>Stock</p></'.$tag.'><div>Next</div>';
        $expected = '<div style="'.$css.';color:navy"><p>Stock</p></div><div>Next</div>';
        self::assertSame(Pdf::html($expected)->output(), Pdf::html($html)->output());
    }

    public function testFigureMovesTheQuotationAndItsCaptionTogether(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/quotation-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['Weather report', 'Friday'], array_column($pages[0], 'text'));
        self::assertSame(['Clear at dawn.', 'Station log', 'North Station'], array_column($pages[1], 'text'));
        self::assertSame([34, 10, 10], array_column($pages[1], 'leftPx'));
        self::assertSame([24, 44, 64], array_column($pages[1], 'baselinePx'));
        self::assertSame(['000080', '008000', '000000'], array_column($pages[1], 'color'));
        self::assertSame([Font::Courier, Font::Courier, Font::CourierOblique], array_column($pages[1], 'font'));
        $free = str_replace('break-inside: avoid', 'break-inside: auto', $html);
        $split = iterator_to_array(TextLayout::pages(Flow::read($free, new Paper())));
        self::assertSame(['Weather report', 'Friday', 'Clear at dawn.'], array_column($split[0], 'text'));
        self::assertSame(['Station log', 'North Station'], array_column($split[1], 'text'));
    }

    public function testAddressInheritsWeightAndAllowsUprightText(): void
    {
        $html = '<style>body {font: bold 16px serif} address:last-child {font-style:inherit}</style>'
            .'<address><p>North</p></address><address>South</address>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([Font::TimesBoldItalic, Font::TimesBold], array_column($pages[0], 'font'));
    }

    public function testCitationIsOnlyUsedForSelectorMatching(): void
    {
        $html = '<style>blockquote[cite="Book?a=1&b=2"] {color:navy}</style>'
            .'<figure><figcaption>Log</figcaption><blockquote CITE="Book?a=1&amp;b=2" lang="en" style="padding-left:4px">'
            .'North</blockquote><blockquote cite="book?a=1&amp;b=2">South</blockquote></figure>';
        $expected = '<p>Log</p><p lang="en" style="color:navy;padding-left:4px">North</p><p>South</p>';
        self::assertSame(Pdf::html($expected)->output(), Pdf::html($html)->output());
    }

    public function testElementNamesStayDistinctForSelectorsAndSiblingCounts(): void
    {
        $html = '<style>div {color:red} section:nth-of-type(2) {color:green}'
            .'article[data-region] > header + section {padding-left:10px}</style>'
            .'<article data-region="North"><header>Stock</header><section>A</section>'
            .'<aside>Note</aside><section>B</section><div>C</div></article>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame(['Stock', 'A', 'Note', 'B', 'C'], array_column($pages[0], 'text'));
        self::assertSame(['000000', '000000', '000000', '008000', 'ff0000'], array_column($pages[0], 'color'));
        self::assertSame([48, 58, 48, 48, 48], array_column($pages[0], 'leftPx'));
    }

    public function testFirstVisibleSectionSetsTheNamedPageAndViewport(): void
    {
        $html = '<style>@page {size:1px} @page Report {size:200px 100px; margin:10px}'
            .'main {page:Draft} article {page:Report} section {background:green; width:50vw}</style>'
            .'<main><nav hidden>Notes</nav><article><section>Stock</section></article></main>';
        $flow = Flow::read($html, new Paper());
        self::assertSame('Report', $flow->firstPageName);
        self::assertEquals(new Paper(200, 100, 10), $flow->paper);
        $pages = iterator_to_array(TextLayout::pages($flow));
        self::assertCount(1, $pages);
        self::assertEquals(new Rectangle('008000', 10, 10, 90, 20), $pages[0][0]);
        self::assertSame(['Stock'], array_column($pages[0], 'text'));
    }

    public function testReportHeadersAndFootersStayInTheDocumentFlow(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/section-blocks-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        self::assertEquals(new Rectangle('eeeeff', 10, 20, 180, 20), $pages[0][0]);
        self::assertSame(['eeeeff', '000080', '000080', '008000'], array_column($pages[0], 'color'));
        self::assertSame(['000080', '008000', '000080'], array_column($pages[1], 'color'));
        self::assertSame([10, 22, 10, 22], array_column($pages[0], 'leftPx'));
        self::assertEqualsWithDelta([10, 22, 113.2], array_column($pages[1], 'leftPx'), 0.00001);
        self::assertSame([34, 54, 74], array_column($pages[0], 'baselinePx'));
        self::assertSame([34, 54, 74], array_column($pages[1], 'baselinePx'));

        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(6, substr_count($bytes, '/S /P '));
        self::assertSame(2, preg_match_all('/^stream\n(.*?)endstream$/ms', $bytes, $streams));
        $expected = [
            ['Stock report', 'North', '12 books', 'Page 1'],
            ['South', '7 books', 'Total 19', 'Page 2'],
        ];
        foreach ($expected as $index => $lines) {
            preg_match_all('/<([a-f0-9]*)> Tj/', $streams[1][$index], $text);
            self::assertSame($lines, array_map('hex2bin', $text[1]));
        }

        $continuous = str_replace('article + article { break-before: page; }', '', $html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($continuous, new Paper())));
        self::assertCount(1, $pages);
        self::assertSame(['Stock report', 'North', '12 books', 'South', '7 books', 'Total 19'], array_column($pages[0], 'text'));
    }

    #[TestWith(['<section style="display:inline">Text</section>'])]
    #[TestWith(['<article style="font-size:0px">Text</article>'])]
    #[TestWith(['<aside align="right">Text</aside>'])]
    #[TestWith(['<footer/>'])]
    #[TestWith(['<main><h7>Heading</h7></main>'])]
    #[TestWith(['<nav hidden><a href="home" onclick="">Home</a></nav>'])]
    #[TestWith(['<style>@media screen {sectional {color:navy}}</style>'])]
    #[TestWith(['<style>head {display:block}</style>'])]
    #[TestWith(['<figure cite="book">Text</figure>'])]
    #[TestWith(['<figcaption hidden cite="book">Text</figcaption>'])]
    #[TestWith(['<address href="contact">Text</address>'])]
    #[TestWith(['<blockquote cite="a" CITE="b">Text</blockquote>'])]
    #[TestWith(['<blockquote datetime="2026">Text</blockquote>'])]
    #[TestWith(['<figure><img src="chart.png"></figure>'])]
    public function testUnknownTagsAndUnsupportedStylesStillFail(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($input);
    }
}
