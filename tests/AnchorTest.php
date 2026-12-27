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

    #[TestWith(['', true])]
    #[TestWith([" \t\r\n\f", true])]
    #[TestWith(['#', true])]
    #[TestWith(['#0', true])]
    #[TestWith(['#missing', true])]
    #[TestWith(['#fees?print', true])]
    #[TestWith(['##fees', true])]
    #[TestWith(["\x01 \t#fees \x1f", true])]
    #[TestWith(["\u{00a0}#fees", false])]
    #[TestWith(['%23fees', false])]
    #[TestWith(['?', false])]
    #[TestWith(['?print#fees', false])]
    #[TestWith(['./#fees', false])]
    #[TestWith(['//example.invalid/#fees', false])]
    #[TestWith(['https://example.invalid/#fees', false])]
    #[TestWith(['about:blank#fees', false])]
    #[TestWith(['mailto:fees@example.invalid', false])]
    public function testLocalLinksMatchEmptyAndFragmentHrefs(string $href, bool $local): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><a id=a></a>');
        $document->getElementById('a')->setAttribute('href', $href);
        self::assertSame($local ? ['a'] : [], self::ids($document, ':LOCAL-link'));
    }

    #[TestWith([':local-link', ['b', 'd', 'f']])]
    #[TestWith(['a:local-link:link', ['b', 'd']])]
    #[TestWith([':any-link:not(:local-link)', ['c']])]
    #[TestWith(['a:not(:local-link)', ['a', 'c', 'g']])]
    #[TestWith([':local-link:visited', []])]
    #[TestWith([':local-link:heading', []])]
    #[TestWith([':is(:local-link, :visited)[href^="#"]', ['d', 'f']])]
    #[TestWith(['p:has(> :local-link)', ['p']])]
    #[TestWith([':local-link + a', ['c']])]
    #[TestWith([':local-link > span', ['e']])]
    #[TestWith([':nth-child(2 of :local-link)', ['d']])]
    #[TestWith([':nth-last-child(2 of :where(:local-link))', ['b']])]
    public function testLocalLinksCombineWithOtherSelectors(string $selector, array $expected): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><link rel=help href="#fees" id=help>'
            .'<p id=p><a id=a name=fees></a><a id=b href></a><a id=c href="/guide"></a>'
            .'<a id=d href="#fees"><span id=e></span></a></p><map><area id=f href="#fees"></map>'
            .'<svg><a id=g href="#fees"></a></svg><span id=h href="#fees"></span>');
        self::assertSame($expected, self::ids($document, $selector));
    }

    public function testLocalLinksRespondToHrefChanges(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/html/semantics/selectors/pseudo-classes/link.html');
        self::assertIsString($html);
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $selector = Selector::parse(':local-link');
        $area = $document->getElementById('link8');
        self::assertSame([], iterator_to_array($selector->elements($document)));
        $area->setAttribute('href', '#fees');
        self::assertSame([$area], iterator_to_array($selector->elements($document)));
        $area->removeAttribute('href');
        self::assertSame([], iterator_to_array($selector->elements($document)));
    }

    public function testLocalLinksKeepClassSpecificity(): void
    {
        self::assertSame([0, 0, 1, 1], Selector::parse('a:local-link')->specificity);
        self::assertSame([0, 0, 0, 1], Selector::parse('a:where(:local-link)')->specificity);
        self::assertSame([0, 0, 2, 2], Selector::parse('a:link:not(:local-link)::after')->specificity);
        $rules = '<style>a:local-link{color:green}a{color:red}a:where(:local-link){color:blue}</style>';
        $link = '<a href="#fees">Fees</a>';
        self::assertSame(Pdf::html('<style>a{color:green}</style>'.$link)->output(), Pdf::html($rules.$link)->output());
    }

    public function testPrintedPageNumbersAndAddressesMatchReference(): void
    {
        $input = file_get_contents(__DIR__.'/../proof/fixtures/local-link-print.html');
        $reference = file_get_contents(__DIR__.'/../proof/fixtures/local-link-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        $pdf = Pdf::html($input);
        self::assertCount(2, $pdf->papers);
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
    }

    #[TestWith([':local-link()'])]
    #[TestWith([':local-link(0)'])]
    #[TestWith([':local-link(1)'])]
    #[TestWith([':local-links'])]
    #[TestWith(['::local-link'])]
    public function testInvalidLocalLinkSelectorsAreRejected(string $selector): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>a'.$selector.'{color:red}</style><a href>Index</a>');
    }

    #[TestWith([' &#35;f&#9;e&#10;es ', 'Fees'])]
    #[TestWith(['#%66ees', 'Fees'])]
    #[TestWith(['#missing', ''])]
    #[TestWith(['#', ''])]
    #[TestWith(['', ''])]
    public function testLocalLinksUseCrossReferenceUrlRules(string $href, string $text): void
    {
        $rules = 'a:local-link::after{content:"[" target-text(attr(href)) "]"}';
        $html = '<a href="'.$href.'">See</a><p><a name=fees>Fees</a></p>';
        $this->assertPdfPages($rules, $html, ['See['.$text.']Fees']);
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
