<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class HeadingTest extends TestCase
{
    #[TestWith([Font::Courier])]
    #[TestWith([Font::TimesRoman])]
    public function testHeadingLevelsFollowTheElementNamesInReadingOrder(Font $font): void
    {
        $html = '<title>Order 17</title><main><hgroup><H1>Order</H1><p>17</p></hgroup>'
            .'<section><h2>Books</h2><h3>Fiction</h3><h4>Series</h4><h5>Volume</h5>'
            .'<h6>Chapter</h6><p>One</p></section><article><h1>Returns</h1></article></main>';
        $pdf = Pdf::html($html, font: $font)->output();
        $roles = ['H1', 'P', 'H2', 'H3', 'H4', 'H5', 'H6', 'P', 'H1'];
        preg_match_all('~/(\w+) << /MCID (\d+) >> BDC~', $pdf, $marked);
        self::assertSame($roles, $marked[1]);
        self::assertSame(range(0, 8), array_map('intval', $marked[2]));
        preg_match_all('~/Type /StructElem /S /(\w+) /P 5 0 R~', $pdf, $elements);
        self::assertSame($roles, $elements[1]);
        preg_match_all('/<([0-9a-f]+)> Tj/', $pdf, $runs);
        self::assertSame(['Order', '17', 'Books', 'Fiction', 'Series', 'Volume', 'Chapter', 'One', 'Returns'],
            array_map('hex2bin', $runs[1]));
    }

    public function testHeadingKeepsOneTagWhenItsTextRewrapsOnAWiderPage(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/headings-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['Stock', 'BOOKS AND'], array_column($pages[0], 'text'));
        self::assertSame(['OFFICE SUPPLIES', '14 boxes'], array_column($pages[1], 'text'));
        self::assertEquals([22, 22], array_column(array_slice($pages[0], 1), 'leftPx'));
        self::assertEquals([22, 10], array_column($pages[1], 'leftPx'));

        $document = Pdf::html($html);
        self::assertSame([140, 212], array_column($document->papers, 'widthPx'));
        $pdf = $document->output();
        preg_match_all('~^(\d+) 0 obj\n(.+?)\nendobj~ms', $pdf, $matches);
        $objects = array_combine($matches[1], $matches[2]);
        self::assertSame(1, preg_match('~/S /Document /P \d+ 0 R /K \[(\d+) 0 R (\d+) 0 R (\d+) 0 R\]~', $pdf, $kids));
        [, $first, $second, $paragraph] = $kids;
        self::assertStringContainsString('/S /H1 ', $objects[$first]);
        self::assertStringContainsString('/S /H2 ', $objects[$second]);
        self::assertStringContainsString('/S /P ', $objects[$paragraph]);
        self::assertStringContainsString("/Nums [0 [{$first} 0 R {$second} 0 R] 1 [{$second} 0 R {$paragraph} 0 R]]", $pdf);
        self::assertSame(2, preg_match_all('~/Type /MCR /Pg (\d+) 0 R /MCID (\d+)~', $objects[$second], $parts));
        self::assertSame(['1', '0'], $parts[2]);
        foreach ($parts[1] as $index => $page) {
            self::assertStringContainsString("/StructParents {$index} ", $objects[$page]);
            self::assertSame(1, preg_match('~/Contents (\d+) 0 R~', $objects[$page], $stream));
            self::assertStringContainsString("/H2 << /MCID {$parts[2][$index]} >> BDC", $objects[$stream[1]]);
        }
    }

    public function testHiddenAndEmptyHeadingsHaveNoTagsAndBreaksKeepTheVisibleHeadingTogether(): void
    {
        $html = '<style>h3:nth-of-type(2) {display:block; white-space:pre-line}</style>'
            .'<h1 hidden>Draft</h1><h2 style="padding:2px"> </h2><section hidden><h4>Notes</h4></section>'
            .'<h3 style="display:none">Copy</h3><h3 hidden>Stock<br>North'."\n".'<span>South</span></h3>';
        $pdf = Pdf::html($html)->output();
        self::assertSame(1, substr_count($pdf, '/Type /MCR '));
        self::assertSame(1, substr_count($pdf, '/S /H3 '));
        self::assertStringContainsString('/H3 << /MCID 0 >> BDC', $pdf);
        preg_match_all('/<([0-9a-f]+)> Tj/', $pdf, $runs);
        self::assertSame(['Stock ', 'North ', 'South'], array_map('hex2bin', $runs[1]));
    }

    public function testNamedPageAndMarginLabelDoNotChangeTheHeadingLevel(): void
    {
        $html = '<style>@page Cover {size:200px 80px; margin:20px; @top-center {content:"Stock"}}'
            .'h2 {page:Cover}</style><h2>Order</h2><p>Books</p>';
        $pdf = Pdf::html($html);
        self::assertSame([200, 816], array_column($pdf->papers, 'widthPx'));
        self::assertSame(1, substr_count($pdf->output(), '/S /H2 '));
        self::assertSame(1, substr_count($pdf->output(), '/S /P '));
        self::assertSame(1, substr_count($pdf->output(), '/Artifact << /Type /Pagination >> BDC'));
    }

    #[TestWith(['<h1><br></h1>'])]
    #[TestWith(["<h2 style=\"white-space:pre-line\">\n</h2>"])]
    #[TestWith(['<p><br></p>'])]
    #[TestWith(["<p style=\"white-space:pre-line\">\n</p>"])]
    public function testBlankBlocksReserveSpaceWithoutAddingTags(string $block): void
    {
        $pdf = Pdf::html($block.'<p>B</p>')->output();
        self::assertStringNotContainsString('/S /H', $pdf);
        self::assertSame(1, substr_count($pdf, '/S /P '));
        self::assertSame(1, substr_count($pdf, '/Type /MCR '));
        self::assertStringContainsString('/P << /MCID 0 >> BDC', $pdf);
        self::assertMatchesRegularExpression('~/Nums \[0 \[\d+ 0 R\]\]~', $pdf);
        self::assertStringContainsString('36.00 730.50 Tm', $pdf);
    }

    #[TestWith(['h1', 'H1'])]
    #[TestWith(['p', 'P'])]
    public function testAnEmptyFirstPageDoesNotBecomePartOfTheTag(string $element, string $role): void
    {
        $pdf = Pdf::html("<{$element}><br>Stock</{$element}>", new Paper(120, 20, 0));
        self::assertCount(2, $pdf->papers);
        self::assertStringContainsString('/Nums [0 [] 1 [', $pdf->output());
        self::assertSame(1, substr_count($pdf->output(), '/Type /MCR '));
        self::assertSame(1, substr_count($pdf->output(), "/S /{$role} "));
    }

    #[TestWith(['<h2>A<div>B</div>C</h2>'])]
    #[TestWith(['<h2><div>B</div></h2>'])]
    #[TestWith(['<h6><span><section>B</section></span></h6>'])]
    #[TestWith(['<h1>A<h2>B</h2>C</h1>'])]
    #[TestWith(['<H1 hidden>Draft<h2>Secret</h2>Tail</H1>'])]
    #[TestWith(['<h3 hidden>Draft<h3>Secret</h3></h3>'])]
    public function testBlockDescendantsOfHeadingsAreRejected(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }

    public function testHeadingMarkupInCommentsAndAttributesIsNotParsedAsAHeading(): void
    {
        $pdf = Pdf::html('<h1><!-- <h2> --><span title="<h2>">A</span></h1><h2>B</h2>')->output();
        self::assertSame(1, substr_count($pdf, '/S /H1 '));
        self::assertSame(1, substr_count($pdf, '/S /H2 '));
    }

    #[TestWith(['<h2><br></h2>'])]
    #[TestWith(['<p><br></p>'])]
    public function testBlankBlocksDoNotCountTowardsThePageTagLimit(string $block): void
    {
        $html = '<style>html {font-size:1px}</style>'.str_repeat($block, 8191).'<p>B</p>';
        $pdf = Pdf::html($html, new Paper(100, 19200, 0));
        self::assertCount(1, $pdf->papers);
        self::assertSame(1, substr_count($pdf->output(), '/Type /MCR '));
    }

    #[TestWith(['<h2>A</h2><p>B</p>'])]
    #[TestWith(['<h2>A</h2><hr>'])]
    public function testHeadingsParagraphsAndRulesShareThePageTagLimit(string $pair): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('8,191 paragraph, heading, list label and horizontal rule tags');
        Pdf::html('<style>html {font-size:1px}</style>'.str_repeat($pair, 4096),
            new Paper(100, 19200, 0));
    }

    #[TestWith(['<h1/>'])]
    #[TestWith(['<h2 align="center">Stock</h2>'])]
    #[TestWith(['<h3 style="display:inline">Stock</h3>'])]
    #[TestWith(['<h4 style="font-size:18">Stock</h4>'])]
    #[TestWith(['<h5 hidden><a>Stock</a></h5>'])]
    #[TestWith(['<style>h0 {color:navy}</style>'])]
    #[TestWith(['<style>h10 {color:navy}</style>'])]
    public function testUnsupportedMarkupAndStylesStillFail(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }
}
