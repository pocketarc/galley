<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Layout\LineBreaker;
use PocketArc\Galley\Pdf;
use PocketArc\Galley\WinAnsi;

final class LatinTextTest extends PaginationTestCase
{
    private const string UPPER = 'ÀÁÂÃÄÅÆÇÈÉÊËÌÍÎÏÐÑÒÓÔÕÖØÙÚÛÜÝÞŠŒŽŸ';
    private const string LOWER = 'àáâãäåæçèéêëìíîïðñòóôõöøùúûüýþšœžÿ';
    private const string WIN = 'c0c1c2c3c4c5c6c7c8c9cacbcccdcecfd0d1d2d3d4d5d6d8d9dadbdcddde8a8c8e9f'
        .'e0e1e2e3e4e5e6e7e8e9eaebecedeeeff0f1f2f3f4f5f6f8f9fafbfcfdfe9a9c9eff';
    private const string DOC = 'c0c1c2c3c4c5c6c7c8c9cacbcccdcecfd0d1d2d3d4d5d6d8d9dadbdcddde97969998'
        .'e0e1e2e3e4e5e6e7e8e9eaebecedeeeff0f1f2f3f4f5f6f8f9fafbfcfdfe9d9c9eff';

    public function testEveryLatinLetterRoundTrips(): void
    {
        $text = self::UPPER.self::LOWER;
        $bytes = WinAnsi::encode($text);
        self::assertSame(self::WIN, bin2hex($bytes));
        self::assertSame($text, WinAnsi::decode($bytes));
        $pdf = Pdf::html('<h2>'.$text.'</h2>')->output();
        self::assertStringContainsString('<'.self::WIN.'> Tj', $pdf);
        self::assertStringContainsString('/Title <'.self::DOC.'>', $pdf);
    }

    public function testFontWidthsMatchAdobeMetrics(): void
    {
        $bytes = WinAnsi::encode(self::UPPER.self::LOWER);
        foreach (Font::cases() as $font) {
            $advance = match ($font) {
                Font::Courier, Font::CourierOblique, Font::CourierBold, Font::CourierBoldOblique => 40800,
                Font::Helvetica, Font::HelveticaOblique => 41071,
                Font::HelveticaBold, Font::HelveticaBoldOblique => 42285,
                Font::TimesRoman => 38102,
                Font::TimesBold => 40001,
                Font::TimesItalic => 37162,
                Font::TimesBoldItalic => 38667,
            };
            $breaker = new LineBreaker($font, 17);
            $width = 17 * $advance;
            self::assertSame($width, $breaker->advanceIfFits($bytes, $width), $font->value);
            self::assertNull($breaker->advanceIfFits($bytes, $width - 1), $font->value);
        }
    }

    #[TestWith(['uppercase', self::LOWER, self::UPPER])]
    #[TestWith(['lowercase', self::UPPER, self::LOWER])]
    public function testCaseChangesKeepTheOriginalSpelling(string $case, string $source, string $expected): void
    {
        $line = $this->pages($source, 'body{text-transform:'.$case.'}', '')[0][0];
        self::assertSame(WinAnsi::encode($expected), $line->text);
        self::assertSame($source, $line->sourceText());
    }

    #[TestWith(['é<span>cole</span>', 'École'])]
    #[TestWith(['é<span>’</span>cole', 'É’cole'])]
    #[TestWith(['<span>é</span>té naïve œuvre', 'Été Naïve Œuvre'])]
    #[TestWith(['café-<span>résumé</span>', 'Café-Résumé'])]
    public function testCapitalizeRecognizesAccentedWordsAcrossSpans(string $html, string $expected): void
    {
        $line = $this->pages($html, 'body{text-transform:capitalize}', '')[0][0];
        self::assertSame(WinAnsi::encode($expected), $line->text);
        self::assertSame(strip_tags($html), $line->sourceText());
    }

    public function testLatinTextMatchesThePrintedReference(): void
    {
        $path = __DIR__.'/../proof/fixtures/latin-letters-';
        $input = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($input)->output());
    }

    public function testBookmarksAndRunningTitlesKeepTheOriginalText(): void
    {
        $body = '<h2 id=a style="text-transform:uppercase">école</h2>';
        $rules = '<style>h2 {string-set:t content()} @page{@top-left{content:string(t)}}'
            .'nav::before{content:target-text("#a",first-letter)}</style>';
        $pdf = Pdf::html($rules.'<nav></nav>'.$body)->output();
        self::assertStringContainsString('/Title <e9636f6c65>', $pdf);
        self::assertStringContainsString('<c9434f4c45> Tj', $pdf);
        self::assertSame(Pdf::html('<style>@page{@top-left{content:"école"}}</style><nav>é</nav>'.$body)->output(), $pdf);
    }

    #[TestWith(['<p>cafē</p>'])]
    #[TestWith(['<p>cafe&#x301;</p>'])]
    #[TestWith(['<p>ẞ</p>'])]
    #[TestWith(['<style>p::before{content:"\113"}</style><p>A</p>'])]
    public function testUnsupportedLettersStillFail(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }

    public function testAccentedLettersWrapAtGlyphBoundaries(): void
    {
        $css = 'body{font:20px/25px Courier;word-break:break-all;overflow-wrap:normal;text-transform:uppercase}';
        $pages = $this->pages('é<span>œ</span>ÿ', $css, '@page{size:12px 75px;margin:0}');
        self::assertSame(["\xc9", "\x8c", "\x9f"], array_column($pages[0], 'text'));
        self::assertSame(['é', 'œ', 'ÿ'], array_map(static fn ($line) => $line->sourceText(), $pages[0]));
    }

    public function testEscapesAndEntitiesMatchLiteralLetters(): void
    {
        $css = '<style>p::before{content:"caf\0000e9  \152\153\160\161\17d\17e\178\ff"}</style>';
        $expected = Pdf::html('<p>café ŒœŠšŽžŸÿ</p>')->output();
        self::assertSame($expected, Pdf::html($css.'<p></p>')->output());
        self::assertSame($expected, Pdf::html('<p>caf&eacute; &OElig;&oelig;&Scaron;&scaron;&#x17d;&#x17e;&Yuml;&yuml;</p>')->output());
    }

    public function testWinAnsiBytesDoNotMergeIntoUtf8Characters(): void
    {
        $css = '<style>@counter-style A{system:cyclic;symbols:"â€‹";pad:4 "À"}'
            .'p::before{content:counter(n,A)}</style>';
        self::assertSame(Pdf::html('<p>Àâ€‹</p>')->output(), Pdf::html($css.'<p></p>')->output());
    }

    public function testLettersKeepTheirWidthsNextToNonbreakingSpaces(): void
    {
        $line = $this->pages('Â&nbsp;é&shy;ÿ', 'body{text-transform:lowercase}', '')[0][0];
        self::assertSame("\xe2 \xe9\xff", $line->text);
        self::assertSame('Â éÿ', $line->sourceText());
    }

    public function testLatinLettersInCustomCounters(): void
    {
        $css = '<style>@page{@top-left{content:counter(page,symbols(cyclic "ŠŒŽŸ"))}}</style>';
        $pdf = Pdf::html($css.'A')->output();
        self::assertStringContainsString('/P <97969998>', $pdf);
        self::assertStringContainsString('<8a8c8e9f> Tj', $pdf);
    }

    public function testLetterCaseMappingInThePdf(): void
    {
        $pdf = Pdf::html('<p style="text-transform:uppercase">'.self::LOWER.'</p>')->output();
        self::assertStringContainsString('<'.substr(self::WIN, 0, 68).'> Tj', $pdf);
        foreach (['<C0> <D6> <00E0>', '<D8> <DE> <00F8>', '<E0> <F6> <00C0>', '<F8> <FE> <00D8>',
            '<8A> <0161>', '<8C> <0153>', '<8E> <017E>', '<9A> <0160>', '<9C> <0152>', '<9E> <017D>',
            '<9F> <00FF>', '<FF> <0178>'] as $mapping) {
            self::assertStringContainsString($mapping, $pdf);
        }
    }

    public function testDocumentLabelsThatStartWithAByteOrderMark(): void
    {
        $css = '<style>@page{@top-left{content:counter(page,symbols(cyclic "ÿþé"))}}'
            .'h2{bookmark-label:"þ" content()}</style>';
        $pdf = Pdf::html($css.'<h2>ÿ€ŠŒŽŸ—</h2>')->output();
        self::assertStringContainsString('/P <feff00ff00fe00e9>', $pdf);
        self::assertStringContainsString('/Title <feff00fe00ff20ac01600152017d01782014>', $pdf);
        $prefix = "\xfe\xff";
        self::assertSame('feff00fe00ff'.str_repeat('00e9', 32764), WinAnsi::labelHex($prefix.str_repeat("\xe9", 32764)));
        self::assertSame('feff00fe00ff'.str_repeat('00e9', 32761).'002e002e002e', WinAnsi::labelHex($prefix.str_repeat("\xe9", 32765)));
    }
}
