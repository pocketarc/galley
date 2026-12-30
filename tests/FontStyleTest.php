<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\GlyphWidths;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\LineBreaker;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class FontStyleTest extends PaginationTestCase
{
    #[TestWith(['valid', 17])]
    #[TestWith(['invalid', 2])]
    #[TestWith(['computed', 17])]
    public function testUpstreamFontStyles(string $kind, int $count): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-fonts/parsing/font-style-'.$kind.'.html');
        self::assertIsString($html);
        $pattern = '~test_'.$kind.'_value\(\'font-style\', \'([^\']+)\'~';
        self::assertSame($count, preg_match_all($pattern, $html, $cases));
        $accepted = [];
        foreach ($cases[1] as $value) {
            $input = '<style>html {font-style:'.$value.'}</style>X';
            try {
                $accepted[$value] = Flow::read($input, new Paper(), Font::TimesItalic)->font;
            } catch (InvalidArgumentException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
        self::assertSame($kind === 'invalid' ? [] : [
            'normal' => Font::TimesRoman,
            'italic' => Font::TimesItalic,
            'oblique' => Font::TimesItalic,
        ], $accepted);
    }

    #[TestWith([Font::Courier, Font::CourierOblique, 57000, 600, 426, 562])]
    #[TestWith([Font::CourierBold, Font::CourierBoldOblique, 57000, 600, 439, 562])]
    #[TestWith([Font::TimesRoman, Font::TimesItalic, 47816, 214, 441, 653])]
    #[TestWith([Font::TimesBold, Font::TimesBoldItalic, 48863, 220, 462, 669])]
    #[TestWith([Font::Helvetica, Font::HelveticaOblique, 50058, 191, 523, 718])]
    #[TestWith([Font::HelveticaBold, Font::HelveticaBoldOblique, 52367, 238, 532, 718])]
    public function testUprightAndSlantedFaces(
        Font $upright,
        Font $slanted,
        int $total,
        int $minimum,
        int $xHeight,
        int $capHeight,
    ): void {
        self::assertFalse($upright->isSlanted());
        self::assertTrue($slanted->isSlanted());
        self::assertSame($slanted, $upright->withSlant(true));
        self::assertSame($upright, $slanted->withSlant(false));
        self::assertSame($upright->isBold(), $slanted->isBold());
        self::assertSame($upright->withBold(true)->withSlant(true), $slanted->withBold(true));
        self::assertSame($upright->withBold(false)->withSlant(true), $slanted->withBold(false));
        self::assertSame($minimum, GlyphWidths::minimum($slanted));
        $widths = array_map(static fn (int $code) => GlyphWidths::advance($slanted, chr($code)), range(32, 126));
        self::assertSame($total, array_sum($widths));
        self::assertSame($xHeight, $slanted->xHeight());
        self::assertSame($capHeight, $slanted->capHeight());

        $html = '<style>@page {margin:20px; @bottom-right {content:"Paid"}}'
            .'h1 {text-transform:uppercase; letter-spacing:1px}</style><h1>aBc</h1>';
        $expected = Pdf::html($html, font: $slanted)->output();
        self::assertSame(2, substr_count($expected, '/BaseFont /'.$slanted->value.' '));
        self::assertStringContainsString('/Title <'.bin2hex('aBc').'>', $expected);
        foreach (['italic', 'OBLIQUE'] as $style) {
            $input = '<html style="font-style:'.$style.'">'.$html;
            self::assertSame($expected, Pdf::html($input, font: $upright)->output());
        }
        $normal = '<html style="font-style:normal">'.$html;
        self::assertSame(Pdf::html($html, font: $upright)->output(), Pdf::html($normal, font: $slanted)->output());
    }

    #[TestWith([Font::TimesItalic, [
        214 => "'",
        250 => ' ,.',
        275 => '|',
        278 => '/\\fijlt',
        333 => '!()-:;I`',
        389 => '[]rsz',
        400 => '{}',
        420 => '"',
        422 => '^',
        444 => 'Jcekvxy',
        500 => '#$*0123456789?S_abdghnopqu',
        541 => '~',
        556 => 'LTYZ',
        611 => 'ABEFPRVX',
        667 => 'CKNw',
        675 => '+<=>',
        722 => 'DGHOQUm',
        778 => '&',
        833 => '%MW',
        920 => '@',
    ]])]
    #[TestWith([Font::TimesBoldItalic, [
        220 => '|',
        250 => ' ,.',
        278 => '\'/\\ijlt',
        333 => '()-:;[]`f',
        348 => '{}',
        389 => '!Irsz',
        444 => 'cevy',
        500 => '#$*0123456789?J_abdgkopqx',
        555 => '"',
        556 => 'Shnu',
        570 => '+<=>^~',
        611 => 'LPTYZ',
        667 => 'ABCEFKRVXw',
        722 => 'DGNOQU',
        778 => '&Hm',
        832 => '@',
        833 => '%',
        889 => 'MW',
    ]])]
    public function testItalicWinAnsiGlyphWidthsMatchAdobeMetrics(Font $font, array $glyphsByAdvance): void
    {
        // For Adobe Core 14 fonts, WinAnsi maps 39 to quotesingle and 96 to grave.
        $ascii = implode('', array_map('chr', range(32, 126)));
        self::assertEqualsCanonicalizing(str_split($ascii), str_split(implode('', $glyphsByAdvance)));
        $breaker = new LineBreaker($font, 16);
        foreach ($glyphsByAdvance as $advance => $glyphs) {
            foreach (str_split($glyphs) as $glyph) {
                self::assertSame($advance, GlyphWidths::advance($font, $glyph), $glyph);
                self::assertSame($advance * 16, $breaker->advanceIfFits($glyph, $advance * 16), $glyph);
                self::assertNull($breaker->advanceIfFits($glyph, $advance * 16 - 1), $glyph);
            }
        }
    }

    public function testItalicWidthsChangeLineBreaksAndLabelPositions(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/font-style-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([[
            ['Order 17', 20, 34],
            ['WW', 20, 54],
            ['W', 20, 74],
            ['W', 20, 94],
            ['W', 20, 114],
            ['W', 20, 134],
            ['Paid', 20, 154],
            ['0123456789', 20, 174],
        ]], $this->lines($pages));
        self::assertSame([
            Font::TimesBoldItalic, Font::TimesItalic, Font::TimesRoman, Font::TimesRoman,
            Font::TimesBoldItalic, Font::TimesBoldItalic, Font::HelveticaOblique, Font::CourierBoldOblique,
        ], array_column($pages[0], 'font'));
        $pdf = Pdf::html($html)->output();
        self::assertSame(5, substr_count($pdf, '/BaseFont '));
        self::assertStringContainsString('/F1 12.00 Tf 1 0 0 1 112.332000 4.50 Tm <'.bin2hex('Paid').'> Tj', $pdf);
    }

    public function testFamilyWeightAndStyleInheritSeparatelyAcrossAvoidanceRetries(): void
    {
        $input = '<style>body {font-family:Times; font-weight:900} div {font-style:normal; font-weight:lighter}'
            .'section {font-family:Helvetica; font-style:italic !important; break-inside:avoid}'
            .'p {font-family:Courier; font-weight:lighter}</style>'
            .'<div>A<section style="font-style:normal">X<p>X</p></section>A</div><p>X</p>';
        $flow = Flow::read($input, new Paper(100, 60, 0), Font::CourierOblique);
        $retry = $flow->withoutAvoidance();
        self::assertNotNull($retry);
        foreach ([$flow, $retry] as $layout) {
            $pages = iterator_to_array(TextLayout::pages($layout));
            self::assertCount(2, $pages);
            self::assertSame([
                Font::TimesBold, Font::HelveticaBoldOblique, Font::CourierOblique, Font::TimesBold, Font::CourierBoldOblique,
            ], array_column(array_merge(...$pages), 'font'));
        }
    }

    public function testLocalAndRootHeightsUseTheSelectedFace(): void
    {
        $input = '<style>html {font-family:Times; font-size:100px; font-style:italic}'
            .'p {width:10ex; height:10cap; background:green} p + p {font-weight:bold}'
            .'p:last-child {font-style:normal; width:10rex; height:10rcap}</style><p></p><p></p><p></p>';
        [$page] = iterator_to_array(TextLayout::pages(Flow::read($input, new Paper(800, 2000, 0))));
        self::assertSame([441, 462, 441], array_column($page, 'widthPx'));
        self::assertSame([653, 669, 653], array_column($page, 'heightPx'));
    }

    #[TestWith(['span {font-style:oblique 10deg}'])]
    #[TestWith(['@page {font-style:oblique 10deg}'])]
    #[TestWith(['@page {@bottom-center {font-style:italic oblique}}'])]
    #[TestWith(['@media screen {p {font-style:bold}}'])]
    #[TestWith(['p {font-style:italic normal}'])]
    #[TestWith(['p {font-style:oblique 0}'])]
    #[TestWith(['p {font-style:inherit italic}'])]
    #[TestWith(['p {font-style:oblique 91deg}'])]
    public function testUnsupportedValuesAndContextsFail(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p><span>X</span></p>');
    }
}
