<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\HTMLDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Selector;
use PocketArc\Galley\Font;
use PocketArc\Galley\Pdf;

final class InlineDirectionTest extends PaginationTestCase
{
    public function testBdiMatchesTheUpstreamDirectionSelectors(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/selectors/dir-pseudo-on-bdi-element.html');
        self::assertIsString($html);
        $cases = explode("const bdi = document.createElement('bdi');", $html);
        array_shift($cases);
        self::assertCount(5, $cases);
        $checks = 0;
        foreach ($cases as $case) {
            $document = HTMLDocument::createFromString('<bdi></bdi>', LIBXML_NOERROR);
            $bdi = $document->querySelector('bdi');
            self::assertNotNull($bdi);
            foreach (explode("\n", $case) as $line) {
                if (preg_match("/bdi\.setAttribute\('dir', '(\w+)'\)/", $line, $attribute)) {
                    $bdi->setAttribute('dir', $attribute[1]);
                } elseif (trim($line) === "bdi.textContent = '\\u05EA';") {
                    $bdi->textContent = "\u{05ea}";
                } elseif (preg_match("/assert_(true|false)\(bdi\.matches\('([^']+)'\)\)/", $line, $assertion)) {
                    $matches = Selector::parse($assertion[2])->elements($document);
                    self::assertSame($assertion[1] === 'true', in_array($bdi, iterator_to_array($matches), true), $line);
                    ++$checks;
                }
            }
        }
        self::assertSame(26, $checks);
    }

    public function testBdiDoesNotInheritOrSetItsParentsDirection(): void
    {
        $html = '<div dir=rtl><bdi id=a>123</bdi><span id=b>123</span></div>'
            .'<p id=c dir=auto><bdi id=d><b>&#1514;</b></bdi>A</p>'
            .'<p id=e dir=auto><bdi id=f>A</bdi>&#1514;</p>';
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        foreach (['ltr' => ['a', 'c', 'f'], 'rtl' => ['b', 'd', 'e']] as $dir => $ids) {
            $matches = Selector::parse('[id]:dir('.$dir.')')->elements($document);
            self::assertSame($ids, array_column(iterator_to_array($matches, false), 'id'));
        }
    }

    #[TestWith(['<bdi>123</bdi>'])]
    #[TestWith(['<bdi dir=AUTO>123 A</bdi>'])]
    #[TestWith(['<bdi dir=ltr><i hidden>&#1514;</i>ABC</bdi>'])]
    #[TestWith(['<bdi><bdo dir="LTR">AB-12</bdo></bdi>'])]
    #[TestWith(['<bdi>123 <span dir=ltr hidden>&#1514;</span>A</bdi>'])]
    #[TestWith(['<bdo dir="&#x4c;tR"><b>ABC</b></bdo>'])]
    #[TestWith(['<bdo dir=l&#116r hidden>A</bdo>'])]
    #[TestWith(['<bdo style="display:block" dir=ltr>Gate 12</bdo>'])]
    #[TestWith(['<bdi style="display:block" title="Order">ABC 123</bdi>'])]
    public function testInlineDirectionsPrintLikeSpans(string $html): void
    {
        $body = '<div dir=auto>A'.$html.'B</div>';
        self::assertSame(Pdf::html(str_replace(['bdi', 'bdo'], 'span', $body))->output(), Pdf::html($body)->output());
    }

    #[TestWith(['<bdo>A</bdo>'])]
    #[TestWith(['<bdo dir>A</bdo>'])]
    #[TestWith(['<bdo dir="">A</bdo>'])]
    #[TestWith(['<bdo dir=auto>A</bdo>'])]
    #[TestWith(['<bdo dir=RTL>A</bdo>'])]
    #[TestWith(['<bdo dir=" ltr">A</bdo>'])]
    #[TestWith(['<bdo hidden></bdo>'])]
    #[TestWith(['<p dir=ltr><bdo dir=auto hidden>123</bdo></p>'])]
    public function testBdoRequiresAnExplicitLeftToRightDirection(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('<bdo> must have dir="ltr" in Galley.');
        Pdf::html($html);
    }

    #[TestWith(['<bdi dir=abc>A</bdi>'])]
    #[TestWith(['<bdi dir=rtl hidden>A</bdi>'])]
    #[TestWith(['<bdi dir=auto DIR=ltr>A</bdi>'])]
    #[TestWith(['<bdo dir=ltr DIR=rtl>A</bdo>'])]
    #[TestWith(['<bdi hidden>123 &#1514;</bdi>'])]
    #[TestWith(['<p dir=auto>A<bdi>123 <i hidden>&#x627;</i>B</bdi></p>'])]
    #[TestWith(['<bdi><bdi>A</bdi><span hidden>&#1514;</span></bdi>'])]
    #[TestWith(['<bdo dir=ltr><bdi hidden>&#1514;</bdi></bdo>'])]
    public function testInvalidAndRightToLeftDirectionsAreRejected(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }

    public function testInlineDirectionSelectorsMatchThePrintedReference(): void
    {
        $fixture = __DIR__.'/../proof/fixtures/inline-direction-';
        $html = file_get_contents($fixture.'print.html');
        $reference = file_get_contents($fixture.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
        $pages = $this->pages($html, '', '');
        self::assertSame([[['Order AB-12', 0, 18], ['CD-34', 0, 43], ['Gate 12', 0, 68]]], $this->lines($pages));
        [[$first, $second, $third]] = $pages;
        self::assertSame('000080', $first->color);
        self::assertSame([6 => Font::CourierBold], $first->fontChanges);
        self::assertSame('008000', $second->color);
        self::assertSame([5 => '800000'], $third->colorChanges);
        self::assertSame([5 => Font::CourierOblique], $third->fontChanges);
    }

    public function testInlineDirectionsPreserveTheLanguageAndPdfTags(): void
    {
        $html = '<html lang=en><h2>Order <BDI lang=fr><BDO DIR=LTR>AB-12</BDO></BDI></h2>';
        $output = Pdf::html($html)->output();
        self::assertSame(1, substr_count($output, '/S /H2 '));
        self::assertStringContainsString('/Title <'.bin2hex('Order AB-12').'>', $output);
        self::assertStringContainsString('/Span << /Lang (fr) >> BDC', $output);
    }

    public function testGeneratedTextUsesTheDeclaredDirection(): void
    {
        $css = 'bdi:dir(ltr):not([dir])::before{content:"A"} bdo[dir=ltr]::after{content:attr(dir)}';
        $this->assertPdfPages($css, '<bdi>B</bdi><bdo dir=LTR>C</bdo>', ['ABCLTR']);
    }

    public function testTheRunningTitleIncludesIsolatedText(): void
    {
        $css = '@page{@top-left{content:string(t)}} bdi{string-set:t content()}';
        $this->assertPdfPages($css, '<p>Order <bdi>AB-<bdo dir=ltr>12</bdo></bdi></p>', ['Order AB-12AB-12']);
    }
}
