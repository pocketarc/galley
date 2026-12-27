<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\WrapMode;
use PocketArc\Galley\Layout\LineBreaker;
use PocketArc\Galley\Pdf;
use PocketArc\Galley\WinAnsi;

final class PrintSymbolTest extends PaginationTestCase
{
    private const string TEXT = '†‡ˆ‰˜™¡¦§¨©ª¬®¯°±²³´¶·¸¹º¼½¾¿×÷';
    private const string WIN = '868788899899a1a6a7a8a9aaacaeafb0b1b2b3b4b6b7b8b9babcbdbebfd7f7';
    private const string DOC = '81821a8b1f92a1a6a7a8a9aaacaeafb0b1b2b3b4b6b7b8b9babcbdbebfd7f7';

    public function testSymbolsInPageTextAndBookmarks(): void
    {
        $bytes = WinAnsi::encode(self::TEXT);
        self::assertSame(self::WIN, bin2hex($bytes));
        self::assertSame(self::TEXT, WinAnsi::decode($bytes));
        $pdf = Pdf::html('<h2>'.self::TEXT.'</h2>')->output();
        self::assertStringContainsString('<'.self::WIN.'> Tj', $pdf);
        self::assertStringContainsString('/Title <'.self::DOC.'>', $pdf);
    }

    public function testSymbolWidthsMatchAdobeMetrics(): void
    {
        $text = WinAnsi::encode(self::TEXT);
        foreach (Font::cases() as $font) {
            $width = 19 * match ($font) {
                Font::Courier, Font::CourierOblique, Font::CourierBold, Font::CourierBoldOblique => 18600,
                Font::Helvetica, Font::HelveticaOblique => 16131,
                Font::HelveticaBold, Font::HelveticaBoldOblique => 16170,
                Font::TimesRoman => 15070,
                Font::TimesBold => 15295,
                Font::TimesItalic => 15771,
                Font::TimesBoldItalic => 15283,
            };
            $breaker = new LineBreaker($font, 19);
            self::assertSame($width, $breaker->advanceIfFits($text, $width), $font->value);
            self::assertNull($breaker->advanceIfFits($text, $width - 1), $font->value);
        }
    }

    public function testSymbolEntitiesAndEscapesMatchLiteralText(): void
    {
        $escaped = '\2020\2021\2C6\2030\2DC\2122\A1\A6\A7\A8\A9\AA\AC\AE\AF\B0\B1\B2\B3\B4\B6\B7\B8\B9\BA\BC\BD\BE\BF\D7\F7';
        $html = '<p>&dagger;&Dagger;&circ;&permil;&tilde;&trade;&iexcl;&brvbar;&sect;&uml;&copy;&ordf;&not;&reg;&macr;'
            .'&deg;&plusmn;&sup2;&sup3;&acute;&para;&middot;&cedil;&sup1;&ordm;&frac14;&frac12;&frac34;&iquest;&times;&divide;</p>';
        $expected = Pdf::html('<p>'.self::TEXT.'</p>')->output();
        self::assertSame($expected, Pdf::html($html)->output());
        self::assertSame($expected, Pdf::html('<style>p::before{content:"'.$escaped.'"}</style><p></p>')->output());
    }

    public function testSymbolsInPageLabels(): void
    {
        $css = '<style>@page{@top-left{content:counter(page,symbols(cyclic "'.self::TEXT.'"))}}</style>';
        $pdf = Pdf::html($css.'A')->output();
        self::assertStringContainsString('/P <'.self::DOC.'>', $pdf);
        self::assertStringContainsString('<'.self::WIN.'> Tj', $pdf);
    }

    public function testSymbolsMatchThePrintedReference(): void
    {
        $path = __DIR__.'/../proof/fixtures/print-symbols-';
        $input = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($input)->output());
    }

    public function testBreakAllRecognizesSymbolsInLetterClasses(): void
    {
        foreach (str_split(WinAnsi::encode(self::TEXT)) as $byte) {
            $breakable = !str_contains(WinAnsi::encode('‰¡°±´¿'), $byte);
            self::assertSame($breakable, WrapMode::BreakAllStrict->breaksBetween('A', $byte));
            self::assertSame($breakable, WrapMode::BreakAll->breaksBetween($byte, 'B'));
        }
        $css = 'body{font:20px/25px Courier;word-break:break-all;overflow-wrap:normal}';
        [$page] = $this->pages('A AB×B<br>A AB°B', $css, '@page{size:60px 100px;margin:0}');
        self::assertSame(["A AB\xd7", 'B', 'A A', "B\xb0B"], array_column($page, 'text'));
    }

    #[TestWith(['¿qué? ¡sí!', '¿Qué? ¡Sí!'])]
    #[TestWith(['a<span>·</span>b', 'A·b'])]
    #[TestWith(['a·<span>b</span> ·a', 'A·b ·A'])]
    #[TestWith(['a©b a™b', 'A©B A™B'])]
    #[TestWith(['aªb aºb', 'Aªb Aºb'])]
    public function testSymbolsKeepTheirCaseAndSpacing(string $html, string $expected): void
    {
        $line = $this->pages($html, 'body{text-transform:capitalize}', '')[0][0];
        self::assertSame(WinAnsi::encode($expected), $line->text);
        self::assertSame(strip_tags($html), $line->sourceText());
    }

    #[TestWith(['<p>−</p>'])]
    #[TestWith(['<p>⅛</p>'])]
    #[TestWith(['<style>p::after{content:"\99"}</style><p>A</p>'])]
    #[TestWith(['<style>p::after{content:"\2121"}</style><p>A</p>'])]
    public function testUnsupportedSymbolsStillFail(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }

    public function testSymbolsAfterAByteOrderMark(): void
    {
        $text = '2020202102c6203002dc212200a100a600a700a800a900aa00ac00ae00af00b0'
            .'00b100b200b300b400b600b700b800b900ba00bc00bd00be00bf00d700f7';
        $pdf = Pdf::html('<h2>ï»¿'.self::TEXT.'</h2>')->output();
        self::assertStringContainsString('/Title <feff00ef00bb00bf'.$text.'>', $pdf);
        self::assertStringContainsString('<efbbbf'.self::WIN.'> Tj', $pdf);
        $pdf = Pdf::html('<style>@page{@top-left{content:counter(page,symbols(cyclic "þÿ™"))}}</style>A')->output();
        self::assertStringContainsString('/P <feff00fe00ff2122>', $pdf);
    }

    public function testSymbolsInListMarkers(): void
    {
        $css = 'li::marker{content:"\A7  " counter(list-item) " "}';
        $this->assertPdfPages($css, '<ol><li>A</ol>', ["\xa7 1A"]);
    }
}
