<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\FontWeight;
use PocketArc\Galley\Css\LengthScale;
use PocketArc\Galley\Font;
use PocketArc\Galley\GlyphWidths;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class FontWeightTest extends PaginationTestCase
{
    #[TestWith(['valid', 22, 21])]
    #[TestWith(['invalid', 5, 0])]
    #[TestWith(['computed', 21, 20])]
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
            if ($kind === 'invalid' || str_contains($value, 'cqw')) {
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
            if (!str_starts_with($value, 'calc(')) {
                self::assertSame($value, $parsed);
            }
            $expected = $kind === 'computed' ? ($case[2] ?? $value) : match ($value) {
                'normal' => '400',
                'bold', 'bolder' => '700',
                'lighter', 'calc(100)' => '100',
                'calc(0)', 'calc(-100)' => '1',
                'calc(100 + 100)' => '200',
                default => $value,
            };
            self::assertSame($expected, FontWeight::resolve($parsed, '400'));
            self::assertSame($expected > 500, Flow::read($input, new Paper())->font->isBold(), $value);
        }
        self::assertSame($accepted, $supported);
    }

    public function testCalculatedWeightsChangeWhereTheFourthLetterWraps(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/calculated-weights-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([[
            ['iiii', 20, 34], ['iii', 20, 54], ['i', 20, 74], ['iiii', 20, 94],
        ]], $this->lines($pages));
        self::assertSame([
            Font::Helvetica, Font::HelveticaBold, Font::HelveticaBold, Font::Helvetica,
        ], array_column($pages[0], 'font'));
        $fixed = str_replace(['calc(400 + 100)', 'calc(500 + 1 / 3)', 'calc(600 - 100)'], ['500', '700', '500'], $html);
        self::assertSame(Pdf::html($fixed)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['calc(1000 - 500)', Font::Courier])]
    #[TestWith(['calc(500 + 1 / 10000000000000000)', Font::CourierBold])]
    #[TestWith(['calc(500 - 1 / 10000000000000000)', Font::Courier])]
    #[TestWith(['calc(1300 - 700)', Font::CourierBold])]
    #[TestWith(['min(501, 1600 / 3)', Font::CourierBold])]
    #[TestWith(['max(400, 999 / 2)', Font::Courier])]
    #[TestWith(['clamp(100, 5.01e2, 900)', Font::CourierBold])]
    #[TestWith(['round(500.5)', Font::CourierBold])]
    #[TestWith(['abs(-501)', Font::CourierBold])]
    #[TestWith(['calc(500 + sign(1pt - 1px))', Font::CourierBold])]
    public function testCalculatedWeightsSelectTheExpectedFace(string $value, Font $face): void
    {
        $flow = Flow::read('<html style="font-weight:'.$value.'">X', new Paper());
        self::assertSame($face, $flow->font);
    }

    #[TestWith(['calc(350 - 1 / 3)', 'bolder', '400'])]
    #[TestWith(['calc(350 + 1 / 3)', 'bolder', '700'])]
    #[TestWith(['calc(550 - 1 / 3)', 'bolder', '700'])]
    #[TestWith(['calc(550 + 1 / 3)', 'bolder', '900'])]
    #[TestWith(['calc(750 - 1 / 3)', 'lighter', '400'])]
    #[TestWith(['calc(750 + 1 / 3)', 'lighter', '700'])]
    public function testFractionalWeightsKeepTheParentThresholds(string $value, string $relative, string $expected): void
    {
        $parent = FontWeight::parse($value);
        self::assertInstanceOf(LengthScale::class, $parent);
        self::assertSame($expected, FontWeight::resolve($relative, $parent));
        $css = 'body {font-weight:'.$value.'} p {font-weight:'.$relative.'}';
        [$page] = $this->pages('<p>X</p>', $css);
        self::assertSame($expected > 500 ? Font::CourierBold : Font::Courier, $page[0]->font);
    }

    public function testCalculatedWeightsApplyToPageLabelsAndInlineText(): void
    {
        $html = '<style>@page {font-weight:calc(900 - 1 / 3); @top-left {content:"AB";font-weight:lighter}}'
            .'p {font-weight:calc(500 + 1 / 3)} span {font-weight:calc(100 - 200)}</style><p>A<span>B</span>C</p>';
        $fixed = str_replace(['calc(900 - 1 / 3)', 'calc(500 + 1 / 3)', 'calc(100 - 200)'], ['899', '501', '1'], $html);
        self::assertSame(Pdf::html($fixed)->output(), Pdf::html($html)->output());
    }

    public function testWeightCalculationsRespectTheNumericLimits(): void
    {
        $terms = implode(' + ', array_fill(0, 32, '25'));
        self::assertSame('800', FontWeight::parse('calc('.$terms.')'));
        self::assertNull(FontWeight::parse('calc('.$terms.' + 25)'));
        self::assertNull(FontWeight::parse('calc(1e19)'));
    }

    public function testLongExponentsCannotTurnAnInvalidWeightIntoABoldFace(): void
    {
        $nines = str_repeat('9', 500);
        self::assertNull(FontWeight::parse('700e'.$nines));
        self::assertNull(FontWeight::parse('700e-'.$nines));
        self::assertSame('700', FontWeight::parse('.'.str_repeat('0', 5000).'7e5003'));
    }

    public function testCalculatedFontShorthandDistinguishesWeightFromSize(): void
    {
        $font = 'italic calc(500 + 1 / 3) calc(12px + 4px)/calc(5 / 4) Helvetica';
        $html = '<p style="font:'.$font.'">A<br>B</p>';
        $fixed = str_replace($font, 'italic bold 16px/20px Helvetica', $html);
        self::assertSame(Pdf::html($fixed)->output(), Pdf::html($html)->output());
    }

    public function testTheCascadeKeepsTheWinningCalculatedWeight(): void
    {
        $css = 'body {font-weight:calc(350 + 1 / 3) !important} body {font-weight:300}'
            .'p {font-weight:bolder} p + p {font-weight:calc(1 / 2)}';
        [$page] = $this->pages('<p>A</p><p>B</p>', $css);
        self::assertSame([Font::CourierBold, Font::Courier], array_column($page, 'font'));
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
    #[TestWith(['html {font-weight:calc(700px)}'])]
    #[TestWith(['html {font-weight:calc(50%)}'])]
    #[TestWith(['html {font-weight:calc(400 + 1em)}'])]
    #[TestWith(['html {font-weight:calc(1 / 0)}'])]
    #[TestWith(['@media screen {p {font-weight:min(1, 2px)}}'])]
    #[TestWith(['span {font-weight:calc(500+ 1)}'])]
    #[TestWith(['span {font-weight:calc(500/**/+ 1)}'])]
    #[TestWith(['@page {@top-center {font-weight:calc(500 +/**/1)}}'])]
    #[TestWith(['p {font:calc(500) calc(600) 16px Courier}'])]
    #[TestWith(['html {font-weight:5/**/00}'])]
    #[TestWith(['@media screen {p {font-weight:0}}'])]
    #[TestWith(['span {font-weight:1001}'])]
    #[TestWith(['@page {font-weight:1001}'])]
    #[TestWith(['@page {@bottom-center {font-weight:0}}'])]
    public function testUnsupportedWeightsAndContextsFail(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p><span>X</span></p>');
    }
}
