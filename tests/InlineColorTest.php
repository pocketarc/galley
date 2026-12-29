<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class InlineColorTest extends PaginationTestCase
{
    public function testTheHeadingKeepsOneTagAndItsOriginalBookmark(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/inline-color-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([[['INV-2026-012345-PAID', 0, 21]]], $this->lines($pages));
        $line = $pages[0][0];
        self::assertSame('inv-2026-012345-paid', $line->original);
        self::assertSame('000080', $line->color);
        self::assertSame([4 => '800000', 16 => '008000'], $line->colorChanges);
        $pdf = Pdf::html($html)->output();
        self::assertSame(1, substr_count($pdf, '/S /H2 '));
        self::assertSame(1, substr_count($pdf, ' Tm '));
        self::assertStringContainsString('/Title <'.bin2hex('inv-2026-012345-paid').'>', $pdf);
        self::assertStringContainsString("0.501961 0.000000 0.000000 rg\n<".bin2hex('2026-012345-')."> Tj\n"
            ."0.000000 0.501961 0.000000 rg\n/F2 15.00 Tf <".bin2hex('PAID').'> Tj', $pdf);
    }

    public function testNestedSpansRestoreEachParentAndIgnoreHiddenText(): void
    {
        $css = 'body {color:navy} span {color:red} span > span {color:currentColor}'
            .'#paid {color:green!important} @media screen {span {color:yellow!important}}';
        $body = '<p>A<span>B<span>C</span><span id="paid" style="color:blue">D<span hidden>H</span>E</span>F</span>G</p>';
        [[$line]] = $this->pages($body, $css, '');
        self::assertSame('ABCDEFG', $line->text);
        self::assertSame('000080', $line->color);
        self::assertSame([1 => 'ff0000', 3 => '008000', 5 => 'ff0000', 6 => '000080'], $line->colorChanges);
        self::assertNull($line->original);
    }

    public function testColorResumesInsideASpanWhenTheNextSheetIsWider(): void
    {
        $html = '<style>@page {size:60px 40px; margin:0} @page :first {width:30px}</style>'
            .'<p>AB<span style="color:red">CDEFGHIJKLM<span style="color:blue">NOPQRST</span></span>U</p>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([
            [['ABC', 0, 14], ['DEF', 0, 34]],
            [['GHIJKL', 0, 14], ['MNOPQR', 0, 34]],
            [['STU', 0, 14]],
        ], $this->lines($pages));
        $lines = array_merge(...$pages);
        self::assertSame(['000000', 'ff0000', 'ff0000', 'ff0000', '0000ff'], array_column($lines, 'color'));
        self::assertSame([[2 => 'ff0000'], [], [], [1 => '0000ff'], [2 => '000000']], array_column($lines, 'colorChanges'));
        $pdf = Pdf::html($html);
        self::assertCount(3, $pdf->papers);
        self::assertSame(1, substr_count($pdf->output(), '/S /P '));
        self::assertStringContainsString("0.000000 0.000000 0.000000 rg\n<55> Tj", $pdf->output());
    }

    public function testCollapsedSpacesMarkersAndForcedBreaksUseDisplayedOffsets(): void
    {
        $body = "<p>  a   <span style=\"color:red\"> \t b<wbr>c  <span style=\"color:blue\"> d\ne</span>f<br>g</span>h </p>";
        $css = 'p {white-space:pre-line; text-transform:uppercase; width:4ch; font-size:20px}';
        [$lines] = $this->pages($body, $css, '');
        self::assertSame(['A BC', 'D', 'EF', 'GH'], array_column($lines, 'text'));
        self::assertSame(['a bc', 'd', 'ef', 'gh'], array_column($lines, 'original'));
        self::assertSame(['000000', '0000ff', '0000ff', 'ff0000'], array_column($lines, 'color'));
        self::assertSame([[2 => 'ff0000'], [], [1 => 'ff0000'], [1 => '000000']], array_column($lines, 'colorChanges'));
    }

    #[TestWith(['&#12;A', 'A'])]
    #[TestWith(['A <span style="color:red">&#12;B</span>', 'A <span style="color:red">B</span>'])]
    #[TestWith(['A<span style="color:red">&#12;B</span>', 'A<span style="color:red"> B</span>'])]
    public function testFormFeedsCollapseLikeSpacesAtTheStartOfARun(string $body, string $expected): void
    {
        self::assertSame(Pdf::html('<p>'.$expected.'</p>')->output(), Pdf::html('<p>'.$body.'</p>')->output());
    }

    public function testFormFeedsKeepColorOffsetsAlignedWithTheOriginalHeading(): void
    {
        $html = '<h2 style="text-transform:uppercase">&#12;a <span style="color:red">&#12;b</span>c</h2>';
        [[$line]] = $this->pages($html, '', '');
        self::assertSame('A BC', $line->text);
        self::assertSame('a bc', $line->original);
        self::assertSame([2 => 'ff0000', 3 => '000000'], $line->colorChanges);
        self::assertStringContainsString('/Title <'.bin2hex('a bc').'>', Pdf::html($html)->output());
    }

    public function testLastLetterChangesColorAfterSpacingResetsAndTheNextLineIsBlack(): void
    {
        $html = '<style>html {letter-spacing:2px; word-spacing:3px; text-transform:uppercase}</style>'
            .'A <span style="color:green">b</span><span style="color:navy">c</span><br>D';
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString("2.250000 Tw 1.500000 Tc <4120> Tj\n0.000000 0.501961 0.000000 rg\n"
            ."/F2 12.00 Tf <42> Tj\n/F1 12.00 Tf\n0 Tw\n0 Tc\n0.000000 0.000000 0.501961 rg\n"
            ."/F2 12.00 Tf <43> Tj\n/F1 12.00 Tf <20> Tj\n0 g\n/F1 12.00 Tf ", $pdf);
        self::assertSame(2, substr_count($pdf, ' Tm '));
    }

    #[TestWith(['A<span style="color:currentColor">B</span>C', 'ABC'])]
    #[TestWith(['A<span style="color:green"></span>B', 'AB'])]
    #[TestWith(['A<span style="color:green">B</span>C', 'ABC'])]
    #[TestWith(['<span style="color:red">  </span>A  <span style="color:blue">  </span>B', 'A B'])]
    #[TestWith(['A<wbr style="color:red">B<br style="color:red">C', 'AB<br>C'])]
    public function testRedundantColorsDoNotSplitPdfStrings(string $body, string $expected): void
    {
        $style = '<style>body {color:green; text-transform:lowercase}</style>';
        self::assertSame(Pdf::html($style.$expected)->output(), Pdf::html($style.$body)->output());
    }

    public function testChangingColorInsideWordsPreservesJustificationAndWrappingForEveryFace(): void
    {
        $css = '<style>p {width:95px; text-align:justify-all; line-height:22px; letter-spacing:1px}</style>';
        $plain = '<p>Wide words and iii<wbr>WWW fit here</p>';
        $colored = '<p>Wi<span style="color:blue">de words and i</span>ii<wbr>W<span style="color:red">WW fit</span> here</p>';
        foreach (Font::cases() as $face) {
            $layout = static fn (string $html) => iterator_to_array(TextLayout::pages(
                Flow::read($css.$html, new Paper(140, 66, 0), $face)));
            $expected = $layout($plain);
            $actual = $layout($colored);
            self::assertSame($this->lines($expected), $this->lines($actual));
            foreach (['spaceAfter', 'wordSpacingPx', 'letterSpacingPx'] as $property) {
                self::assertSame(array_column(array_merge(...$expected), $property),
                    array_column(array_merge(...$actual), $property));
            }
        }
    }
}
