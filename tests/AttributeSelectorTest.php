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

final class AttributeSelectorTest extends TestCase
{
    public function testUpstreamSelectorsWithSupportedElementNames(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/selectors/parsing/parse-attribute.html');
        self::assertIsString($html);
        preg_match_all('/test_valid_selector\((["\'])(.*?)\1/', $html, $matches);
        $document = HTMLDocument::createFromString('<!doctype html><div id=a att=val title=hello></div>'
            .'<p id=b att="one val" hreflang=FR title="say hello!"></p>'
            .'<p id=c att=val-ue hreflang=en-GB href="guide.html"></p>'
            .'<span id=d att=invalid class=example></span><span id=e att class="example other"></span>'
            .'<div id=f type="image/png"></div>');
        $all = ['a', 'b', 'c', 'd', 'e'];
        $expected = [
            '[att]' => $all,
            '[att=val]' => ['a'],
            '[att~=val]' => ['a', 'b'],
            '[att|=val]' => ['a', 'c'],
            'h1[title]' => ['a'],
            "span[class='example']" => ['d'],
            'a[hreflang=fr]' => ['b'],
            "a[hreflang|='en']" => ['c'],
            '[att^=val]' => ['a', 'c'],
            '[att$=val]' => ['a', 'b'],
            '[att*=val]' => ['a', 'b', 'c', 'd'],
            'object[type^="image/"]' => ['f'],
            'a[href$=".html"]' => ['c'],
            'p[title*="hello"]' => ['b'],
            '[*|att]' => $all,
            '[|att]' => $all,
        ];
        self::assertSame(array_keys($expected), $matches[2]);
        foreach ($matches[2] as $input) {
            $selector = strtr($input, ['h1[' => 'div[', 'a[' => 'p[', 'object[' => 'div[']);
            self::assertSame($expected[$input], self::ids($document, $selector), $input);
        }
    }

    private static function ids(HTMLDocument $document, string $selector): array
    {
        return array_column(iterator_to_array(Selector::parse($selector)->elements($document)), 'id');
    }

    #[TestWith(['[DaTa-X]', ['a', 'b', 'c', 'd', 'e']])]
    #[TestWith(['[data-x=""]', ['a']])]
    #[TestWith(['[data-x~=""]', []])]
    #[TestWith(['[data-x|=""]', ['a', 'e']])]
    #[TestWith(['[data-x^=""]', []])]
    #[TestWith(['[data-x$=""]', []])]
    #[TestWith(['[data-x*=""]', []])]
    #[TestWith(['[data-x=Paid]', ['b']])]
    #[TestWith(['[data-x=paid]', []])]
    #[TestWith(['[data-x=paid I]', ['b']])]
    #[TestWith(['[data-x="paid"S]', []])]
    #[TestWith(['[data-x|=PAID i]', ['b', 'c']])]
    #[TestWith(['[data-x^=paid i]', ['b', 'c']])]
    #[TestWith(['[data-x$=PAID i]', ['b', 'd', 'e']])]
    #[TestWith(['[data-x*=aid i]', ['b', 'c', 'd', 'e']])]
    #[TestWith(['[data-x~=paid i]', ['b', 'd']])]
    #[TestWith(['[data-x~="not paid"]', []])]
    #[TestWith(['[data-x=-paid]', ['e']])]
    #[TestWith(['[LANG|=en]', ['root']])]
    #[TestWith(['[lang|=en s]', []])]
    #[TestWith(['[lang="EN-gb" S]', ['root']])]
    #[TestWith(['[lang] > body > p[DATA-x][data-x$=red].line:nth-last-child(4)', ['c']])]
    #[TestWith(['p[data-x=Paid] + [data-x|=paid] ~ p[data-x]:last-of-type', ['e']])]
    public function testPresenceValuesAndCaseFlags(string $selector, array $expected): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><html id=root lang=EN-gb><body>'
            .'<p id=a data-x></p><p id=b data-X=Paid></p><p id=c class=line data-x=paid-red></p>'
            .'<p id=d data-x="not paid"></p><p id=e data-x=-paid></p><div id=f></div></body></html>');
        self::assertSame($expected, self::ids($document, $selector));
    }

    public function testWordMatchingUsesOnlyAsciiWhitespace(): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><p id=a></p><p id=b></p><p id=c></p>');
        $document->getElementById('a')->setAttribute('title', "a\tb\nc\fd\re f");
        $document->getElementById('b')->setAttribute('title', "a\vb");
        $document->getElementById('c')->setAttribute('title', "a\u{00a0}b");
        foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $word) {
            self::assertSame(['a'], self::ids($document, "[title~={$word}]"));
        }
        self::assertSame([], self::ids($document, '[title~="a\9 b"]'));
    }

    public function testQuotedPunctuationDoesNotSplitRulesOrIncreaseSpecificity(): void
    {
        $selector = 'p[title="a,#.[:];{}>+~/*text*/ & \"b\""]';
        self::assertSame([0, 1, 3, 2], Selector::parse('div#id[data-x] > '.$selector.':only-child')->specificity);

        $style = '<style>@page {margin:30px; @top-center {content:"label"}}'
            .'p[data-unused="x"], '.$selector.' {color:red; padding-left:10px; text-align:right}'
            .'p.note {color:green} [title][title] {padding-left:12px}</style>';
        $html = '<p class=note title="a,#.[:];{}>+~/*text*/ &amp; &quot;b&quot;">X</p>';
        $expected = '<style>@page {margin:30px; @top-center {content:"label"}}</style>'
            .'<p style="color:green; padding-left:12px; text-align:right">X</p>';
        self::assertSame(Pdf::html($expected)->output(), Pdf::html($style.$html)->output());
        self::assertSame(['x'], self::ids(HTMLDocument::createFromString('<!doctype html><p id=x '
            .'title="a,#.[:];{}>+~/*text*/ &amp; &quot;b&quot;"></p>'), $selector));
    }

    #[TestWith(['div/**/[data-x]/**/[title] > p:first-child'])]
    #[TestWith(['div /**/[data-x]'])]
    #[TestWith(['p[ data-x /**/ = /**/ "pa\69 d" i ]'])]
    #[TestWith(['p[/**/data-x^/**/=p/**/i]'])]
    #[TestWith(['[data-x=--order] [data-x=Paid]'])]
    #[TestWith(["p[\tDATA-X\f~=\n'Paid'\r]"])]
    public function testCommentsEscapesAndWhitespaceInPrintRules(string $selector): void
    {
        $html = '<style>@media print {'.$selector.' {color:navy}}</style>'
            .'<div data-x=--order title><p data-x=Paid>X</p><p>Y</p></div>';
        self::assertSame(Pdf::html('<p style="color:navy">X</p><p>Y</p>')->output(), Pdf::html($html)->output());
    }

    #[TestWith(['data-order.id', '[data-order.id]'])]
    #[TestWith(['data-order.id', '[data-order\.id]'])]
    #[TestWith(['data-order:id', '[data-order:id]'])]
    #[TestWith(['data-order:id', '[data-order\:id]'])]
    public function testPunctuationAllowedInHtmlDataAttributesCanFailInSelectors(string $name, string $selector): void
    {
        $html = '<p '.$name.'="17">Order 17</p>';
        self::assertSame(Pdf::html('<p>Order 17</p>')->output(), Pdf::html($html)->output());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported CSS selector: '.$selector.'.');
        Pdf::html('<style>'.$selector.' {color:green}</style>'.$html);
    }

    public function testAttributeSelectorsStillRespectTheMarkupAndPropertyLimits(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported HTML attribute: hidden on <p>.');
        Pdf::html('<style>[hidden] {display:none}</style><p hidden>Note</p>');
    }

    public function testInactiveRulesStillValidateEveryMatchingElement(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported CSS property on <span>: color.');
        Pdf::html('<style media="screen">[title=note i] {color:navy}</style><span title=Note>X</span>');
    }

    #[TestWith(['[]'])]
    #[TestWith(['[data-x'])]
    #[TestWith(['[data-x=]'])]
    #[TestWith(['[data-x i]'])]
    #[TestWith(['[data-x==a]'])]
    #[TestWith(['[data-x^ =a]'])]
    #[TestWith(['[data-x~=a b]'])]
    #[TestWith(['[data-x=123]'])]
    #[TestWith(['[data-x=-1]'])]
    #[TestWith(['[data-x=#foo]'])]
    #[TestWith(['[data-x="x" ii]'])]
    #[TestWith(['[data-x="x" i s]'])]
    #[TestWith(['[data-x="x"z]'])]
    #[TestWith(['[data-x="x"]p'])]
    #[TestWith(['[data-x="x""y"]'])]
    #[TestWith(['[data-x="x]'])]
    #[TestWith(['[data-/**/x]'])]
    #[TestWith(['[data-x=pa/**/id]'])]
    #[TestWith(['[data-x, title]'])]
    #[TestWith(['[foo|data-x]'])]
    #[TestWith(['[* |data-x]'])]
    #[TestWith(['[| data-x]'])]
    #[TestWith(["[data-x=\x1f0\x1f]"])]
    public function testInvalidAttributeSelectorsFailEvenInInactiveRules(string $selector): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {p'.$selector.' {color:navy}}</style>');
    }

    #[TestWith(['p[title="a,b" wrong]'])]
    #[TestWith(['p[title="a,b"]:nth-child(bad)'])]
    #[TestWith(['p[title="a,b"]!'])]
    public function testErrorIdentifiesTheInvalidSelectorWithItsQuotedValue(string $selector): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported CSS selector: '.$selector.'.');
        Pdf::html('<style>p[title="first"], '.$selector.' {color:navy}</style>');
    }

    public function testOrderDetailsOnBothSheets(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/attribute-selectors-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['Order 17', 'Books and ink'], array_column($pages[0], 'text'));
        self::assertSame(['Order 18', 'Ink pads x 2'], array_column($pages[1], 'text'));
        self::assertSame(['008000', '008000'], array_column($pages[0], 'color'));
        self::assertSame(['000000', '000000'], array_column($pages[1], 'color'));
        self::assertSame([10, 22], array_column($pages[0], 'leftPx'));
        self::assertSame([10, 10], array_column($pages[1], 'leftPx'));
    }
}
