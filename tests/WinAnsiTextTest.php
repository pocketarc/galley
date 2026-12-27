<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\GlyphWidths;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;
use PocketArc\Galley\WinAnsi;

final class WinAnsiTextTest extends PaginationTestCase
{
    public function testEveryPrintableWinAnsiCharacterRoundTrips(): void
    {
        $bytes = '';
        for ($code = 32; $code <= 255; ++$code) {
            if (!in_array($code, [127, 129, 141, 143, 144, 157, 160, 173], true)) {
                $bytes .= chr($code);
            }
        }
        $letters = WinAnsi::decode($bytes);
        self::assertSame(216, strlen($bytes));
        self::assertSame(0, preg_match(WinAnsi::NONPRINTING, $letters));
        self::assertSame($bytes, WinAnsi::encode($letters));
        $pdf = Pdf::html('<p>A'.htmlspecialchars($letters).'B</p>', new Paper(3000, 200, 0))->output();
        self::assertStringContainsString('<41'.bin2hex($bytes).'42> Tj', $pdf);
    }

    public function testAllBuiltInFontsMeasureSharpSAndTheTwoOtherLetters(): void
    {
        foreach (Font::cases() as $font) {
            $expected = match ($font) {
                Font::Courier, Font::CourierBold, Font::CourierOblique, Font::CourierBoldOblique => [600, 600, 600],
                Font::Helvetica, Font::HelveticaOblique => [611, 556, 556],
                Font::HelveticaBold, Font::HelveticaBoldOblique => [611, 611, 556],
                Font::TimesRoman, Font::TimesItalic => [500, 500, 500],
                Font::TimesBold => [556, 556, 500],
                Font::TimesBoldItalic => [500, 576, 500],
            };
            self::assertSame($expected, array_map(static fn ($byte) => GlyphWidths::advance($font, $byte),
                str_split(WinAnsi::encode('ßµƒ'))));
        }
    }

    public function testLettersMatchEntitiesAndEscapes(): void
    {
        $pdf = Pdf::html('<h2>ßµƒ</h2>')->output();
        self::assertStringContainsString('<dfb583> Tj', $pdf);
        self::assertStringContainsString('/Title <dfb586>', $pdf);
        self::assertSame($pdf, Pdf::html('<h2>&szlig;&micro;&fnof;</h2>')->output());
        $css = '<style>h2{bookmark-label:content(before)}h2::before{content:"\DF\B5\192"}</style>';
        self::assertSame($pdf, Pdf::html($css.'<h2></h2>')->output());
        self::assertStringContainsString('/Title <feff00fe00ff019200b500df>', Pdf::html('<h2>þÿƒµß</h2>')->output());
    }

    #[TestWith(['uppercase', 'Straße', 'STRASSE'])]
    #[TestWith(['uppercase', 'Größe', 'GRÖSSE'])]
    #[TestWith(['uppercase', 'weiß', 'WEISS'])]
    #[TestWith(['lowercase', 'Straße µ ƒ', 'straße µ ƒ'])]
    #[TestWith(['capitalize', 'ßa Straße ßß', 'Ssa Straße Ssß'])]
    #[TestWith(['capitalize', 'aµ aƒ aß', 'Aµ Aƒ Aß'])]
    public function testCaseChangesPreserveTheSourceText(string $case, string $text, string $expected): void
    {
        $line = $this->pages($text, 'body{text-transform:'.$case.'}', '')[0][0];
        self::assertSame(WinAnsi::encode($expected), $line->text);
        self::assertSame($text, $line->sourceText());
    }

    #[TestWith([''])]
    #[TestWith(['word-break:break-all;overflow-wrap:normal'])]
    #[TestWith(['line-break:anywhere'])]
    #[TestWith(['overflow-wrap:anywhere'])]
    public function testSharpSStaysTogetherAtLineBreaks(string $rule): void
    {
        $css = 'body{font:20px/25px Courier;text-transform:uppercase;'.$rule.'}';
        [$page] = $this->pages('A<span>ß</span>B', $css, '@page{size:24px 75px;margin:0}');
        self::assertSame(['A', 'SS', 'B'], array_column($page, 'text'));
        self::assertSame('ß', $page[1]->sourceText());
    }

    public function testSharpSCannotFitInASingleColumn(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>body{font:20px Courier;text-transform:uppercase;line-break:anywhere}p{width:1ch}</style><p>ß</p>');
    }

    public function testLetterSpacingKeepsOneCopyOfSharpS(): void
    {
        $pdf = Pdf::html('<p style="letter-spacing:1px;text-transform:uppercase">Maß</p>')->output();
        self::assertStringContainsString("/Span << /ActualText <df> >> BDC\n<53> Tj\n0 Tc\n<53> Tj\nEMC", $pdf);
        self::assertSame(1, substr_count($pdf, '/ActualText'));
    }

    public function testRunningTitlesAndBookmarksKeepTheOriginalSpelling(): void
    {
        $css = '<style>@page{@top-left{content:string(t)}}h2{string-set:t content();text-transform:uppercase}</style>';
        $pdf = Pdf::html($css.'<h2>Straße</h2>')->output();
        self::assertStringContainsString('/Title <53747261df65>', $pdf);
        self::assertStringContainsString('<53747261df65> Tj', $pdf);
        self::assertStringContainsString("/ActualText <df> >> BDC\n<5353> Tj\nEMC", $pdf);
    }

    #[TestWith(['<p style="text-transform:uppercase">25 µm</p>'])]
    #[TestWith(['<p style="text-transform:uppercase">aƒ</p>'])]
    #[TestWith(['<p style="text-transform:capitalize">µm</p>'])]
    #[TestWith(['<p style="text-transform:capitalize">ƒa</p>'])]
    #[TestWith(['<style>@page{@top-left{content:"µ";text-transform:uppercase}}</style>A'])]
    public function testUnsupportedCaseChangesFail(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Galley cannot print uppercase µ or ƒ with its built-in fonts.');
        Pdf::html($html);
    }

    #[TestWith(['ß<span>a</span>', 'Ssa'])]
    #[TestWith(['a<span>ß</span>b', 'Aßb'])]
    #[TestWith(['<b>ß</b>’<span>a</span>', 'Ss’a'])]
    #[TestWith(['<b style="text-transform:none">µ</b><span>m</span>', 'µm'])]
    #[TestWith(['<span style="text-transform:none">ƒ</span> <span>a</span>', 'ƒ A'])]
    public function testCaseChangesInAdjacentSpans(string $html, string $expected): void
    {
        $line = $this->pages($html, 'body{text-transform:capitalize}', '')[0][0];
        self::assertSame(WinAnsi::encode($expected), $line->text);
        self::assertSame(strip_tags($html), $line->sourceText());
    }

    public function testLettersMatchThePrintedReference(): void
    {
        $path = __DIR__.'/../proof/fixtures/winansi-letters-';
        $input = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        self::assertSame($this->lines($this->pages($reference, '', '')), $this->lines($this->pages($input, '', '')));
    }

    public function testSharpSInLeadersAndCustomCounters(): void
    {
        $rules = 'body{font:20px/25px Courier;text-transform:uppercase}p{width:8ch}p::after{content:leader("ß")"B"}';
        $line = $this->pages('<p>A</p>', $rules, '')[0][0];
        self::assertSame('ASSSSB', $line->text);
        self::assertSame('AßßB', $line->sourceText());
        $pdf = Pdf::html('<style>@page{@top-left{content:counter(page,symbols(cyclic "ß"));text-transform:uppercase}}</style>A')->output();
        self::assertStringContainsString('/P <df>', $pdf);
        self::assertStringContainsString("/ActualText <df> >> BDC\n<5353> Tj", $pdf);
    }

    public function testSharpSWithSoftHyphens(): void
    {
        $css = 'body{font:20px/25px Courier;text-transform:uppercase}';
        [$page] = $this->pages('ß&shy;ß', $css, '@page{size:36px 50px;margin:0}');
        self::assertSame(['SS-', 'SS'], array_column($page, 'text'));
        self::assertSame('ßß', $page[0]->sourceText().$page[1]->sourceText());
    }

    public function testSharpSAcrossPageWidths(): void
    {
        $css = 'body{font:20px/25px Courier;text-transform:uppercase}';
        $rules = '@page{size:24px 100px;margin:0}@page :first{size:36px 25px}';
        [$first, $rest] = $this->pages('AßBßA', $css, $rules);
        self::assertSame(['ASS'], array_column($first, 'text'));
        self::assertSame(['B', 'SS', 'A'], array_column($rest, 'text'));
        self::assertSame('Aß', $first[0]->sourceText());
        self::assertSame('ß', $rest[1]->sourceText());
    }

    public function testSharpSInMarginBoxes(): void
    {
        $pdf = Pdf::html('<style>@page{@top-left{content:"ßa";text-transform:capitalize}}</style>A')->output();
        self::assertStringContainsString("/ActualText <df> >> BDC\n<5373> Tj\nEMC\n<61> Tj", $pdf);
    }

    public function testSharpSAtThePdfStringLimit(): void
    {
        $body = '<html style="font-size:1px"><p style="text-transform:uppercase">'.str_repeat('I', 65534).'ßB</p></html>';
        $pdf = Pdf::html($body, new Paper(19200, 100, 0), Font::Helvetica)->output();
        self::assertStringContainsString('<'.str_repeat('49', 65534)."> Tj\n/Span << /ActualText <df> >> BDC\n<5353> Tj\nEMC", $pdf);
    }
}
