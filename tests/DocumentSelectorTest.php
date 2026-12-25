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
