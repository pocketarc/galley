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
    public function testAttributeSelectorsFromWebPlatformTests(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/selectors/parsing/parse-attribute.html');
        self::assertIsString($html);
        preg_match_all('/test_valid_selector\((["\'])(.*?)\1/', $html, $matches);
        $document = HTMLDocument::createFromString('<!doctype html><h1 id=a att=val title=hello></h1>'
            .'<a id=b att="one val" hreflang=FR></a>'
            .'<a id=c att=val-ue hreflang=en-GB href="guide.html"></a>'
            .'<span id=d att=invalid class=example></span><span id=e att class="example other"></span>'
            .'<object id=f type="image/png"></object><p id=g title="say hello!"></p>');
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
            'p[title*="hello"]' => ['g'],
            '[*|att]' => $all,
            '[|att]' => $all,
        ];
        self::assertSame(array_keys($expected), $matches[2]);
        foreach ($matches[2] as $input) {
            self::assertSame($expected[$input], self::ids($document, $input), $input);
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

    #[TestWith(['[données]', ['a', 'b']])]
    #[TestWith(['[|donnÉes]', []])]
    #[TestWith(['[*|DONNéES=東京]', ['a']])]
    #[TestWith(['[données^=東]', ['a']])]
    #[TestWith(['[données$=京]', ['a']])]
    #[TestWith(['[données*=都]', ['b']])]
    #[TestWith(['[data-品|=本]', ['a']])]
    #[TestWith(['[class~=café i]', ['a']])]
    #[TestWith(['[class~=café s]', []])]
    #[TestWith(['[class~=CAFÉ/**/I]', ['b']])]
    #[TestWith(['[class~=Caféi]', []])]
    #[TestWith(['[title=--🖋]', ['b']])]
    #[TestWith(['p:has(+ [données=京都])', ['a']])]
    public function testNonAsciiAttributeNamesAndValues(string $selector, array $expected): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><meta charset=utf-8>'
            .'<p id=a données=東京 data-品=本-1 class="Café noir"></p>'
            .'<p id=b données=京都 class=CAFÉ title="--🖋"></p>');
        self::assertSame($expected, self::ids($document, $selector));
    }

    #[TestWith(['[data-city=東京]'])]
    #[TestWith(['[data-city="東京"]'])]
    #[TestWith(["[data-city='東京']"])]
    #[TestWith(['[data-city="\6771\4eac"]'])]
    #[TestWith(['[data-city="\006771\004EAC"]'])]
    #[TestWith(['[data-city$="京"]'])]
    #[TestWith(['[data-city^="東"]'])]
    #[TestWith(['[data-city=/**/東京/**/s]'])]
    #[TestWith(['[data-item=café i]'])]
    #[TestWith(['[data-地域], [data-city=東京]'])]
    #[TestWith(['p:nth-child(1 of [data-item=Café])'])]
    public function testNonAsciiValuesSelectPrintableText(string $selector): void
    {
        $html = '<style>@supports selector(:is('.$selector.')) {'.$selector.' {color:navy}}</style>'
            .'<p data-city=東京 data-item=Café>X</p><p data-city=京都 data-item=CAFÉ>Y</p>';
        self::assertSame(Pdf::html('<p style="color:navy">X</p><p>Y</p>')->output(), Pdf::html($html)->output());
    }

    #[TestWith(['\0', "\u{fffd}"])]
    #[TestWith(['\d800', "\u{fffd}"])]
    #[TestWith(['\dfff', "\u{fffd}"])]
    #[TestWith(['\110000', "\u{fffd}"])]
    #[TestWith(['\ffffff', "\u{fffd}"])]
    #[TestWith(['\80', "\u{80}"])]
    #[TestWith(['\9f', "\u{9f}"])]
    #[TestWith(['\ffff', "\u{ffff}"])]
    #[TestWith(['\10ffff', "\u{10ffff}"])]
    #[TestWith(['\1f4e6 A', '📦A'])]
    #[TestWith(['\01F4E6B', '📦B'])]
    #[TestWith(['\📦', '📦'])]
    #[TestWith(['\6771  X', '東 X'])]
    #[TestWith(["東\\\r\n京", '東京'])]
    #[TestWith(["\\6771\r\n京", '東京'])]
    public function testQuotedAttributesMatchUnicodeEscapes(string $escape, string $value): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><p id=a></p><p id=b title="unrelated"></p>');
        $document->getElementById('a')->setAttribute('title', $value);
        self::assertSame(['a'], self::ids($document, 'p[title="'.$escape.'"]'));
    }

    public function testInvalidUtf8InSelectorsFails(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Selector::parse("[title=\"\xff\"]");
    }

    #[TestWith(['data-地域', 'data-地域'])]
    #[TestWith(['data-地域', 'DATA-\5730\57df'])]
    #[TestWith(['DATA-📦', 'data-\1f4e6'])]
    #[TestWith(['data-É', 'DATA-\c9'])]
    #[TestWith(['data-order.id', 'data-order\.id'])]
    #[TestWith(['data-order:id', 'data-order\:id'])]
    #[TestWith(['data-order,id', 'data-order\,id'])]
    #[TestWith(['data-x)y', 'data-x\)y'])]
    #[TestWith(['data-a|b', 'data-a\|b'])]
    public function testUnicodeDataAttributesMatchSelectorsAndGeneratedText(string $attribute, string $name): void
    {
        $html = '<style>p['.$name.'=A17]::before {content:attr('.$name.') " "}</style>'
            .'<p '.$attribute.'="A17" data-é="B21">Orders</p>';
        self::assertSame(Pdf::html('<p>A17 Orders</p>')->output(), Pdf::html($html)->output());
    }

    #[TestWith(["data-\xff"])]
    #[TestWith(["data-\x7f"])]
    #[TestWith(["data-\u{80}"])]
    #[TestWith(["data-\u{fdd0}"])]
    #[TestWith(["data-\u{10ffff}"])]
    #[TestWith(['data-a<b'])]
    #[TestWith(['data-a"b'])]
    #[TestWith(['data-a/b'])]
    #[TestWith(['地域'])]
    public function testInvalidDataAttributeNamesFail(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p '.$name.'="A17">Orders</p>');
    }

    public function testDuplicateDataAttributesIgnoreOnlyAsciiCase(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Duplicate HTML attribute: data-É.');
        Pdf::html('<p DATA-É="A" data-É="B">Orders</p>');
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
    #[TestWith(['data-order:id', '[data-order:id]'])]
    public function testPunctuationAllowedInHtmlDataAttributesCanFailInSelectors(string $name, string $selector): void
    {
        $html = '<p '.$name.'="17">Order 17</p>';
        self::assertSame(Pdf::html('<p>Order 17</p>')->output(), Pdf::html($html)->output());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported CSS selector: '.$selector.'.');
        Pdf::html('<style>'.$selector.' {color:green}</style>'.$html);
    }

    public function testEscapedAttributeNamesAndValues(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/cssom/selectorSerialize.html');
        self::assertIsString($html);
        preg_match_all('/assert_selector_serializes_to\("(\[[^"]+\])", "(\[[^"]+\])"\)/', $html, $pairs, PREG_SET_ORDER);
        self::assertCount(4, $pairs);
        $document = HTMLDocument::createFromString('<!doctype html><p id=a ns:foo="ok" 0zonk @></p><p id=b></p>', LIBXML_NOERROR);
        foreach ($pairs as [, $input, $serialized]) {
            foreach ([$input, $serialized] as $query) {
                self::assertSame(['a'], self::ids($document, str_replace('\\\\', '\\', $query)), $query);
            }
        }
    }

    #[TestWith(['[data-order\.id=\31 7]'])]
    #[TestWith(['[data-order\:id]'])]
    #[TestWith(['[data-order\3a id=paid \69]'])]
    #[TestWith(['[data-order\.id="17"\73]'])]
    #[TestWith(['[title=hello\ world]'])]
    #[TestWith(['[title=hello\20 world]'])]
    public function testEscapedSelectorsMatchLiteralNames(string $selector): void
    {
        $body = '<p data-order.id=17 data-order:id=Paid title="hello world">X</p><p>Y</p>';
        self::assertSame(Pdf::html('<p style="color:green">X</p><p>Y</p>')->output(),
            Pdf::html('<style>'.$selector.'{color:green}</style>'.$body)->output());
    }

    public function testAttributeSelectorsStillRespectTheMarkupAndPropertyLimits(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported HTML attribute: inert on <p>.');
        Pdf::html('<style>[inert] {display:none}</style><p inert>Note</p>');
    }

    public function testInactiveRulesStillValidateEveryMatchingElement(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported CSS property on <span>: width.');
        Pdf::html('<style media="screen">[title=note i] {width:20px}</style><span title=Note>X</span>');
    }

    #[TestWith(['[]'])]
    #[TestWith(['[data-x'])]
    #[TestWith(['[data-x=]'])]
    #[TestWith(['[data-x i]'])]
    #[TestWith(['[data-x==a]'])]
    #[TestWith(['[data-x^ =a]'])]
    #[TestWith(['[data-x~=a b]'])]
    #[TestWith(['[data-x=123]'])]
    #[TestWith(['[data-x=-2é]'])]
    #[TestWith(['[data-x=é ſ]'])]
    #[TestWith(["[data-x=é\u{a0}i]"])]
    #[TestWith(["[data-x=\u{2003}é]"])]
    #[TestWith(["[data-\u{202e}x]"])]
    #[TestWith(["[data-x=東/**/京]"])]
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
