<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Font;
use PocketArc\Galley\GlyphWidths;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\LineBreaker;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class HelveticaTest extends TestCase
{
    public function testPrintableAsciiMatchesHelveticaWinAnsiWidths(): void
    {
        // The expected widths come from Poppler's bounding boxes for Helvetica with WinAnsi encoding
        // and match Ghostscript's `stringwidth` results at 1,000 points.
        $glyphsByAdvance = [
            191 => "'",
            222 => 'ijl',
            260 => '|',
            278 => ' !,./:;I[\\]ft',
            333 => '()-`r',
            334 => '{}',
            355 => '"',
            389 => '*',
            469 => '^',
            500 => 'Jcksvxyz',
            556 => '#$0123456789?L_abdeghnopqu',
            584 => '+<=>~',
            611 => 'FTZ',
            667 => '&ABEKPSVXY',
            722 => 'CDHNRUw',
            778 => 'GOQ',
            833 => 'Mm',
            889 => '%',
            944 => 'W',
            1015 => '@',
        ];
        $text = implode('', array_map('chr', range(32, 126)));
        self::assertEqualsCanonicalizing(str_split($text), str_split(implode('', $glyphsByAdvance)));
        $breaker = new LineBreaker(Font::Helvetica, 16);
        self::assertSame(50058 * 16, $breaker->advanceIfFits($text, 50058 * 16));
        self::assertNull($breaker->advanceIfFits($text, 50058 * 16 - 1));
        self::assertSame(191, GlyphWidths::minimum(Font::Helvetica));
        self::assertFalse($breaker->fitsCharacter(3));
        self::assertTrue($breaker->fitsCharacter(4));
        foreach ($glyphsByAdvance as $advance => $glyphs) {
            foreach (str_split($glyphs) as $glyph) {
                self::assertSame($advance, GlyphWidths::advance(Font::Helvetica, $glyph), $glyph);
                self::assertSame($advance * 16, $breaker->advanceIfFits($glyph, $advance * 16), $glyph);
                self::assertNull($breaker->advanceIfFits($glyph, $advance * 16 - 1), $glyph);
            }
        }
    }

    public function testTheBodyAndFooterBothFitTenDigitsExactly(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/helvetica/widths-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html, font: Font::Helvetica);
        self::assertCount(1, $pdf->papers);
        self::assertSame(139, $pdf->paper->printableWidthPx);
        self::assertSame($pdf->output(), Pdf::html($html, new Paper(), Font::Helvetica)->output());
        self::assertStringContainsString('/BaseFont /Helvetica /Encoding /WinAnsiEncoding', $pdf->output());
        self::assertStringNotContainsString('/BaseFont /Courier', $pdf->output());
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(), Font::Helvetica)));
        self::assertSame(['0123456789', 'Wii', 'i'], array_column($pages[0], 'text'));
        self::assertEquals([40, 40, 40], array_column($pages[0], 'leftPx'));
        self::assertStringContainsString('30.00 9.00 Tm <'.bin2hex('0000000000').'> Tj', $pdf->output());
    }

    public function testDigitWidthsUseTheSelectedFontInEveryContext(): void
    {
        foreach (['ch', 'rch'] as $unit) {
            $length = Length::parse('10'.$unit);
            self::assertNotNull($length);
            self::assertSame(139, $length->resolve(25, font: Font::Helvetica));
            self::assertSame(125, $length->resolve(25, font: Font::TimesRoman));
            self::assertSame(150, $length->resolve(25, font: Font::Courier));
            self::assertSame(139, $length->resolve(25, font: Font::Helvetica));
            $html = '<style>html {font-size:25px} @media (width:31.25'.$unit.') {'
                .'@page {margin:0 10'.$unit.' 0 0} }</style>X';
            $pdf = Pdf::html($html, new Paper(278, 120, 0), Font::Helvetica);
            self::assertSame(139, $pdf->paper->marginRightPx);
        }
    }

    public function testCaseChangesAndPageNumbersKeepTheSelectedFont(): void
    {
        $html = '<style>@page {size:100px 80px; margin:0 0 20px; @bottom-right {content:counter(page)}}'
            .'h1 {text-transform:uppercase} p {break-before:page}</style><h1>order 17</h1><p>Paid</p>';
        $pdf = Pdf::html($html, font: Font::Helvetica);
        self::assertCount(2, $pdf->papers);
        self::assertSame(2, substr_count($pdf->output(), '/BaseFont /Helvetica /Encoding /WinAnsiEncoding'));
        self::assertSame(1, substr_count($pdf->output(), '/Title <'.bin2hex('order 17').'>'));
        self::assertStringContainsString('/ToUnicode ', $pdf->output());
        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $streams);
        foreach (['1', '2'] as $index => $number) {
            self::assertStringContainsString('68.328000 4.50 Tm <'.bin2hex($number).'> Tj', $streams[1][$index]);
        }
    }

    public function testRightAlignmentIncludesWordAndLetterSpacing(): void
    {
        $html = '<p style="width:20px;text-align:right;word-spacing:2px;letter-spacing:1px">i i</p>';
        $flow = Flow::read($html, new Paper(marginPx: 0), Font::Helvetica);
        [$page] = iterator_to_array(TextLayout::pages($flow));
        self::assertCount(1, $page);
        self::assertEqualsWithDelta(4.448, $page[0]->leftPx, 0.000001);
        self::assertSame(2.0, $page[0]->wordSpacingPx);
        self::assertSame(1.0, $page[0]->letterSpacingPx);
    }

    public function testAWideCharacterCanForceAPageBreak(): void
    {
        $paper = new Paper(20, 20, 0);
        $pdf = Pdf::html('Wiii', $paper, Font::Helvetica);
        self::assertCount(2, $pdf->papers);
        preg_match_all('/<([0-9a-f]+)> Tj/', $pdf->output(), $text);
        self::assertSame(['Wi', 'ii'], array_map('hex2bin', $text[1]));
        self::assertSame(1, substr_count($pdf->output(), '/S /P '));
    }

    #[TestWith(['<p style="width:10ch">0123456789</p>'])]
    #[TestWith(['<p style="width:16px">@</p>'])]
    #[TestWith(['<p style="width:3px"></p>'])]
    #[TestWith(['<p style="letter-spacing:-4px">Wi</p>'])]
    #[TestWith(['<p style="word-spacing:-5px">i i</p>'])]
    #[TestWith(['<style>html {font-size:25px} @page {size:138px 100px; margin:0 0 32px;'
        .'@bottom-left {content:"0000000000"}} </style>X'])]
    public function testLengthsAndOverflowUseHelveticaMetrics(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html, font: Font::Helvetica);
    }
}
