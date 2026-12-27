<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\HTMLDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Selector;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Pdf;

final class AnchorTest extends PaginationTestCase
{
    private static function ids(HTMLDocument $document, string $selector): array
    {
        return array_column(iterator_to_array(Selector::parse($selector)->elements($document)), 'id');
    }

    public function testUpstreamHyperlinkSelectors(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/html/semantics/selectors/pseudo-classes/link.html');
        self::assertIsString($html);
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        self::assertSame(['link7', 'link8', 'link10'], self::ids($document, ':link'));
        self::assertSame(['link7', 'link8', 'link10'], self::ids($document, ':any-link'));
        self::assertSame([], self::ids($document, ':visited'));

        $directory = __DIR__.'/../proof/wpt/css/selectors/invalidation/';
        $html = file_get_contents($directory.'any-link-pseudo.html');
        self::assertIsString($html);
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        self::assertSame([], self::ids($document, '#link:any-link'));
        $document->getElementById('link')->setAttribute('href', 'not-visited.html');
        self::assertSame(['link'], self::ids($document, '#link:any-link'));

        $html = file_get_contents($directory.'any-link-attribute-removal.html');
        self::assertIsString($html);
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $selector = Selector::parse(':any-link + span');
        self::assertSame([$document->querySelector('span')], iterator_to_array($selector->elements($document)));
        $document->querySelector('a')->removeAttribute('href');
        self::assertSame([], iterator_to_array($selector->elements($document)));
    }

    #[TestWith([':LINK', ['b', 'c']])]
    #[TestWith(['a:any-LINK:link', ['b', 'c']])]
    #[TestWith([':link[href=""]', ['b']])]
    #[TestWith([':visited', []])]
    #[TestWith([':visited:link', []])]
    #[TestWith([':any-link:heading', []])]
    #[TestWith([':heading(1):link', []])]
    #[TestWith(['p > a:not(:visited)', ['a', 'b', 'c']])]
    #[TestWith(['p > a:not(:any-link)', ['a']])]
    #[TestWith(['p > :not(:link):not(:visited)', ['a']])]
    #[TestWith(['p:has(> :link)', ['p']])]
    #[TestWith([':is(:link, :visited)', ['b', 'c']])]
    #[TestWith([':nth-child(2 of :any-link)', ['c']])]
    public function testLinksMatchOnlyWhenHrefIsPresent(string $selector, array $expected): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><link rel=help href="/guide" id=help>'
            .'<p id=p><a id=a>Notes</a><a id=b href>Index</a><a id=c href="#terms">Terms</a></p>'
            .'<svg><a id=d href="/guide"></a></svg>');
        self::assertSame($expected, self::ids($document, $selector));
    }

    public function testPrintedLinksMatchExplicitStylesAndDestinations(): void
    {
        $input = file_get_contents(__DIR__.'/../proof/fixtures/anchors-print.html');
        $reference = file_get_contents(__DIR__.'/../proof/fixtures/anchors-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($input)->output());
        $html = '<style>a:link::after {content:" (" attr(href) ")"}</style>'
            .'<a href="/guide?a=1&amp;b=2">Guide</a>';
        $this->assertPdfPages('', $html, ['Guide (/guide?a=1&b=2)']);
    }

    public function testLinkTextWrapsAcrossSheets(): void
    {
        $pages = $this->pages('<a href="/guide">Guide</a>', 'body {font:20px/25px Courier;overflow-wrap:anywhere}',
            '@page {size:36px 25px;margin:0}');
        self::assertSame([[['Gui', 0, 18]], [['de', 0, 18]]], $this->lines($pages));
        foreach ([36, 24] as $index => $width) {
            $line = $pages[$index][0];
            self::assertSame('0000ff', $line->color);
            self::assertEquals(['underline' => [new Rectangle('0000ff', 0, 20, $width, 1)]], $line->decorations());
        }
    }

    public function testAnchorAttributesDoNotCreatePdfActions(): void
    {
        $html = '<nav><a href="https://example.invalid/guide" target="_blank" download="guide.pdf"'
            .' ping="/ping" rel="help" hreflang="en" type="application/pdf" referrerpolicy="no-referrer">Guide</a></nav>';
        $pdf = Pdf::html($html)->output();
        self::assertSame(Pdf::html('<nav><span style="color:blue;text-decoration:underline">Guide</span></nav>')->output(), $pdf);
        foreach (['/Annots', '/URI', 'example.invalid', '/ping'] as $needle) {
            self::assertStringNotContainsString($needle, $pdf);
        }
    }

    public function testLinkStylesFollowTheCascade(): void
    {
        self::assertSame([0, 0, 1, 1], Selector::parse('a:visited')->specificity);
        self::assertSame([0, 0, 1, 2], Selector::parse('a:link::after')->specificity);
        self::assertSame([0, 0, 0, 1], Selector::parse('a:where(:any-link)')->specificity);
        $html = '<style>p{color:navy} a:link{color:inherit;text-decoration:none} a{color:red}'
            .'a:visited{color:green!important}</style><p><a href>Index</a></p>';
        self::assertSame(Pdf::html('<p style="color:navy">Index</p>')->output(), Pdf::html($html)->output());
    }

    #[TestWith(['<a>Notes</a>', 'Notes'])]
    #[TestWith(['<a hidden href>Notes</a>', ''])]
    #[TestWith(['<A HREF="">Index</A>', '<u style="color:blue">Index</u>'])]
    #[TestWith(['<a href="#terms"><b>Terms</b> <i>Notes</i></a>', '<u style="color:blue"><b>Terms</b> <i>Notes</i></u>'])]
    #[TestWith(['<a href style="display:block">Print</a>', '<span style="display:block;color:blue;text-decoration:underline">Print</span>'])]
    #[TestWith(['<a href style="color:green;text-decoration:initial">Rates</a>', '<span style="color:green">Rates</span>'])]
    public function testLinksKeepTheirFormattingAroundNestedText(string $input, string $reference): void
    {
        self::assertSame(Pdf::html('A'.$reference.'Z')->output(), Pdf::html('A'.$input.'Z')->output());
    }

    #[TestWith(['<a href="" HREF>Guide</a>'])]
    #[TestWith(['<a href="x" />'])]
    #[TestWith(['<a hidden onclick="">Guide</a>'])]
    #[TestWith(['<area href="/guide">'])]
    #[TestWith(['<style>a:link() {color:red}</style>'])]
    #[TestWith(['<style>a:any-linkage {color:red}</style>'])]
    #[TestWith(['<style>a:visited(url) {color:red}</style>'])]
    public function testInvalidAnchorMarkupAndSelectorsFail(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }
}
