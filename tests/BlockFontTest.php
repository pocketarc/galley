<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Layout\TextLine;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class BlockFontTest extends PaginationTestCase
{
    public function testNestedFontsAndTheRootFontForPageLabels(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/block-fonts-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(1, $pages);
        $boxes = array_values(array_filter($pages[0], static fn ($item) => $item instanceof Rectangle));
        self::assertCount(2, $boxes);
        self::assertEquals(new Rectangle('eeeeff', 20, 40, 80, 40), $boxes[0]);
        self::assertEquals(new Rectangle('eeeeff', 20, 80, 96, 20), $boxes[1]);
        self::assertSame([
            Font::Helvetica, Font::Courier, Font::Courier, Font::Courier, Font::TimesRoman,
        ], array_column($pages[0], 'font'));
        self::assertSame([[
            ['Order 17', 20, 34],
            ['01234567', 20, 54],
            ['89', 20, 74],
            ['0123456789', 20, 94],
            ['Paid', 20, 114],
        ]], $this->lines($pages));

        $pdf = Pdf::html($html)->output();
        self::assertSame(3, substr_count($pdf, '/BaseFont '));
        self::assertStringContainsString('/F1 12.00 Tf 1 0 0 1 75.00 4.50 Tm <'.bin2hex('0000000000').'> Tj', $pdf);
        self::assertStringContainsString('/F3 12.00 Tf 1 0 0 1 15.00 79.50 Tm <'.bin2hex('Order 17').'> Tj', $pdf);
        self::assertStringContainsString('/F5 12.00 Tf 1 0 0 1 15.00 64.50 Tm <'.bin2hex('01234567').'> Tj', $pdf);
    }

    #[TestWith(['10ch', '10rch', 600, 500])]
    #[TestWith(['10ex', '10rex', 426, 450])]
    #[TestWith(['10cap', '10rcap', 562, 662])]
    public function testBlockAndRootUnitsStayDistinctWhenADeclarationMatchesMultipleFonts(
        string $local,
        string $root,
        int $localWidth,
        int $rootWidth,
    ): void {
        $html = '<style>html {font-family:serif; font-size:100px} section {font-family:monospace}'
            .'p {width:'.$local.'; height:10px; background:green} p + p {width:'.$root.'}</style>'
            .'<p></p><section><p></p><p></p></section><p></p>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(1, $pages);
        self::assertSame([$rootWidth, $localWidth, $rootWidth, $rootWidth], array_column($pages[0], 'widthPx'));
    }

    public function testIndentAndSpacingKeepTheFontOfEachDeclaration(): void
    {
        $html = '<style>html {font-family:serif; font-size:20px; word-spacing:1ex}'
            .'section {font-family:monospace; text-indent:2ch; letter-spacing:1ch}'
            .'p {font-family:Helvetica} p + p {text-indent:1rch; letter-spacing:normal}</style>'
            .'<section><p>A B</p><p>A B</p></section>';
        [$page] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(marginPx: 0))));
        self::assertSame([Font::Helvetica, Font::Helvetica], array_column($page, 'font'));
        self::assertEquals([24, 10], array_column($page, 'leftPx'));
        self::assertEquals([9, 9], array_column($page, 'wordSpacingPx'));
        self::assertEquals([12, 0], array_column($page, 'letterSpacingPx'));
    }

    public function testInheritedSpacingUsesRootUnitsAndTheIndentUsesTheSectionFont(): void
    {
        $html = '<style>html {font-family:serif; font-size:100px}'
            .'section {font-family:monospace; text-indent:5ex; word-spacing:1rch; letter-spacing:1rex}'
            .'p {font-family:Helvetica} p + p {word-spacing:normal; letter-spacing:normal}</style>'
            .'<section><p>A B</p><p>A B</p></section>';
        [$page] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(marginPx: 0))));

        self::assertSame([Font::Helvetica, Font::Helvetica], array_column($page, 'font'));
        self::assertEquals([213, 213], array_column($page, 'leftPx'));
        self::assertEquals([50, 0], array_column($page, 'wordSpacingPx'));
        self::assertEquals([45, 0], array_column($page, 'letterSpacingPx'));
    }

    public function testPercentageIndentStillUsesTheChildWidth(): void
    {
        $html = '<section style="text-indent:25%;font-family:Courier;width:240px">'
            .'<p style="font-family:Times;width:10ch">A</p></section>';
        [$page] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(marginPx: 0))));
        self::assertEquals(20, $page[0]->leftPx);
    }

    public function testAFamilyChangeAffectsOnlyTheSubtreeAndSurvivesAvoidanceRetries(): void
    {
        $html = '<style>body {font-family:Times} section {font-family:Helvetica; break-inside:avoid}'
            .'p {font-family:Courier} #code {font-family:serif !important}</style>'
            .'<div>A<section>Wiii<p id="code" style="font-family:Helvetica">B</p>Paid</section>X</div>';
        $flow = Flow::read($html, new Paper(80, 60, 0));
        $retry = $flow->withoutAvoidance();
        self::assertNotNull($retry);
        foreach ([$flow, $retry] as $layout) {
            $pages = iterator_to_array(TextLayout::pages($layout));
            $lines = array_merge(...$pages);
            self::assertSame(['A', 'Wiii', 'B', 'Paid', 'X'], array_column($lines, 'text'));
            self::assertSame([
                Font::TimesRoman, Font::Helvetica, Font::TimesRoman, Font::Helvetica, Font::TimesRoman,
            ], array_column($lines, 'font'));
        }
    }

    public function testAParagraphRewrapsInItsOwnFontAfterANarrowCover(): void
    {
        $html = '<style>@page {size:40px 40px;margin:0} @page:first {size:24px 20px}'
            .'p {font-family:serif; background:green; text-align:end}</style><p>0123456789</p>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([
            [['012', 0, 14]],
            [['34567', 0, 14], ['89', 24, 34]],
        ], $this->lines($pages));
        foreach (array_merge(...$pages) as $item) {
            if ($item instanceof TextLine) {
                self::assertSame(Font::TimesRoman, $item->font);
            }
        }
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        self::assertSame(1, substr_count($pdf->output(), '/BaseFont /Times-Roman '));
        self::assertSame(3, substr_count($pdf->output(), '/F3 12.00 Tf'));
    }

    public function testEachFontHasItsOwnCaseMappingResourceAndTheyShareOneMap(): void
    {
        $html = '<style>html {text-transform:uppercase;letter-spacing:1px}'
            .'p {font-family:Helvetica} h1 {font-family:Times}</style>'
            .'<div>aBc</div><p>aBc</p><h1>aBc</h1><p>aBc</p>';
        $pdf = Pdf::html($html)->output();
        self::assertSame(1, substr_count($pdf, 'begincmap'));
        self::assertSame(3, preg_match_all('~/ToUnicode (\d+) 0 R~', $pdf, $maps));
        self::assertCount(1, array_unique($maps[1]));
        self::assertStringContainsString('/Title <'.bin2hex('aBc').'>', $pdf);
        foreach ([1 => 'Courier', 3 => 'Helvetica', 5 => 'Times-Roman'] as $id => $name) {
            $mapped = $id + 1;
            foreach ([$id, $mapped] as $resource) {
                self::assertSame(1, preg_match("~/F{$resource} (\\d+) 0 R~", $pdf, $entry));
                $font = $entry[1]." 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /".$name.' /Encoding /WinAnsiEncoding';
                self::assertStringContainsString($font.($resource === $mapped ? ' /ToUnicode ' : ' >>'), $pdf);
            }
            self::assertStringContainsString("/F{$mapped} 12.00 Tf <41> Tj\n/F{$id} 12.00 Tf <42> Tj", $pdf);
            self::assertStringContainsString("0 Tc\n/F{$mapped} 12.00 Tf <43> Tj\n/F{$id} 12.00 Tf", $pdf);
        }
    }

    public function testMinimumWidthUsesTheBlockFontAndHiddenFontsNeedNoResource(): void
    {
        $html = '<p style="font-family:Times;width:3px">\'</p><p hidden style="font-family:Helvetica">W</p>';
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString('/BaseFont /Times-Roman ', $pdf);
        self::assertStringNotContainsString('/BaseFont /Helvetica ', $pdf);
    }

    #[TestWith(['<p style="font-family:Courier;width:4px"></p>'])]
    #[TestWith(['<div style="width:4px"><p style="font-family:Courier"></p></div>'])]
    #[TestWith(['<p>X</p><p style="font-family:Courier;width:4px"></p><p style="width:4px"></p><p>A</p>'])]
    #[TestWith(['<div style="font-family:Courier;width:4px"><p style="font-family:Times">\'</p></div>'])]
    #[TestWith(['<p style="font-family:Helvetica;width:10ch">A</p>'])]
    #[TestWith(['<div style="font-family:Helvetica;text-indent:10ch"><p style="text-indent:0">A</p></div>'])]
    #[TestWith(['<div style="font-family:Helvetica;word-spacing:10ch"></div>'])]
    #[TestWith(['<div style="font-family:Courier;letter-spacing:-4px"><p style="font-family:Times">X</p></div>'])]
    public function testEachBlockChecksItsOwnWidthAndSpacing(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html, font: Font::TimesRoman);
    }
}
