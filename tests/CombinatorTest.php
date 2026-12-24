<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\HTMLDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Selector;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class CombinatorTest extends TestCase
{
    #[TestWith(['child', [['before', 'after', 'last', 'tail'], ['c']]])]
    #[TestWith(['descendant', [['a', 'b', 'c', 'd'], ['b', 'c'], null]])]
    #[TestWith(['sibling', [['d', 'after', 'tail'], ['after'], ['d', 'after', 'last', 'tail']]])]
    #[TestWith(['universal', [
        ['root', 'head', 'body', 'before', 'group', 'a', 'middle', 'b', 'deep', 'c', 'd', 'after', 'last', 'other', 'tail'],
        ['a', 'b', 'c'],
        ['a', 'b', 'c'],
    ]])]
    public function testUpstreamSelectorsWithSupportedElementNames(string $file, array $expected): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/selectors/parsing/parse-'.$file.'.html');
        self::assertIsString($html);
        preg_match_all("/test_valid_selector\\('([^']+)'/", $html, $matches);
        self::assertCount(count($expected), $matches[1]);

        $document = HTMLDocument::createFromString('<!doctype html><html id=root><head id=head></head><body id=body>'
            .'<p id=before></p><div id=group class=opener><p id=a></p>'
            .'<div id=middle><p id=b></p><div id=deep><p id=c></p></div></div><p id=d></p></div>'
            .'<p id=after></p><p id=last></p><div id=other></div><p id=tail></p></body></html>');

        $tags = ['ol' => 'div', 'li' => 'div', 'math' => 'div', 'h1' => 'div', 'em' => 'p', 'h2' => 'p', 'pre' => 'p'];
        foreach ($matches[1] as $index => $input) {
            $selector = strtr($input, $tags);
            if ($expected[$index] === null) {
                self::assertSame('div p *[href]', $selector);
                $this->expectException(InvalidArgumentException::class);
                Selector::parse($selector);
                return;
            }
            $elements = iterator_to_array(Selector::parse($selector)->elements($document));
            self::assertSame($expected[$index], array_column($elements, 'id'), $input);
        }
    }

    #[TestWith(['div p'])]
    #[TestWith(['p:nth-child(n)'])]
    public function testCollectingNestedMatchesPreservesEveryElementInOrder(string $selector): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><div><p id=a>A</p>'
            .'<div><p id=b>B</p></div><p id=c>C</p></div>');
        $elements = iterator_to_array(Selector::parse($selector)->elements($document));
        self::assertSame([0, 1, 2], array_keys($elements));
        self::assertSame(['a', 'b', 'c'], array_column($elements, 'id'));
    }

    #[TestWith([':root > body > .order > p', ['a', 'd', 'e']])]
    #[TestWith(['div.order p', ['a', 'b', 'c', 'd', 'e']])]
    #[TestWith(['.order * p', ['b', 'c']])]
    #[TestWith(['div.order > * > p', ['b', 'c']])]
    #[TestWith(['div:first-child > p:last-child', ['e']])]
    #[TestWith(['div > :nth-child(2) p:nth-last-of-type(2)', ['b']])]
    #[TestWith(['.order>p:nth-child(2n + 1)+p', ['e']])]
    #[TestWith(['div>p:first-child~p:last-of-type', ['c', 'e']])]
    #[TestWith(['.order > div + p', ['d']])]
    #[TestWith(['.order > div ~ p', ['d', 'e']])]
    #[TestWith(['.order > p + p', ['e']])]
    #[TestWith(['.order > p ~ p', ['d', 'e']])]
    #[TestWith(['.order p + p', ['c', 'e']])]
    #[TestWith(['.order > p + div p + p', ['c']])]
    #[TestWith(['p ~ div > p ~ p', ['c']])]
    #[TestWith(['div div p', ['b', 'c']])]
    #[TestWith(['div > div > div p', []])]
    #[TestWith(['.order+p', ['f']])]
    #[TestWith(['.order > p ~ #f', []])]
    public function testEachElementMatchesOnceInDocumentOrder(string $selector, array $expected): void
    {
        $html = '<!doctype html><div class=order><p id=a>A</p><div style="display:none">'
            .'<p id=b>B</p>text<!-- comment --><p id=c>C</p></div>'
            .'<p id=d>D</p><p id=e>E</p></div><p id=f>F</p>';
        $document = HTMLDocument::createFromString($html);
        $ids = [];
        foreach (Selector::parse($selector)->elements($document) as $element) {
            $ids[] = $element->id;
        }
        self::assertSame($expected, $ids);
    }

    public function testSpecificityCountsEachComponentAndIgnoresCombinatorsAndStars(): void
    {
        self::assertSame([0, 2, 4, 3], Selector::parse(':root body#page > *.order div:first-child ~ p#item.note')->specificity);
        self::assertSame([0, 0, 0, 0], Selector::parse('* > * + * ~ * *')->specificity);
        $html = '<style>body div > p {color:green} div p {color:red}'
            .'.order > p {text-align:right} body div p {text-align:center}'
            .'#page p, .order > div {padding-left:10px} p.note {padding-left:4px}</style>'
            .'<body id=page><div class=order><p class=note>X</p></div>';
        $expected = '<p style="color:green;text-align:right;padding-left:10px">X</p>';
        self::assertSame(Pdf::html($expected)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['div/**/ .note'])]
    #[TestWith(['div /**/.note'])]
    #[TestWith(['div/* hidden > */ >/**/p.note'])]
    #[TestWith([':root/**/>body>div p:first-child'])]
    #[TestWith(["div\f.note"])]
    #[TestWith(["div\t/*a*/\r\np"])]
    #[TestWith(['DIV :first-of-type'])]
    #[TestWith(['div p:nth-child(2n/**/+/**/1)'])]
    public function testOnlyActualWhitespaceSeparatesDescendants(string $selector): void
    {
        $html = '<style>/*start*/ @media print { div.note {color:red}'
            .'span.unused, '.$selector.'/**/ {color:navy} }</style>'
            .'<div><p class=note>X</p></div><p class=note>Y</p>';
        self::assertSame(Pdf::html('<p style="color:navy">X</p><p>Y</p>')->output(), Pdf::html($html)->output());
    }

    public function testHiddenElementsStillSeparateSiblingsAndMatchAncestorSelectors(): void
    {
        $html = '<style>div > .skip {display:none} p + p {color:red} .skip + p {color:navy}'
            .'p:nth-child(2) .note {display:none}</style>'
            .'<div><p>A</p><p class=skip>B</p><p>C</p></div>'
            .'<p>D<span class=note>E</span></p>';
        self::assertSame(Pdf::html('<p>A</p><p style="color:navy">C</p><p>D</p>')->output(), Pdf::html($html)->output());
    }

    public function testStandaloneUniversalSelectorIncludesTheImplicitHead(): void
    {
        $html = '<p>Order</p><span>Note</span><div>Books</div>';
        self::assertSame(Pdf::html('')->output(), Pdf::html('<style>body > * {display:none}</style>'.$html)->output());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported CSS property on <head>: display.');
        Pdf::html('<style>* {display:none}</style>'.$html);
    }

    public function testOnlyTheSubjectNeedsToSupportThePropertyEvenInsideInactiveRules(): void
    {
        $html = '<style>@media screen { p + span > br {color:green} }</style>'
            .'<p>A</p><span style="display:none"><br></span>';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported CSS property on <br>: color.');
        Pdf::html($html);
    }

    #[TestWith(['> p'])]
    #[TestWith(['p +'])]
    #[TestWith(['div > ~ p'])]
    #[TestWith(['div+/**/>p'])]
    #[TestWith(['div || p'])]
    #[TestWith(['div, + p'])]
    #[TestWith(['.x/**/div'])]
    #[TestWith(['p/**/p'])]
    #[TestWith(['div*/**/p'])]
    #[TestWith(['div > :nth-child(2n +)'])]
    #[TestWith(["div\vp"])]
    public function testMalformedSelectorsFailEvenInInactiveRules(string $selector): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">'.$selector.' { display:none }</style>');
    }

    public function testTheOrderKeepsItsSiblingStylesAcrossThePageBreak(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/combinators-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['Order 17', 'Books', 'Ink'], array_column($pages[0], 'text'));
        self::assertSame(['Total 42', 'Paid in full'], array_column($pages[1], 'text'));
        self::assertEquals(new Rectangle('eeeeff', 10, 30, 160, 20), $pages[0][1]);
        self::assertSame(['000000', 'eeeeff', '000080', '000000'], array_column($pages[0], 'color'));
        self::assertSame(['000080', '000000'], array_column($pages[1], 'color'));
        self::assertSame([22, 10, 22, 10], array_column($pages[0], 'leftPx'));
        self::assertSame([22, 10], array_column($pages[1], 'leftPx'));
    }
}
