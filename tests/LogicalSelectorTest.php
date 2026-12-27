<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\HTMLDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Selector;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class LogicalSelectorTest extends TestCase
{
    #[TestWith(['a,b', 'a\,b'])]
    #[TestWith(['a)b', 'a\)b'])]
    #[TestWith(['a]b', 'a\]b'])]
    #[TestWith(['a{b', 'a\{b'])]
    #[TestWith(['a}b', 'a\}b'])]
    #[TestWith(['a;b', 'a\;b'])]
    #[TestWith(['a"b', 'a\"b'])]
    #[TestWith(['a\\b', 'a\\\\b'])]
    #[TestWith(['a/*b', 'a\/\*b'])]
    public function testEscapedDelimitersStayInsideNames(string $name, string $escaped): void
    {
        $selector = ':is(.'.$escaped.', .unused)';
        $css = '@supports selector('.$selector.') {'.$selector.', #absent {color:navy}}';
        $body = '<p class="'.htmlspecialchars($name).'">X</p><p>Y</p>';
        self::assertSame(Pdf::html('<p style="color:navy">X</p><p>Y</p>')->output(),
            Pdf::html('<style>'.$css.'</style>'.$body)->output());
    }

    #[TestWith([':is(#outer > p, p + p, .item)', ['a', 'b', 'c', 'd']])]
    #[TestWith(['p:where(:not(#outer > p), #a)', ['a', 'c', 'e']])]
    #[TestWith(['p:not(#outer > p, #outer + p)', ['c']])]
    #[TestWith(['p:not(:not(:is(.item, #e)))', ['a', 'c', 'e']])]
    #[TestWith([':is(#outer > .missing, .missing > p)', []])]
    #[TestWith([':is(p + #d, #e + p, .missing ~ p)', []])]
    #[TestWith([':where(#a + p, #b ~ div) + :is(div, #d)', ['inner', 'd']])]
    #[TestWith([':is(#a ~ :where(div, p)) > :not(#b + p)', ['c']])]
    #[TestWith([':not(div div, #e) p', ['a', 'b', 'c', 'd', 'e']])]
    #[TestWith(['p:is(:nth-last-child(1), :nth-last-of-type(2))', ['b', 'c', 'd', 'e']])]
    #[TestWith([':where(:root) > body > :is(div:first-child, p:last-child)', ['outer', 'e']])]
    #[TestWith(['p:IS( /**/ #a, [hidden] /**/):nOt(.item) ~ p', ['d']])]
    #[TestWith(['p/**/:is(.item, [hidden])/**/:where(:only-child, :first-child)', ['a', 'c']])]
    #[TestWith([':is()', []])]
    #[TestWith([':where(/**/)', []])]
    #[TestWith([':is(,p)', ['a', 'b', 'c', 'd', 'e']])]
    #[TestWith([':is(p,,div)', ['outer', 'a', 'b', 'inner', 'c', 'd', 'e']])]
    #[TestWith([':where(.x,)', []])]
    #[TestWith(['p:is(.a:not(.b, ))', []])]
    #[TestWith(['p:where(.a, div/**/p)', []])]
    #[TestWith([':is(p, :hovered)', ['a', 'b', 'c', 'd', 'e']])]
    #[TestWith([':where(p, ::before)', ['a', 'b', 'c', 'd', 'e']])]
    #[TestWith([':where(p, unknown)', ['a', 'b', 'c', 'd', 'e']])]
    #[TestWith(['p:is(:not(:has(.x:has(.y))))', []])]
    #[TestWith(['p:where([title="(,)"], :not(.x), :unknown)', ['a', 'b', 'c', 'd', 'e']])]
    #[TestWith(['p:not(:is(, :unknown))', ['a', 'b', 'c', 'd', 'e']])]
    #[TestWith(['p:is([data-x=oops, #d], #a)', ['a']])]
    #[TestWith(['p:where(:unknown(#a, #d), #c)', ['c']])]
    #[TestWith(['p:is(.bad\,#a, #b)', ['b']])]
    #[TestWith(['p:is(.bad\), #e)', ['e']])]
    #[TestWith([':is(.item:has(+ :unknown), #b + div > p)', ['c']])]
    #[TestWith([':is(#a + p:unknown, #b + div)', ['inner']])]
    #[TestWith(['p:nth-child(1 of :is(:unsupported, p))', ['a', 'c', 'e']])]
    #[TestWith([':is(p:last-child:bad, #a, p:last-child)', ['a', 'c', 'd', 'e']])]
    #[TestWith([':is(:dir(rtl), :dir(ltr)#b, :dir(ltr)#e)', ['b', 'e']])]
    #[TestWith([':is(p:nth-child(2 of p), p:nth-last-child(1 of p))', ['b', 'c', 'd', 'e']])]
    #[TestWith(['p:not(*)', []])]
    public function testBranchesMatchOnceInDocumentOrder(string $source, array $expected): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><div id=outer><p class=item id=a>A</p>'
            .'<p hidden id=b>B</p><!-- comment --><div id=inner><p class=item id=c>C</p></div>'
            .'<p id=d>D</p></div><p id=e>E</p>');
        $selector = Selector::parse($source);
        self::assertSame($expected, array_column(iterator_to_array($selector->elements($document)), 'id'));
    }

    #[TestWith([':where(#a.b, :not(#b) > p)', [0, 0, 0, 0]])]
    #[TestWith(['p:is(*, :where(#a))', [0, 0, 0, 1]])]
    #[TestWith(['p:is(.paid, #x#y:unknown)', [0, 0, 1, 1]])]
    #[TestWith([':is(#a .x:bad, .ok, :where(#a))', [0, 0, 1, 0]])]
    #[TestWith(['p:where(#x, :invalid)', [0, 0, 0, 1]])]
    #[TestWith([':is(,,::before, :unknown)', [0, 0, 0, 0]])]
    #[TestWith([':is(#a, .x.y > p)', [0, 1, 0, 0]])]
    #[TestWith(['p:not(.x, .y):is(article p, main > div > p)', [0, 0, 1, 4]])]
    #[TestWith([':is(:not(span, #a.b), #b p):where(#x).item', [0, 1, 2, 0]])]
    #[TestWith([':root > body #a:not(p[title="#,.()"], .x.y):where(#b) > p:only-child', [0, 1, 4, 2]])]
    #[TestWith([':not(:not(section.note + p#total), #x):not(#y)', [0, 2, 1, 2]])]
    public function testSpecificity(string $source, array $expected): void
    {
        self::assertSame($expected, Selector::parse($source)->specificity);
    }

    public function testOuterListUsesOnlyMatchingSelectorsAndIgnoresQuotedDelimiters(): void
    {
        $css = '<style>@media print {#other, p:where(.note, #missing) {color:red}'
            .'p.note {color:navy} p:is([title="a),#b("],:not(.note, #b)), #c {padding-left:12px}'
            .'p:is(.note,#missing) {background:yellow} p.note {background:green}}</style>';
        $html = '<p class=note title="a),#b(">A</p><p id=b>B</p><p id=c>C</p>';
        $expected = '<p style="color:navy; padding-left:12px; background:yellow">A</p><p>B</p>'
            .'<p style="padding-left:12px">C</p>';
        self::assertSame(Pdf::html($expected)->output(), Pdf::html($css.$html)->output());
    }

    public function testHiddenSiblingsCanSelectTheFirstVisiblePage(): void
    {
        $html = '<style>@page {size:1px} @page Cover {size:200px 100px; margin:10px}'
            .'article:is([hidden] + article, #extra):not(.draft) {page:Cover}</style>'
            .'<article hidden>Notes</article><article>Cover</article>';
        $pdf = Pdf::html($html);
        self::assertEquals([new Paper(200, 100, 10)], $pdf->papers);
        self::assertSame(Pdf::html('Cover', new Paper(200, 100, 10))->output(), $pdf->output());
    }

    public function testInactiveRulesValidatePropertiesOnlyOnTheMatchingElements(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported CSS property on <span>: width.');
        Pdf::html('<style media="screen">:is(p, div > span) {width:20px}</style><div><span>A</span></div>');
    }

    #[TestWith([':is([title, #a)'])]
    #[TestWith([':where(p], div)'])]
    #[TestWith([':is(.foo, :unknown(]), p)'])]
    #[TestWith([':is(.a, :is(.b)'])]
    #[TestWith([':not(:unknown, p)'])]
    #[TestWith([':not(p,)'])]
    #[TestWith([':is(p), :unknown'])]
    #[TestWith([':is(.bad, #x) +'])]
    #[TestWith([':not(> p)'])]
    #[TestWith([':not(p + )'])]
    #[TestWith(['p:is (.x)'])]
    #[TestWith(['p:is/**/(.x)'])]
    #[TestWith(['p:is(.x)div'])]
    #[TestWith(['p:is(.x))'])]
    #[TestWith(['p:where(:is(.x)'])]
    public function testUnsupportedEntriesFailEvenInInactiveRules(string $source): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported CSS selector');
        Pdf::html('<style media="screen">article, '.$source.' {color:navy}</style>');
    }

    public function testInvalidAlternativesCannotChangeTheCascade(): void
    {
        $style = '<style>p:is(.paid, #x#y:bad) {color: red} p.paid {color: green}'
            .'p:where(:bad, #order) {color: navy} p:is(:bad, ::after) {display: none}</style>';
        $html = '<p id="order" class="paid">Order 17</p>';
        self::assertSame(Pdf::html('<p style="color:green">Order 17</p>')->output(), Pdf::html($style.$html)->output());
    }

    public function testInvalidBranchesDoNotAffectOtherMatches(): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><main lang=en><p id=a>A</p><p id=b>B</p>'
            .'<p id=c lang=fr>C</p><p id=d>D</p></main>');
        $selectors = [
            'p:is(:nth-child(1 of p):bad, :nth-child(2 of p), :nth-last-child(1 of p))' => ['b', 'd'],
            'p:is(#a + p:bad, #c + p, :where(#a ~ #c, :invalid))' => ['c', 'd'],
            'p:is(:lang(en):bad, :lang(fr), :lang(en)#b)' => ['b', 'c'],
            'p:is(:has(+ #b):bad, :has(+ #c), :has(+ #d))' => ['b', 'c'],
            'p:is(:dir(ltr):bad, :where(:dir(ltr)#a, :dir(ltr)#b), :dir(ltr)#d)' => ['a', 'b', 'd'],
        ];
        foreach ($selectors as $source => $expected) {
            $elements = iterator_to_array(Selector::parse($source)->elements($document));
            self::assertSame($expected, array_column($elements, 'id'), $source);
        }
    }

    public function testNestingLimitAndWideLists(): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><p id=match>Match</p>');
        $options = str_repeat('.missing,:bad,', 1000).'p';
        $source = str_repeat(':is(', 64).$options.str_repeat(')', 64);
        $selector = Selector::parse($source);
        self::assertSame(['match'], array_column(iterator_to_array($selector->elements($document)), 'id'));

        $this->expectException(InvalidArgumentException::class);
        Selector::parse(':where('.$source.')');
    }

    public function testPrintedOrdersKeepTheirColorsIndentationAndBreak(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/logical-selectors-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['Books paid', 'Ink draft'], array_column($pages[0], 'text'));
        self::assertSame(['Paper sent', 'Total 42'], array_column($pages[1], 'text'));
        self::assertSame([22, 22], array_column($pages[0], 'leftPx'));
        self::assertSame([10, 10], array_column($pages[1], 'leftPx'));
        foreach ($pages as $page) {
            self::assertSame(['008000', '000080'], array_column($page, 'color'));
            self::assertSame([34, 54], array_column($page, 'baselinePx'));
        }

        $continuous = str_replace('break-before: page;', '', $html);
        self::assertCount(1, Pdf::html($continuous)->papers);
    }
}
