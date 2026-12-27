<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\CounterSymbols;
use PocketArc\Galley\Font;
use PocketArc\Galley\GlyphWidths;
use PocketArc\Galley\Layout\LineBreaker;
use PocketArc\Galley\Pdf;

final class CurrencyTest extends PaginationTestCase
{
    #[TestWith(['€', 128, 'euro', '20AC'])]
    #[TestWith(['¢', 162, 'cent', 'A2'])]
    #[TestWith(['£', 163, 'pound', 'A3'])]
    #[TestWith(['¤', 164, 'curren', 'A4'])]
    #[TestWith(['¥', 165, 'yen', 'A5'])]
    public function testHtmlReferencesAndCssEscapesPrintTheSameAmounts(string $sign, int $code, string $entity, string $escape): void
    {
        $pdf = Pdf::html('<p>'.$sign.'25</p>')->output();
        self::assertStringContainsString('<'.bin2hex(chr($code).'25').'> Tj', $pdf);
        self::assertSame($pdf, Pdf::html('<p>&'.$entity.';25</p>')->output());
        self::assertSame($pdf, Pdf::html('<style>p::before{content:"\\'.$escape.' 25"}</style><p></p>')->output());
        self::assertSame($pdf, Pdf::html('<style>p::before{content:attr(data-price)}</style><p data-price="'.$sign.'25"></p>')->output());
    }

    public function testEachSignHasTheWidthOfOneDigit(): void
    {
        foreach (Font::cases() as $font) {
            $digit = GlyphWidths::advance($font, '0');
            $breaker = new LineBreaker($font, 25);
            foreach ([128, 162, 163, 164, 165] as $code) {
                $glyph = chr($code);
                self::assertSame($digit, GlyphWidths::advance($font, $glyph));
                $limit = 25 * 3 * $digit;
                self::assertSame($limit, $breaker->advanceIfFits($glyph.'25', $limit));
                self::assertNull($breaker->advanceIfFits($glyph.'25', $limit - 1));
            }
        }
    }

    #[TestWith(['Courier', 150])]
    #[TestWith(['Helvetica', 139])]
    #[TestWith(['Times-Roman', 125])]
    public function testTheLastDigitFitsExactly(string $font, int $width): void
    {
        $rule = 'body{font:25px/32px "'.$font.'";overflow-wrap:anywhere}';
        $page = '@page{size:'.$width.'px 96px;margin:0}';
        $lines = $this->pages('€123456789£', $rule, $page)[0];
        self::assertSame(["\x80123456789", "\xa3"], array_column($lines, 'text'));
    }

    public function testPricesMatchThePrintedReference(): void
    {
        $input = file_get_contents(__DIR__.'/../proof/fixtures/currency-print.html');
        $reference = file_get_contents(__DIR__.'/../proof/fixtures/currency-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        $pdf = Pdf::html($input);
        self::assertCount(1, $pdf->papers);
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
    }

    public function testBookmarksAndPageLabelsUsePdfDocEncoding(): void
    {
        $html = '<style>@page{@top-center{content:counter(page,symbols(cyclic "€"))}}'
            .'h1{bookmark-label:content(first-letter) "/" content() " " counter(page,symbols(cyclic "€"))}</style>'
            .'<h1>€£¥¢¤</h1>';
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString('/P <a0>', $pdf);
        self::assertStringContainsString('/Title <a02fa0a3a5a2a420a0>', $pdf);
        self::assertStringContainsString('<80a3a5a2a4> Tj', $pdf);
        self::assertStringContainsString('<80> Tj', $pdf);
    }

    public function testRunningTitlesAndInitialsKeepTheirSigns(): void
    {
        $css = '@page{margin:36px;@top-center{content:string(Price)}}h1{string-set:Price content(first-letter) "/" content()}'
            .'p::before{content:target-text("#price", first-letter)}';
        $this->assertPdfPages($css, '<h1 id=price>€25</h1><p>12</p>', ["\x8025\x8012\x80/\x8025"]);
    }

    public function testSignsSurviveStyleChangesAndWrapping(): void
    {
        $html = '<p>€<b>12</b>£<i>34</i></p>';
        $lines = $this->pages($html, 'body{font:20px/25px Courier;overflow-wrap:anywhere}', '@page{size:36px 50px;margin:0}')[0];
        self::assertSame(["\x8012", "\xa334"], array_column($lines, 'text'));
        self::assertSame([1 => Font::CourierBold], $lines[0]->fontChanges);
        self::assertSame([1 => Font::CourierOblique], $lines[1]->fontChanges);
        self::assertSame('£34', $lines[1]->sourceText());
    }

    public function testCustomMarkersAndCountersCountEachSignOnce(): void
    {
        $style = CounterSymbols::create('symbolic', ['€']);
        self::assertNotNull($style);
        self::assertSame(str_repeat('€', 60), $style->format(60));
        self::assertSame('61', $style->format(61));
        $padded = CounterSymbols::create('fixed', ['¥'], pad: [3, '¢']);
        self::assertNotNull($padded);
        self::assertSame('¢¢¥', $padded->format(1));
        $this->assertPdfPages('li::marker{content:"€ "}', '<ul><li>25</li></ul>', ["\x8025"]);
    }

    public function testHyphenStringsKeepWholeSigns(): void
    {
        $this->assertPdfPages('@page{size:30px 100px;margin:0}p{hyphenate-character:"€"}', '<p>AB&shy;CD</p>', ["AB\x80CD"]);
    }

    #[TestWith(['<p>₹5</p>'])]
    #[TestWith(['<p>€ē</p>'])]
    #[TestWith(['<style>p::before{content:"\20B9"}</style><p>5</p>'])]
    #[TestWith(['<style>p::before{content:"\80"}</style><p>5</p>'])]
    #[TestWith(['<style>p{bookmark-label:attr(title);bookmark-level:1}</style><p title="₩">5</p>'])]
    public function testUnsupportedCharactersStillFail(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }

    public function testBookmarkTruncationKeepsWholeSigns(): void
    {
        $prefix = str_repeat('€', 65532);
        $rules = '<style>h2{bookmark-label:attr(title)}</style>';
        $pdf = Pdf::html($rules.'<h2 title="'.$prefix.'1234">Fees</h2>')->output();
        self::assertStringContainsString('/Title <'.str_repeat('a0', 65532).'2e2e2e>', $pdf);
    }

    public function testMarginLabelsCountEachSignOnce(): void
    {
        $css = '@page{size:48px 72px;margin:24px 0 0;@top-left{content:string(Price)}}p{string-set:Price content()}';
        $this->assertPdfPages($css, '<p>€€€€€</p>', [str_repeat("\x80", 10)]);
    }
}
