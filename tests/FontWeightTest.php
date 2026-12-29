<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\FontWeight;
use PocketArc\Galley\Font;
use PocketArc\Galley\GlyphWidths;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class FontWeightTest extends PaginationTestCase
{
    #[TestWith(['valid', 22, 17])]
    #[TestWith(['invalid', 5, 0])]
    #[TestWith(['computed', 21, 15])]
    public function testUpstreamWeights(string $kind, int $count, int $accepted): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-fonts/parsing/font-weight-'.$kind.'.html');
        self::assertIsString($html);
        $pattern = '~test_'.$kind.'_value\(\'font-weight\', \'([^\']+)\'(?:, \'([^\']+)\')?\);~';
        self::assertSame($count, preg_match_all($pattern, $html, $cases, PREG_SET_ORDER));
        $supported = 0;
        foreach ($cases as $case) {
            $value = $case[1];
            $input = '<style>html {font-weight:'.$value.'}</style>X';
            if ($kind === 'invalid' || str_starts_with($value, 'calc(')) {
                try {
                    Flow::read($input, new Paper());
                    self::fail($value);
                } catch (InvalidArgumentException $error) {
                    self::assertNotEmpty($error->getMessage());
                }
                continue;
            }

            ++$supported;
            $parsed = FontWeight::parse($value);
            self::assertSame($value, $parsed);
            $expected = $case[2] ?? match ($value) {
                'normal' => '400',
                'bold', 'bolder' => '700',
                'lighter' => '100',
                default => $value,
            };
            self::assertSame($expected, FontWeight::resolve($parsed, '400'));
            self::assertSame($expected > 500, Flow::read($input, new Paper())->font->isBold(), $value);
        }
        self::assertSame($accepted, $supported);
    }

    public function testUpstreamRelativeWeights(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-fonts/parsing/font-weight-computed.html');
        self::assertIsString($html);
        $pattern = '~test_relative\(\'(\w+)\', \'(\d+)\', \'(\d+)\'\);~';
        self::assertSame(38, preg_match_all($pattern, $html, $cases, PREG_SET_ORDER));
        foreach ($cases as [$case, $value, $parent, $expected]) {
            self::assertSame($expected, FontWeight::resolve($value, $parent), $case);
            $input = '<div style="font-weight:'.$parent.'"><p style="font-weight:'.$value.'">X</p></div>';
            [$page] = $this->pages($input);
            self::assertSame($expected > 500 ? Font::CourierBold : Font::Courier, $page[0]->font, $case);
        }
    }

    #[TestWith(['+00050.00e1', '500', Font::Courier])]
    #[TestWith(['.1e1', '1', Font::Courier])]
    #[TestWith(['1E+3', '1000', Font::CourierBold])]
    #[TestWith(['499.9999999999999999999', '499.9999999999999999999', Font::Courier])]
    #[TestWith(['500.0000000000000000001', '500.0000000000000000001', Font::CourierBold])]
    public function testExactNumericWeights(string $value, string $expected, Font $face): void
    {
        self::assertSame($expected, FontWeight::parse($value));
        self::assertSame($face, Flow::read('<html style="font-weight:'.$value.'">X', new Paper())->font);
    }

    #[TestWith(['99.99999999999999999', 'lighter', '99.99999999999999999'])]
    #[TestWith(['349.99999999999999999', 'bolder', '400'])]
    #[TestWith(['549.99999999999999999', 'bolder', '700'])]
    #[TestWith(['749.99999999999999999', 'lighter', '400'])]
    #[TestWith(['899.99999999999999999', 'bolder', '900'])]
    public function testRelativeWeightsRetainTheDecimalBoundary(string $parent, string $value, string $expected): void
    {
        self::assertSame($expected, FontWeight::resolve($value, $parent));
    }

    public function testRelativeWeightsAffectWrappingAndKeepTheRootFaceForPageLabels(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/font-weight-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([[
            ['Order 17', 20, 34],
            ['iii', 20, 54],
            ['i', 20, 74],
            ['iiii', 20, 94],
            ['0123456789', 20, 114],
        ]], $this->lines($pages));
        self::assertSame([
            Font::TimesBold, Font::HelveticaBold, Font::HelveticaBold, Font::Helvetica, Font::CourierBold,
        ], array_column($pages[0], 'font'));
        $pdf = Pdf::html($html)->output();
        self::assertSame(4, substr_count($pdf, '/BaseFont '));
        self::assertStringContainsString('/BaseFont /Times-Bold ', $pdf);
        self::assertStringContainsString('/F1 12.00 Tf 1 0 0 1 111.66 4.50 Tm <'.bin2hex('Paid').'> Tj', $pdf);
    }

    #[TestWith([Font::Courier, Font::CourierBold, 600, 57000, 439, 562])]
    #[TestWith([Font::TimesRoman, Font::TimesBold, 220, 50845, 461, 676])]
    #[TestWith([Font::Helvetica, Font::HelveticaBold, 238, 52367, 532, 718])]
    public function testBoldMetricsAndPhpDefaults(
        Font $regular,
        Font $bold,
        int $minimum,
        int $total,
        int $xHeight,
        int $capHeight,
    ): void {
        self::assertSame($bold, $regular->withBold(true));
        self::assertSame($regular, $bold->withBold(false));
        self::assertSame($minimum, GlyphWidths::minimum($bold));
        $widths = array_map(static fn (int $i) => GlyphWidths::advance($bold, chr($i)), range(32, 126));
        self::assertSame($total, array_sum($widths));
        $html = '<style>html {font-size:100px} h1 {text-transform:uppercase}'
            .'p {background:green; width:10ex; height:10cap}</style><h1>abc</h1><p></p>';
        $pdf = Pdf::html($html, font: $bold)->output();
        self::assertSame(2, substr_count($pdf, '/BaseFont /'.$bold->value.' '));
        self::assertSame($pdf, Pdf::html('<html style="font-weight:BOLD">'.$html, font: $regular)->output());
        [$page] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(), $bold)));
        self::assertSame($xHeight, $page[1]->widthPx);
        self::assertSame($capHeight, $page[1]->heightPx);
    }

    #[TestWith([Font::TimesBold, [
        220 => '|',
        250 => ' ,.',
        278 => '\'/\\il',
        333 => '!()-:;[]`fjt',
        389 => 'Is',
        394 => '{}',
        444 => 'cerz',
        500 => '#$*0123456789?J_agovxy',
        520 => '~',
        555 => '"',
        556 => 'Sbdhknpqu',
        570 => '+<=>',
        581 => '^',
        611 => 'FP',
        667 => 'BELTZ',
        722 => 'ACDNRUVXYw',
        778 => 'GHKOQ',
        833 => '&m',
        930 => '@',
        944 => 'M',
        1000 => '%W',
    ]])]
    #[TestWith([Font::HelveticaBold, [
        238 => "'",
        278 => ' ,./I\\ijl',
        280 => '|',
        333 => '!()-:;[]`ft',
        389 => '*r{}',
        474 => '"',
        500 => 'z',
        556 => '#$0123456789J_aceksvxy',
        584 => '+<=>^~',
        611 => '?FLTZbdghnopqu',
        667 => 'EPSVXY',
        722 => '&ABCDHKNRU',
        778 => 'GOQw',
        833 => 'M',
        889 => '%m',
        944 => 'W',
        975 => '@',
    ]])]
    public function testBoldWinAnsiGlyphWidthsMatchAdobeMetrics(Font $font, array $glyphsByAdvance): void
    {
        // These Core 14 metrics use Adobe StandardEncoding. WinAnsi maps 39 to quotesingle and 96 to grave.
        $ascii = implode('', array_map('chr', range(32, 126)));
        self::assertEqualsCanonicalizing(str_split($ascii), str_split(implode('', $glyphsByAdvance)));
        foreach ($glyphsByAdvance as $advance => $glyphs) {
            foreach (str_split($glyphs) as $glyph) {
                self::assertSame($advance, GlyphWidths::advance($font, $glyph), $font->value.' '.$glyph);
            }
        }
    }

    public function testRelativeRootWeightAppliesOnceAndSpacingSurvivesFamilyChanges(): void
    {
        $html = '<style>html {font-family:Times; font-size:100px; font-weight:bolder; word-spacing:10ex}'
            .'body {font-family:Helvetica} section {font-weight:900} p {font-weight:lighter}</style>'
            .'<p>A B</p><section><p>A B</p></section>';
        $flow = Flow::read($html, new Paper(marginPx: 0));
        [$page] = iterator_to_array(TextLayout::pages($flow));

        self::assertSame('700', $flow->rootAlignment->font->weight);
        self::assertSame([Font::Helvetica, Font::HelveticaBold], array_column($page, 'font'));
        self::assertEquals([461, 461], array_column($page, 'wordSpacingPx'));
    }

    public function testFamilyAndWeightCascadeIndependently(): void
    {
        $html = '<html style="font-weight:normal"><style>html {font-weight:bolder !important}'
            .'body {font-family:serif} div {font-family:Helvetica; font-weight:lighter}'
            .'p {font-weight:lighter} p + p {font-weight:bold !important}</style>'
            .'<h1>A</h1><div>X<p>X</p><p style="font-weight:normal">X</p></div><p>X</p>';
        [$page] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(), Font::CourierBold)));
        self::assertSame([
            Font::TimesBold, Font::HelveticaBold, Font::Helvetica, Font::HelveticaBold, Font::TimesBold,
        ], array_column($page, 'font'));
    }

    public function testInitialMetricsForMediaAndFontSizeAndComputedMetricsForIndent(): void
    {
        $html = '<style>@media (width:5ex) {html {font-weight:bold; font-size:5ex}}</style>X';
        $flow = Flow::read($html, new Paper(36, 100, 0), Font::TimesRoman);
        self::assertSame(Font::TimesBold, $flow->font);
        self::assertSame(36, $flow->fontSizePx);
        $html = '<style>html {font-size:100px;font-weight:bold;text-indent:10ex}'
            .'p {font-weight:normal} p + p {text-indent:5ex}</style><p>X</p><p>X</p>';
        [$page] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(marginPx: 0), Font::TimesRoman)));
        self::assertEquals([461, 225], array_column($page, 'leftPx'));
    }

    public function testTheMinimumWidthUsesTheNarrowestGlyphOfTheSelectedFace(): void
    {
        $html = '<p style="width:3px"></p>';
        self::assertCount(1, Pdf::html($html, font: Font::TimesRoman)->papers);
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>body {font-weight:bold}</style>'.$html, font: Font::TimesRoman);
    }

    public function testTheBoldFaceSurvivesPageWidthChanges(): void
    {
        $html = '<p>iiii</p><p hidden style="font-family:Times">W</p>';
        $css = 'html {font-family:Helvetica} body {font-weight:bold}';
        $rules = '@page {margin:0;size:14px 20px} @page:first {size:8px 20px}';
        $pages = $this->pages($html, $css, $rules);
        self::assertSame([[['i', 0, 14]], [['iii', 0, 14]]], $this->lines($pages));
        $pdf = Pdf::html('<style>'.$rules.$css.'</style>'.$html)->output();
        self::assertStringNotContainsString('/BaseFont /Times-Bold ', $pdf);
    }

    #[TestWith(['html {font-weight:1000.00000000000000000001}'])]
    #[TestWith(['html {font-weight:.999999999999999999999}'])]
    #[TestWith(['html {font-weight:1e99999999999999999999999}'])]
    #[TestWith(['html {font-weight:1e-99999999999999999999999}'])]
    #[TestWith(['html {font-weight:400.}'])]
    #[TestWith(['html {font-weight:700px}'])]
    #[TestWith(['html {font-weight:5/**/00}'])]
    #[TestWith(['@media screen {p {font-weight:0}}'])]
    #[TestWith(['span {font-weight:bold}'])]
    #[TestWith(['@page {font-weight:1001}'])]
    #[TestWith(['@page {@bottom-center {font-weight:0}}'])]
    public function testUnsupportedWeightsAndContextsFail(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p><span>X</span></p>');
    }
}
