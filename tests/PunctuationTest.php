<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\GlyphWidths;
use PocketArc\Galley\Layout\LineBreaker;
use PocketArc\Galley\Pdf;

final class PunctuationTest extends PaginationTestCase
{
    private const string TEXT = '‚„…‹‘’“”•–—›«»';
    private const string WIN = '8284858b919293949596979babbb';
    private const string DOC = '918c83888f908d8e80858489abbb';

    public function testPunctuationUsesTheCorrectPdfEncoding(): void
    {
        $pdf = Pdf::html('<h2>'.self::TEXT.'</h2>')->output();
        self::assertStringContainsString('<'.self::WIN.'> Tj', $pdf);
        self::assertStringContainsString('/Title <'.self::DOC.'>', $pdf);
        $css = '<style>p::before{content:"\201A\201E\2026\2039\2018\2019\201C\201D\2022\2013\2014\203A\AB\BB"}</style>';
        $html = '<p>&sbquo;&bdquo;&hellip;&lsaquo;&lsquo;&rsquo;&ldquo;&rdquo;&bull;&ndash;&mdash;&rsaquo;&laquo;&raquo;</p>';
        self::assertSame(Pdf::html($html)->output(), Pdf::html($css.'<p></p>')->output());
    }

    public function testEachFontMeasuresPunctuationAtItsExactWidth(): void
    {
        $bytes = hex2bin(self::WIN);
        self::assertIsString($bytes);
        foreach (Font::cases() as $font) {
            [$single, $double, $wide, $angle, $bullet, $dash] = match ($font) {
                Font::Courier, Font::CourierOblique, Font::CourierBold, Font::CourierBoldOblique => [600, 600, 600, 600, 600, 600],
                Font::Helvetica, Font::HelveticaOblique => [222, 333, 1000, 333, 350, 556],
                Font::HelveticaBold, Font::HelveticaBoldOblique => [278, 500, 1000, 333, 350, 556],
                Font::TimesRoman => [333, 444, 1000, 333, 350, 500],
                Font::TimesItalic => [333, 556, 889, 333, 350, 500],
                Font::TimesBold, Font::TimesBoldItalic => [333, 500, 1000, 333, 350, 500],
            };
            $expected = [$single, $double, $wide, $angle, $single, $single, $double, $double,
                $bullet, $dash, $wide, $angle, $dash, $dash];
            self::assertSame($expected, array_map(static fn (string $byte) => GlyphWidths::advance($font, $byte), str_split($bytes)));
            $width = array_sum($expected) * 18;
            $breaker = new LineBreaker($font, 18);
            self::assertSame($width, $breaker->advanceIfFits($bytes, $width));
            self::assertNull($breaker->advanceIfFits($bytes, $width - 1));
        }
    }

    public function testQuotedTextMatchesThePrintedReference(): void
    {
        $input = file_get_contents(__DIR__.'/../proof/fixtures/punctuation-print.html');
        $reference = file_get_contents(__DIR__.'/../proof/fixtures/punctuation-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($input)->output());
    }

    #[TestWith(['today’s', 'Today’s'])]
    #[TestWith(['today<span>’</span>s', 'Today’s'])]
    #[TestWith(['<span>today’</span>s', 'Today’s'])]
    #[TestWith(['today<span>’s</span>', 'Today’s'])]
    #[TestWith(['‘one’—‘two’', '‘One’—‘Two’'])]
    #[TestWith(['“one…two”', '“One…Two”'])]
    public function testCapitalizationKeepsWordsWithApostrophesIntact(string $html, string $expected): void
    {
        $actual = $this->pages($html, 'body{text-transform:capitalize}', '')[0][0];
        self::assertSame($this->pages($expected, '', '')[0][0]->text, $actual->text);
        self::assertSame(strip_tags($html), $actual->sourceText());
    }

    #[TestWith(['“<span lang=nl>IJ</span>ssel”', '“IJ'])]
    #[TestWith(['<span lang=nl>“I</span>Jssel”', '“I'])]
    #[TestWith(['«“<span lang=nl>i</span><span lang=nl>j</span>ssel”»', '«“ij'])]
    #[TestWith(['“<span lang=en>I</span><span lang=nl>J</span>ssel”', '“I'])]
    public function testOpeningQuotesDoNotShiftTheLanguageOfTheInitial(string $text, string $expected): void
    {
        foreach (['span', 'p'] as $tag) {
            $content = '<'.$tag.' id=a>'.$text.'</'.$tag.'>';
            $rules = '<style>nav::before{content:target-text("#a",first-letter)}</style>';
            self::assertSame(Pdf::html('<nav>'.$expected.'</nav>'.$content)->output(),
                Pdf::html($rules.'<nav></nav>'.$content)->output());
        }
    }

    #[TestWith(['A—B'])]
    #[TestWith(['A–B'])]
    #[TestWith(['A„B'])]
    #[TestWith(['A‚B'])]
    public function testDashesAndLowQuotesEndTheInitial(string $text): void
    {
        $pdf = Pdf::html('<style>h2{bookmark-label:content(first-letter)}</style><h2>'.$text.'</h2>')->output();
        self::assertStringContainsString('/Title <41>', $pdf);
    }

    public function testPunctuationInCustomPageLabels(): void
    {
        $html = '<style>@page{@top-left{content:counter(page,symbols(cyclic "'.self::TEXT.'"))}}</style>A';
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString('/P <'.self::DOC.'>', $pdf);
        self::assertStringContainsString('<'.self::WIN.'> Tj', $pdf);
    }

    public function testLeadersPrintCompletePatterns(): void
    {
        $rules = 'body{font:20px/25px Courier}p{width:10ch}p::after{content:leader("…") "2"}';
        $this->assertPdfPages($rules, '<p>Fees</p>', ['Fees'.str_repeat("\x85", 5).'2']);
    }

    #[TestWith(['<p>‿</p>'])]
    #[TestWith(['<p>‒</p>'])]
    #[TestWith(['<style>p::after{content:"\85"}</style><p>Fees</p>'])]
    public function testUnsupportedPunctuationStillFails(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }

    public function testEscapedEllipsisInABookmark(): void
    {
        $pdf = Pdf::html('<style>h1{bookmark-label:content() "\2026"}</style><h1>Rates</h1>')->output();
        self::assertStringContainsString('/Title <'.bin2hex('Rates').'83>', $pdf);
    }

    public function testBreakAllAllowsBreaksBesideBullets(): void
    {
        $pages = $this->pages('A•B', 'body{font:20px/25px Courier;word-break:break-all;overflow-wrap:normal}',
            '@page{size:12px 75px;margin:0}');
        self::assertSame(['A', "\x95", 'B'], array_column($pages[0], 'text'));
    }
}
