<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\GlyphWidths;
use PocketArc\Galley\Html\Flow;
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
            'oblique 0deg' => Font::TimesRoman,
            'oblique calc(10deg - 10deg)' => Font::TimesRoman,
            'oblique 10deg' => Font::TimesItalic,
            'oblique -10deg' => Font::TimesRoman,
            'oblique 14deg' => Font::TimesItalic,
            'oblique -14deg' => Font::TimesRoman,
            'oblique -90deg' => Font::TimesRoman,
            'oblique 90deg' => Font::TimesItalic,
            'oblique 10grad' => Font::TimesItalic,
            'oblique calc(90deg)' => Font::TimesItalic,
            'oblique calc(100deg)' => Font::TimesItalic,
            'oblique calc(-100deg)' => Font::TimesRoman,
            'oblique calc(30deg * 2)' => Font::TimesItalic,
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

    #[TestWith(['oblique+.25turn', Font::TimesItalic])]
    #[TestWith(['oblique.25rad', Font::TimesItalic])]
    #[TestWith(['oblique/**/0deg', Font::TimesRoman])]
    #[TestWith(['oblique calc(100grad - .25turn)', Font::TimesRoman])]
    public function testAngleCalculationsKeepTheirOwnUnits(string $style, Font $face): void
    {
        $html = '<style>html {font-style:'.$style.'}</style>X';
        self::assertSame($face, Flow::read($html, new Paper(), Font::TimesRoman)->font);
    }

    #[TestWith(['0deg', false])]
    #[TestWith(['-0turn', false])]
    #[TestWith(['-0.25turn', false])]
    #[TestWith(['100GRAD', true])]
    #[TestWith(['-.5rad', false])]
    #[TestWith(['+1.570796326794896619rad', true])]
    #[TestWith(['.25turn', true])]
    #[TestWith(['9e1deg', true])]
    #[TestWith(['1e-18deg', true])]
    #[TestWith(['calc(1turn - 400grad)', false])]
    #[TestWith(['calc(1turn - 400grad + 1e-18deg)', true])]
    #[TestWith(['calc(1turn - 400grad - 1e-18deg)', false])]
    #[TestWith(['calc(0.5turn - 100deg)', true])]
    #[TestWith(['calc(.4rad - .3rad)', true])]
    #[TestWith(['calc(.4rad - (.2rad * 2))', false])]
    #[TestWith(['calc(30deg * sign(-2px))', false])]
    #[TestWith(['calc(sign(1deg) * 20deg)', true])]
    #[TestWith(['calc((1turn - 30deg) / 3)', true])]
    #[TestWith(['max(-10deg, 1grad)', true])]
    #[TestWith(['min(-10deg, .125turn)', false])]
    #[TestWith(['clamp(0deg, -1turn, 1grad)', false])]
    #[TestWith(['abs(-10deg)', true])]
    #[TestWith(['round(down, 3deg, 5deg)', false])]
    #[TestWith(['round(2.5deg, 5deg)', true])]
    #[TestWith(['mod(-3deg, 5deg)', true])]
    #[TestWith(['rem(-3deg, 5deg)', false])]
    public function testAnglesChooseTheBuiltInFace(string $angle, bool $slanted): void
    {
        $style = $slanted ? 'oblique' : 'normal';
        foreach (Font::cases() as $font) {
            $html = '<style>html {font-style:oblique '.$angle.'}</style><p>WW</p>';
            $expected = '<style>html {font-style:'.$style.'}</style><p>WW</p>';
            self::assertSame(Pdf::html($expected, font: $font)->output(), Pdf::html($html, font: $font)->output());
        }
    }

    public function testAnglesSelectTheSameFontOnThePageAndInItsMargins(): void
    {
        $html = <<<'HTML'
            <style>
              @page {
                font: oblique 10deg 16px Times;
                @top-left {content: counter(page)}
                @top-right {content: "Paid"; font-style: oblique calc(1turn - 400grad)}
              }
              body {font: oblique -10deg bold 16px Helvetica}
              span {font: oblique calc(2grad + 1deg) 16px Courier}
            </style>
            <p>Order <span>17</span></p>
            HTML;
        $expected = str_replace(
            ['oblique 10deg', 'oblique calc(1turn - 400grad)', 'oblique -10deg', 'oblique calc(2grad + 1deg)'],
            ['italic', 'normal', 'normal', 'oblique'],
            $html,
        );
        self::assertSame(Pdf::html($expected)->output(), Pdf::html($html)->output());
    }

    public function testAngleLimitsApplyToTheWholeExpression(): void
    {
        $sum = implode(' + ', array_fill(0, 32, '1deg'));
        $html = '<style>html {font-style:oblique calc('.$sum.')}</style>X';
        self::assertSame(Font::CourierOblique, Flow::read($html, new Paper())->font);
        $this->expectException(InvalidArgumentException::class);
        Pdf::html(str_replace(')}', ' + 1deg)}', $html));
    }

    #[TestWith(['span {font-style:oblique 100deg}'])]
    #[TestWith(['@page {font-style:oblique -91deg}'])]
    #[TestWith(['@page {@top-left {font-style:oblique calc(3deg/**/+ 2deg)}}'])]
    #[TestWith(['@media (resolution > calc(10deg)) {p {color:red}}'])]
    #[TestWith(['p {font-weight:calc(10deg)}'])]
    #[TestWith(['p {width:calc(10deg)}'])]
    #[TestWith(['p {font-style:oblique 90.000000000000001deg}'])]
    #[TestWith(['p {font-style:oblique -100.001grad}'])]
    #[TestWith(['p {font-style:oblique .250000000000000001turn}'])]
    #[TestWith(['p {font-style:oblique -1.570796326794896620rad}'])]
    #[TestWith(['p {font-style:oblique 0px}'])]
    #[TestWith(['p {font-style:oblique 10 deg}'])]
    #[TestWith(['p {font-style:oblique 10deg 10deg}'])]
    #[TestWith(['p {font-style:oblique 14}'])]
    #[TestWith(['p {font-style:oblique calc(0)}'])]
    #[TestWith(['p {font-style:oblique calc(20deg + 0)}'])]
    #[TestWith(['p {font-style:oblique calc(20deg + 1px)}'])]
    #[TestWith(['p {font-style:oblique calc(20deg + 1dpi)}'])]
    #[TestWith(['p {font-style:oblique calc(10deg + 1rad)}'])]
    #[TestWith(['p {font-style:oblique min(1rad, 1deg)}'])]
    #[TestWith(['p {font-style:oblique max(12deg, 1)}'])]
    #[TestWith(['p {font-style:oblique calc(2 * 1deg * 1deg)}'])]
    #[TestWith(['p {font-style:oblique calc(2deg / 1deg)}'])]
    #[TestWith(['p {font-style:oblique calc(2deg / 0)}'])]
    #[TestWith(['p {font-style:oblique calc(2deg/**/+ 1deg)}'])]
    #[TestWith(['p {font-style:oblique calc(2deg +/**/1deg)}'])]
    #[TestWith(['p {font-style:oblique foo(1deg)}'])]
    #[TestWith(['p {font-style:oblique calc(2deg) 1deg}'])]
    #[TestWith(['p {font-style:oblique 10%}'])]
    #[TestWith(['@page {@bottom-center {font-style:italic oblique}}'])]
    #[TestWith(['@media screen {p {font-style:bold}}'])]
    #[TestWith(['p {font-style:italic normal}'])]
    #[TestWith(['p {font-style:oblique-1deg}'])]
    #[TestWith(['p {font-style:oblique 0}'])]
    #[TestWith(['p {font-style:inherit italic}'])]
    #[TestWith(['p {font-style:oblique 91deg}'])]
    public function testUnsupportedValuesAndContextsFail(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p><span>X</span></p>');
    }
}
