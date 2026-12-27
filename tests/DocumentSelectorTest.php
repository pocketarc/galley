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

final class DocumentSelectorTest extends TestCase
{
    #[TestWith(['class', [['chapter1', 'z98y'], ['chapter1', 'z98y'], ['chapter1'], ['z98y']]])]
    #[TestWith(['id', [['chapter1'], ['chapter1'], ['z98y']]])]
    public function testClassAndIdSelectorsFromWebPlatformTests(string $name, array $expected): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/selectors/parsing/parse-'.$name.'.html');
        self::assertIsString($html);
        preg_match_all("/test_valid_selector\\('([^']+)'/", $html, $cases);
        self::assertCount(count($expected), $cases[1]);
        $document = HTMLDocument::createFromString('<!doctype html><h1 id=chapter1 class=pastoral></h1>'
            .'<p id=z98y class="pastoral marine"></p><p id=other class=marine></p>');
        foreach ($cases[1] as $index => $query) {
            $actual = iterator_to_array(Selector::parse($query)->elements($document));
            self::assertSame($expected[$index], array_column($actual, 'id'), $query);
        }
    }

    public function testNonAsciiIdentifierRanges(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-syntax/non-ascii-codepoints.html');
        self::assertIsString($html);
        $table = strstr($html, 'testValidRanges([');
        self::assertIsString($table);
        preg_match_all('/0x([a-f0-9]+)(?:, 0x([a-f0-9]+))?/', $table, $ranges, PREG_SET_ORDER);
        self::assertCount(13, $ranges);
        $valid = [0x20000, 0x10ffff];
        $invalid = [0x80];
        foreach ($ranges as $range) {
            $first = intval($range[1], 16);
            $last = isset($range[2]) ? intval($range[2], 16) : $first;
            array_push($valid, $first, intdiv($first + $last, 2), $last);
            $invalid[] = $first - 1;
            if ($last !== 0xd7ff && $last !== 0x1ffff) {
                $invalid[] = $last + 1;
            }
        }
        foreach (array_unique($valid) as $point) {
            $char = mb_chr($point, 'UTF-8');
            $document = HTMLDocument::createFromString('<!doctype html><p id="f'.$char.'oo" class="'.$char.'"></p>',
                overrideEncoding: 'UTF-8');
            foreach (['.'.$char, '#f'.$char.'oo', 'body > p.'.$char] as $source) {
                $elements = iterator_to_array(Selector::parse($source)->elements($document));
                self::assertSame(['f'.$char.'oo'], array_column($elements, 'id'), dechex($point));
            }
        }
        foreach (array_unique($invalid) as $point) {
            $char = mb_chr($point, 'UTF-8');
            try {
                Selector::parse('.f'.$char.'oo');
                self::fail(dechex($point));
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('Unsupported CSS selector', $error->getMessage());
            }
        }

        foreach (['' => ['éT'], '<!doctype html>' => []] as $doctype => $expected) {
            $document = HTMLDocument::createFromString($doctype.'<p id="éT" class="other éT"></p>', LIBXML_NOERROR, 'UTF-8');
            foreach (['.ét', '#ét', 'body > p.ét#ét'] as $query) {
                $matches = iterator_to_array(Selector::parse($query)->elements($document));
                self::assertSame($expected, array_column($matches, 'id'), $query);
            }
            self::assertSame([], iterator_to_array(Selector::parse('.Ét')->elements($document)));
        }
    }

    #[TestWith(['h0, h10, sectional, p'])]
    #[TestWith(['é, p'])]
    #[TestWith(['img, p.café'])]
    #[TestWith(['p.-paid#--receipt'])]
    #[TestWith(['.--2'])]
    #[TestWith(['p.--'])]
    #[TestWith(['p.-_a'])]
    #[TestWith(['p.東京'])]
    #[TestWith(['.café + table, :is(img, .東京)'])]
    #[TestWith(['p:not(input, object):nth-child(1 of p, picture)'])]
    #[TestWith(['*|p.café:not(:has(> img))'])]
    public function testSelectorsInSharedStylesheets(string $query): void
    {
        $html = '<p id="--receipt" class="café -paid --2 -- -_a 東京">Paid</p>';
        $style = '<style>@supports selector(img) and selector(.-paid#--receipt) {'.$query.' {color:navy}}</style>';
        self::assertSame(Pdf::html('<p style="color:navy">Paid</p>')->output(), Pdf::html($style.$html)->output());
    }

    public function testEscapedDigitsFromWebPlatformTests(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/cssom/escape.html');
        self::assertIsString($html);
        preg_match_all("/assert_equals\\(CSS\\.escape\\('(-?[0-9]a)'\\), '([^']+)'\\)/", $html, $pairs, PREG_SET_ORDER);
        self::assertCount(20, $pairs);
        foreach ($pairs as [, $name, $escaped]) {
            $escaped = str_replace('\\\\', '\\', $escaped);
            $document = HTMLDocument::createFromString('<!doctype html><p id="'.$name.'" class="'.$name.'"></p>');
            foreach (['#', '.'] as $prefix) {
                $matches = iterator_to_array(Selector::parse($prefix.$escaped)->elements($document));
                self::assertSame([$name], array_column($matches, 'id'), $escaped);
            }
        }
    }

    #[TestWith(['#\31 23'])]
    #[TestWith(['#\00003123'])]
    #[TestWith(["#\\31\r\n23"])]
    #[TestWith(['.caf\e9'])]
    #[TestWith(['.\63 afé'])]
    #[TestWith(['.print\:paid'])]
    #[TestWith(['.a\,/**/.print\:paid'])]
    #[TestWith(['.a\./**/#\31 23'])]
    #[TestWith(['.w-1\/2'])]
    #[TestWith(['.\-'])]
    #[TestWith(['.a\#b'])]
    #[TestWith(['.\2603'])]
    #[TestWith(['\70 .caf\0000e9'])]
    #[TestWith(['\70:is(.print\:paid, .x)'])]
    #[TestWith([':nth-child(1 of .a\#b)'])]
    #[TestWith(['body:has(> #\31 23) > p:first-child'])]
    #[TestWith(['p:dir(\6c tr):lang(\66 r)'])]
    public function testEscapedSelectorsMatchLiteralNames(string $selector): void
    {
        $body = '<p id="123" lang=fr class="café print:paid w-1/2 - a#b ☃ a, a.">X</p><p>Y</p>';
        $css = '<style>@supports selector('.$selector.') {'.$selector.' {color:green}}</style>';
        self::assertSame(Pdf::html('<p lang=fr style="color:green">X</p><p>Y</p>')->output(), Pdf::html($css.$body)->output());
    }

    public function testEscapedPunctuationAddsNoSpecificity(): void
    {
        self::assertSame([0, 0, 1, 1], Selector::parse('\70 .a\#b\.c\:first-child')->specificity);
        self::assertSame([0, 1, 0, 0], Selector::parse('#\31 2\.c')->specificity);
        self::assertSame([0, 0, 0, 1], Selector::parse('\*')->specificity);
    }

    #[TestWith(['\*'])]
    #[TestWith(['\#item'])]
    #[TestWith(['p\.x'])]
    #[TestWith(['p\:first-child'])]
    #[TestWith(['.x\.y'])]
    #[TestWith(['.x\,p'])]
    #[TestWith(['.x\ y'])]
    public function testEscapedNamesCannotChangeTheSelectorStructure(string $selector): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><p id=item class="x y"></p>');
        self::assertSame([], iterator_to_array(Selector::parse($selector)->elements($document)));
    }

    #[TestWith(['.x\\'])]
    #[TestWith([".x\\\ny"])]
    #[TestWith([".x\\\ry"])]
    #[TestWith([".x\\\fy"])]
    #[TestWith([".x\x1e0\x1e"])]
    #[TestWith(['.a\./**/b'])]
    #[TestWith(['.a\:/**/b'])]
    #[TestWith(['.a\+/**/n'])]
    #[TestWith(['.a\,/**/b'])]
    #[TestWith([':nth-child(1 of\70)'])]
    public function testInvalidEscapesAreRejected(string $selector): void
    {
        $this->expectException(InvalidArgumentException::class);
        Selector::parse($selector);
    }

    public function testErrorsPreserveTheOriginalEscapes(): void
    {
        $selector = 'p.a\:b[title="test"]#\31 23:bad';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported CSS selector: '.$selector.'.');
        Selector::parse($selector);
    }

    #[TestWith(['.9'])]
    #[TestWith(['#-2'])]
    #[TestWith(['-2d'])]
    #[TestWith(['#-'])]
    #[TestWith(['.-'])]
    #[TestWith(['#--?'])]
    #[TestWith(['.foo☃'])]
    public function testInvalidIdentifiersAreRejected(string $query): void
    {
        $this->expectException(InvalidArgumentException::class);
        Selector::parse($query);
    }

    #[TestWith(['<img>'])]
    #[TestWith(['<table></table>'])]
    #[TestWith(['<custom-element></custom-element>'])]
    public function testUnsupportedHtmlElementsAreRejected(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>img, table, custom-element {color:navy}</style>'.$html);
    }

    public function testDeclarationsAreValidatedEvenWhenNoSelectorsMatch(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported CSS declaration: display:grid.');
        Pdf::html('<style>custom-element, img {display:grid}</style>Paid');
    }

    public function testTypeSelectorsCountTowardSpecificity(): void
    {
        $source = 'p:is(.paid, custom-element#receipt)';
        self::assertSame([0, 1, 0, 2], Selector::parse($source)->specificity);
        $html = '<style>'.$source.' {color:navy} p.paid {color:red}</style><p class=paid>Paid</p>';
        self::assertSame(Pdf::html('<p style="color:navy">Paid</p>')->output(), Pdf::html($html)->output());
    }

    #[TestWith(['root-siblings.html', '* ~ :root div', false])]
    #[TestWith(['scope-without-scoping.html', ':scope > body > div', true])]
    public function testUpstreamSelectorsOnTheDocument(string $file, string $selector, bool $matches): void
    {
        $source = file_get_contents(__DIR__.'/../proof/wpt/css/selectors/'.$file);
        self::assertIsString($source);
        $document = HTMLDocument::createFromString($source);
        $style = $document->querySelector('style');
        self::assertNotNull($style);
        self::assertStringContainsString($selector.' {', $style->textContent);
        $divs = iterator_to_array($document->querySelectorAll('div'));
        self::assertCount(1, $divs);
        self::assertSame($matches ? $divs : [], iterator_to_array(Selector::parse($selector)->elements($document)));

        $pdf = Pdf::html($source);
        self::assertCount(1, $pdf->papers);
        self::assertSame(1, substr_count($pdf->output(), ' re f'));
        self::assertStringContainsString("0.000000 0.501961 0.000000 rg\n36.00 666.00 75.00 75.00 re f", $pdf->output());
    }

    #[TestWith(['head + body'])]
    #[TestWith(['html:has(> head > meta[name="author"]) body'])]
    #[TestWith(['head:has(> title + meta + link[rel=help] + style) ~ body'])]
    public function testMetadataCanSelectTheBodyWithoutPrinting(string $selector): void
    {
        $head = '<title>Order list</title><meta name=author content="Ada Reed"><link rel=help href="orders">';
        $html = $head.'<style>head, title, meta, link, style {display:none; color:red; text-transform:uppercase}'
            .$selector.' {color:green} body {color:red}</style><p>Books</p>';
        $expected = $head.'<body style="color:green"><p>Books</p>';
        self::assertSame(Pdf::html($expected)->output(), Pdf::html($html)->output());
    }

    public function testUniversalDeclarationsApplyDirectlyToEachElement(): void
    {
        $html = '<style>p {color:green} * {color:navy; white-space:pre-line; text-transform:uppercase;'
            .' direction:ltr; writing-mode:horizontal-tb}</style><p>Books&#10;<span>Ink</span></p>';
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame(['BOOKS', 'INK'], array_column($lines, 'text'));
        self::assertSame(['008000', '000080'], array_column($lines, 'color'));
    }

    #[TestWith(['head', 'width', '20px'])]
    #[TestWith(['title', 'display', 'inline'])]
    #[TestWith(['style', 'display', 'block'])]
    #[TestWith(['meta', 'font-size', '20px'])]
    #[TestWith(['link', 'page', 'cover'])]
    public function testMetadataRejectsUnsupportedPropertiesEvenInScreenStyles(string $tag, string $property, string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Unsupported CSS property on <{$tag}>: {$property}.");
        Pdf::html('<title>Orders</title><meta charset=utf-8><link rel=help href="orders">'
            .'<style media="screen">'.$tag.' {'.$property.':'.$value.'}</style><p>Books</p>');
    }

    #[TestWith(['html:root.orders', ['r'], [0, 0, 2, 1]])]
    #[TestWith([':ScOpE#r:ROOT', ['r'], [0, 1, 2, 0]])]
    #[TestWith(['.orders:root[lang|=en]:only-child', ['r'], [0, 0, 4, 0]])]
    #[TestWith([':scope/**/:root > body', ['b'], [0, 0, 2, 1]])]
    #[TestWith([':where(html:scope) > :not(:root):last-child', ['b'], [0, 0, 2, 0]])]
    #[TestWith(['p:root', [], [0, 0, 1, 1]])]
    #[TestWith(['body :scope', [], [0, 0, 1, 1]])]
    #[TestWith(['p:EMPTY:empty', ['a', 'd'], [0, 0, 2, 1]])]
    #[TestWith(['p:not(:empty)', ['c', 'e'], [0, 0, 1, 1]])]
    #[TestWith(['p:empty + :is(p, div)', ['c', 'e'], [0, 0, 1, 2]])]
    #[TestWith([':scope > body > p:empty:last-of-type', [], [0, 0, 3, 2]])]
    #[TestWith([':root:empty', [], [0, 0, 2, 0]])]
    public function testMatchingAndSpecificity(string $input, array $expected, array $specificity): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><html id=r lang=en-GB class=orders><body id=b>'
            .'<p id=a></p><p id=c>Books</p><p id=d> <!-- --> </p><p id=e><span hidden></span></p>');
        $selector = Selector::parse($input);
        self::assertSame($specificity, $selector->specificity);
        self::assertSame($expected, array_column(iterator_to_array($selector->elements($document)), 'id'));
    }

    #[TestWith([" \n\t\r\n<!--Books-->&#9;&#10;&#32;", true])]
    #[TestWith(['&nbsp;', false])]
    #[TestWith(['', false, "\r"])]
    #[TestWith(['&#12;', false])]
    #[TestWith(['<!-- -->0<!-- -->', false])]
    #[TestWith([' <!-- --> Ink ', false])]
    #[TestWith(['<br>', false])]
    #[TestWith(['<span></span>', false])]
    #[TestWith(['<span style="display:none">Books</span>', false])]
    public function testOnlyDocumentWhiteSpaceAndCommentsAreIgnored(string $content, bool $empty, string $text = ''): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><p style="white-space:pre-line">'.$content.'</p>');
        $paragraph = $document->querySelector('p');
        self::assertNotNull($paragraph);
        $paragraph->appendChild($document->createTextNode($text));
        $selector = Selector::parse('p:empty');
        self::assertSame($empty ? [$paragraph] : [], iterator_to_array($selector->elements($document)));
    }

    public function testRootSelectorsUseTheImplicitDocumentElementAndParticipateInTheCascade(): void
    {
        $flow = Flow::read('<style>html:scope {font-size:18px} :root {font-size:20px}'
            .':root:root {color:navy} html:scope {color:green}</style><p>Orders</p>', new Paper());
        self::assertSame(18, $flow->fontSizePx);
        [$lines] = iterator_to_array(TextLayout::pages($flow));
        self::assertSame(['000080'], array_column($lines, 'color'));
    }

    public function testOnlyTheNoteWithAChildElementKeepsItsPadding(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/document-selectors-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(1, $pages);
        self::assertSame(['Orders', 'Books', 'Paper', 'Ink'], array_column($pages[0], 'text'));
        self::assertSame(['000080', '008000', '008000', '000080'], array_column($pages[0], 'color'));
        self::assertSame([24, 44, 64, 92], array_column($pages[0], 'baselinePx'));
        self::assertCount(2, Pdf::html(str_replace('p.note:empty', 'p.note.missing', $html))->papers);
    }

    #[TestWith(['html:rooted'])]
    #[TestWith([':scope()'])]
    #[TestWith([':scope-root'])]
    #[TestWith([':empty(p)'])]
    #[TestWith(['p:emptydiv'])]
    #[TestWith(['p:not(:em/**/pty)'])]
    public function testInvalidSelectorsFailEvenInScreenStyles(string $selector): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported CSS selector');
        Pdf::html('<style media="screen">'.$selector.' {color:red}</style><p>Orders</p>');
    }
}
