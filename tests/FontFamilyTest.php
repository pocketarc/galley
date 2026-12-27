<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class FontFamilyTest extends PaginationTestCase
{
    #[TestWith(['valid', 12])]
    #[TestWith(['invalid', 14])]
    public function testUpstreamFamilyLists(string $kind, int $count): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-fonts/parsing/font-family-'.$kind.'.html');
        self::assertIsString($html);
        preg_match_all('~test_'.$kind.'_value\(\'font-family\', ([\'"])(.*?)\1[,)]~', $html, $cases);
        self::assertCount($count, $cases[2]);
        $supported = [
            'Serif' => Font::TimesRoman,
            'Sans-Serif' => Font::Helvetica,
            'Monospace' => Font::Courier,
            'serif, sans-serif, cursive, fantasy, monospace, system-ui' => Font::TimesRoman,
            'Helvetica, Verdana, sans-serif' => Font::Helvetica,
            '"New Century Schoolbook", serif' => Font::TimesRoman,
        ];
        $accepted = [];
        foreach ($cases[2] as $value) {
            if (isset($supported[$value])) {
                $accepted[$value] = $this->family($value);
            } else {
                $this->assertRejected($value);
                if ($kind === 'valid') {
                    self::assertSame(Font::Helvetica, $this->family($value.', Helvetica'), $value);
                } else {
                    $this->assertRejected('Helvetica, '.$value);
                }
            }
        }
        self::assertSame($kind === 'valid' ? $supported : [], $accepted);
    }

    public function testFontFallbackWorksInEveryFontContext(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-fonts/test_font_family_parsing.html');
        self::assertIsString($html);
        preg_match_all('/namelist: "([^"]*[^\x00-\x7f][^"]*)"/', $html, $lists);
        self::assertCount(9, $lists[1]);
        preg_match_all('/^\s*\{ namelist: "(.*\\\\[^"]*)", single: true \}/m', $html, $escaped);
        self::assertCount(7, $escaped[1]);
        $families = [...$lists[1], ...str_replace('\\\\', '\\', $escaped[1])];
        $format = '<style>@page {font-family:%1$s;@top-center {content:"AB"; font:16px %1$s}}'
            .'html {font-family:%1$s} p {font:bold 16px %1$s}</style>'
            .'<div style="font-family:%1$s">A</div><p>B</p>';
        $expected = Pdf::html(sprintf($format, 'serif'))->output();
        foreach ($families as $list) {
            $this->assertRejected($list);
            self::assertSame($expected, Pdf::html(sprintf($format, $list.', serif'))->output(), $list);
        }
    }

    #[TestWith(['Times\ Roman', 'Times'])]
    #[TestWith(['Times\20 Roman', 'Times'])]
    #[TestWith(['\54 imes \52 oman, Courier', 'Times'])]
    #[TestWith(['\000053erif', 'Times'])]
    #[TestWith(['\53 ANS-\53 ERIF', 'Helvetica'])]
    #[TestWith(['Hel\76 etica', 'Helvetica'])]
    #[TestWith(['\6d onospace', 'Courier'])]
    #[TestWith(['Missing\,Serif, Courier', 'Courier'])]
    #[TestWith(['Missing\;\!\}\{, Courier', 'Courier'])]
    #[TestWith(['\31 23, C\4F urier', 'Courier'])]
    #[TestWith(['\660e\671d, serif', 'Times'])]
    #[TestWith(['Times\  Roman, Helvetica', 'Helvetica'])]
    #[TestWith(['Times\20  Roman, Helvetica', 'Helvetica'])]
    #[TestWith(['Times\20Roman, Courier', 'Times'])]
    #[TestWith(['\0, Courier', 'Courier'])]
    public function testEscapedNamesSelectTheSameFontsInEveryContext(string $value, string $expected): void
    {
        $format = '<style>@page {font:16px %1$s;@bottom-center {content:"AB"; font-family:%1$s}}'
            .'html {font:italic 16px/1.5 %1$s} div {font-family:%1$s !important}</style>'
            .'<p>A</p><div>B</div><p style="font:bold 14px %1$s">C</p>';
        self::assertSame(Pdf::html(sprintf($format, $expected))->output(), Pdf::html(sprintf($format, $value))->output());
    }

    #[TestWith(['明朝, serif', Font::TimesRoman])]
    #[TestWith(['"明朝", serif', Font::TimesRoman])]
    #[TestWith(['"\660e\671d", serif', Font::TimesRoman])]
    #[TestWith(['"📦,serif", sans-serif', Font::Helvetica])]
    #[TestWith(['Étude 日本, monospace', Font::Courier])]
    #[TestWith(['courier', Font::Courier])]
    #[TestWith(['"Helvetica", Times', Font::Helvetica])]
    #[TestWith(['"serif", "HELVETICA"', Font::Helvetica])]
    #[TestWith(['"sans-serif", monospace', Font::Courier])]
    #[TestWith(['system-ui, "monospace", serif', Font::TimesRoman])]
    #[TestWith(['"Times Roman"', Font::TimesRoman])]
    #[TestWith(['times-roman', Font::TimesRoman])]
    #[TestWith(["Times \t Roman, Courier", Font::TimesRoman])]
    #[TestWith(['Times New Roman, Courier', Font::Courier])]
    #[TestWith(['"Times  Roman", Courier', Font::Courier])]
    #[TestWith(['"Missing, Serif", Courier', Font::Courier])]
    #[TestWith(['"Missing;!}", sans-serif', Font::Helvetica])]
    #[TestWith(['"Hel\76 etica", Courier', Font::Helvetica])]
    #[TestWith(['Missing Font, /**/Serif/**/, Courier', Font::TimesRoman])]
    public function testTheFirstAvailableFamilyWins(string $value, Font $expected): void
    {
        self::assertSame($expected, $this->family($value));
    }

    public function testTheInitialFamilyControlsTheMediaQueryAndFontSizeOnly(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/font-family-print.html');
        self::assertIsString($html);
        $paper = new Paper(480, 288, 48);
        $flow = Flow::read($html, $paper);
        self::assertSame(Font::TimesRoman, $flow->font);
        self::assertSame(24, $flow->fontSizePx);
        self::assertSame(24, $flow->lineHeightPx);
        $pages = iterator_to_array(TextLayout::pages($flow));
        self::assertCount(1, $pages);
        self::assertEquals(new Rectangle('eeeeff', 36, 24, 120, 48), $pages[0][0]);
        self::assertSame([[['0123456789', 36, 42], ['9876543210', 36, 66]]], $this->lines($pages));
        $pdf = Pdf::html($html, $paper);
        self::assertEquals([new Paper(192, 144, 0, 24, 36, 24, 36)], $pdf->papers);
        self::assertStringContainsString('/BaseFont /Times-Roman ', $pdf->output());
        self::assertStringContainsString('27.00 4.50 Tm <'.bin2hex('0123456789').'> Tj', $pdf->output());
    }

    public function testAStyleMediaAttributeAndInlineFontSizeUseThePhpFont(): void
    {
        $html = '<html style="font-family:Courier; font-size:5ex"><style media="(width:10ch)">'
            .':root {font-family:sans-serif !important} @page {margin:1em 0}</style>X';
        $flow = Flow::read($html, new Paper(80, 200, 0), Font::TimesRoman);
        self::assertSame(Font::Helvetica, $flow->font);
        self::assertSame(36, $flow->fontSizePx);
        self::assertSame(36, $flow->paper->marginTopPx);
    }

    public function testInlineSpecificityAndImportantDeclarationsUseTheNormalCascade(): void
    {
        $html = '<html style="font-family:&quot;Times&quot;"><style>html {font-family:Helvetica}'
            .'#unknown {font-family:serif} :root {font-family:monospace}</style>X';
        self::assertSame(Font::TimesRoman, Flow::read($html, new Paper())->font);
        $important = '<style>html {font-family:Helvetica !important; font-family:Courier}'
            .'@media screen {html {font-family:Times !important}}</style>X';
        self::assertSame(Font::Helvetica, Flow::read($important, new Paper())->font);
    }

    #[TestWith(['serif', Font::TimesRoman])]
    #[TestWith(['sans-serif', Font::Helvetica])]
    #[TestWith(['monospace', Font::Courier])]
    public function testCssAndPhpSelectIdenticalFontsForTextBookmarksAndLabels(string $family, Font $expected): void
    {
        $html = '<style>@page {size:120px 72px; margin:0 0 20px; @bottom-right {content:counter(page)}}'
            .'h1 {text-transform:uppercase} p {break-inside:avoid}</style>'
            .'<h1>order 17</h1><p>Wiii<br>Paid</p>';
        $reference = Pdf::html($html, font: $expected);
        self::assertCount(2, $reference->papers);
        foreach (Font::cases() as $initial) {
            $input = '<html style="font-weight:normal; font-style:normal; font-family:'.$family.'">'.$html;
            self::assertSame($reference->output(), Pdf::html($input, font: $initial)->output());
            self::assertSame($expected, Flow::read($input, new Paper(), $initial)->withoutAvoidance()?->font);
        }
    }

    #[TestWith(['html {font-family:Times, \49 nherit}'])]
    #[TestWith(['html {font-family:Times, de\66 ault}'])]
    #[TestWith(['html {font-family:Times, \63 aption}'])]
    #[TestWith(['html {font-family:Times, Missing \73 erif}'])]
    #[TestWith(['html {font-family:Times, \72 evert-rule}'])]
    #[TestWith(['html {font-family:Times, 3\44}'])]
    #[TestWith(['html {font-family:Times\,Courier}'])]
    #[TestWith(['html {font:16px \75 nset}'])]
    #[TestWith(['html {font-family:Unknown}'])]
    #[TestWith(['html {font-family:"明朝"}'])]
    #[TestWith(['html {font-family:serif, 明朝 2}'])]
    #[TestWith(['html {font-family:serif, 明朝 sans-serif}'])]
    #[TestWith(["html {font-family:serif, 明\u{a0}朝}"])]
    #[TestWith(['html {font-family:"serif"}'])]
    #[TestWith(['html {font-family:Helvetica,}'])]
    #[TestWith(['html {font-family:,Helvetica}'])]
    #[TestWith(['html {font-family:Times,,Courier}'])]
    #[TestWith(['html {font-family:Times, "Missing" "Font"}'])]
    #[TestWith(['html {font-family:Times, inherit}'])]
    #[TestWith(['html {font-family:Times, status-bar}'])]
    #[TestWith(['html {font-family:Times, Missing serif}'])]
    #[TestWith(['html {font-family:Times, url(X)}'])]
    #[TestWith(['html {font-family:Unknown; font-family:Helvetica}'])]
    #[TestWith(['@media screen {html {font-family:Unknown}}'])]
    #[TestWith(['.unknown {font-family:Unknown}'])]
    #[TestWith(['span {font-family:Unknown}'])]
    #[TestWith(['@page {font-family:Unknown}'])]
    #[TestWith(['@page {@bottom-center {font-family:serif,}}'])]
    public function testUnsupportedValuesAndContextsFail(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p><span>X</span></p>');
    }

    private function family(string $value): Font
    {
        return Flow::read('<style>html {font-family:'.$value.'}</style>X', new Paper())->font;
    }

    private function assertRejected(string $value): void
    {
        try {
            $this->family($value);
            self::fail($value);
        } catch (InvalidArgumentException $error) {
            self::assertNotEmpty($error->getMessage());
        }
    }
}
