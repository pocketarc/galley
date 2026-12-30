<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class InlineBackgroundTest extends PaginationTestCase
{
    public function testOnlyTheNumberIsHighlightedWhenItWrapsOntoAnotherPage(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/inline-backgrounds-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([
            [['Order', 0, 12], ['01234', 0, 28]],
            [['56789', 0, 12], ['ready', 0, 28]],
        ], $this->lines($pages));
        [[$order, $first], [$second, $ready]] = $pages;
        self::assertSame(['000080', '000000', '000000', '000080'], array_column(array_merge(...$pages), 'color'));
        self::assertSame([], $order->decorations());
        self::assertSame([], $ready->decorations());
        self::assertEquals([new Rectangle('ffff00', 0, 16, 48, 16)], $first->decorations()['background']);
        self::assertEquals([new Rectangle('ffff00', 0, 0, 48, 16)], $second->decorations()['background']);
        $pdf = Pdf::html($html)->output();
        self::assertSame(1, substr_count($pdf, '/S /P '));
        self::assertSame(2, substr_count($pdf, '/Artifact BMC'));
        self::assertSame(4, substr_count($pdf, ' Tm '));
    }

    public function testDefaultsCanBeOverriddenWithTheCascadeAndCurrentColor(): void
    {
        $css = '<style>p {color:navy} mark {background-color:green!important; color:inherit}'
            .'mark b {background:currentColor; color:red}</style>';
        $body = '<p>A<mark style="background:blue">B<b>C</b>D</mark>E</p>';
        $reference = '<p>A<span style="background:green">B<b style="background:red;color:red">C</b>D</span>E</p>';
        self::assertSame(Pdf::html($css.$reference)->output(), Pdf::html($css.$body)->output());
    }

    public function testAdjacentHexColorsThatLookLikeScientificNotationStayDistinct(): void
    {
        $body = '<span style="background:#0000e1">A</span><span style="background:#0000e2">B</span>';
        [[$line]] = $this->pages($body, 'body {font:20px monospace}', '@page {margin:0}');
        self::assertEquals([
            new Rectangle('0000e1', 0, 3, 12, 20),
            new Rectangle('0000e2', 12, 3, 12, 20),
        ], $line->decorations()['background']);
    }

    public function testALaterHighlightPaintsOverAnEarlierNestedHighlight(): void
    {
        $html = '<style>@page {size:60px 40px; margin:0} p {font:20px Courier; letter-spacing:-4px}</style>'
            .'<p><mark><span style="background:red">A</span></mark><span style="background:blue">B</span></p>';
        [[$line]] = $this->pages($html, pageRules: '');
        self::assertEquals([
            new Rectangle('ffff00', 0, 3, 12, 20),
            new Rectangle('ff0000', 0, 3, 12, 20),
            new Rectangle('0000ff', 8, 3, 12, 20),
        ], $line->decorations()['background']);
        preg_match_all('/^[0-9. ]+ rg/m', Pdf::html($html)->output(), $fills);
        self::assertSame([
            '1.000000 1.000000 0.000000 rg',
            '1.000000 0.000000 0.000000 rg',
            '0.000000 0.000000 1.000000 rg',
        ], $fills[0]);
    }

    public function testAChildMatchingItsParentCanCoverAnEarlierSibling(): void
    {
        $html = '<p><mark><span style="background:red">A</span><mark>B</mark></mark></p>';
        [[$line]] = $this->pages($html, 'p {font:20px Courier; letter-spacing:-4px}', '@page {margin:0}');
        self::assertEquals([
            new Rectangle('ffff00', 0, 3, 20, 20),
            new Rectangle('ff0000', 0, 3, 12, 20),
            new Rectangle('ffff00', 8, 3, 12, 20),
        ], $line->decorations()['background']);
    }

    public function testNegativeSpacingPreservesOnlyDistinctLayersAtTheSamePosition(): void
    {
        $html = '<p>'.str_repeat('<mark><u>', 100).'A'.str_repeat('</u></mark>', 100).'</p>';
        $css = 'p {font:20px Courier; letter-spacing:-4px}';
        [[$line]] = $this->pages($html, $css);
        $ink = $line->decorations();
        self::assertCount(1, $ink['background']);
        self::assertCount(1, $ink['underline']);

        $nested = '<p><mark style="background:#0000e1"><span style="background:#0000e2">A</span></mark></p>';
        [[$line]] = $this->pages($nested, $css);
        self::assertSame(['0000e1', '0000e2'], array_column($line->decorations()['background'], 'color'));
    }

    public function testTheOuterHighlightKeepsItsOwnSizeWhenADescendantMovesUp(): void
    {
        $css = 'p {font:20px/40px monospace; text-align:right; width:100px}'
            .'sup {background:green; vertical-align:8px; font-size:10px; line-height:normal}';
        [[$line]] = $this->pages('<p>A<mark>B<sup>CD</sup>E</mark>F</p>', $css, '@page {margin:0}');
        self::assertSame(40, $line->leftPx);
        self::assertSame(26, $line->baselinePx);
        self::assertEquals([
            new Rectangle('ffff00', 52, 11, 36, 20),
            new Rectangle('008000', 64, 10.5, 12, 10),
        ], $line->decorations()['background']);
    }

    public function testAHighlightCoversInternalSpacingAndExcludesTheTrailingGap(): void
    {
        $css = 'p {font:20px/20px monospace; word-spacing:2px; letter-spacing:1px; width:100px; text-align:justify-all}';
        [[$line]] = $this->pages('<p>A<mark>B   C</mark>D</p>', $css, '@page {margin:0}');
        self::assertSame(36.0, $line->wordSpacingPx);
        self::assertEquals([new Rectangle('ffff00', 13, 1, 74, 20)], $line->decorations()['background']);
    }

    #[TestWith(['underline', '<u>A</u><u>B</u>', '<u>A</u><u style="background:yellow">B</u>', [0, 16], [12, 12]])]
    #[TestWith(['background', '<mark>A</mark><mark>B</mark>', '<mark>A</mark><u><mark>B</mark></u>', [0, 16], [12, 12]])]
    #[TestWith(['underline', '<u>AB</u>', '<u>A<mark>B</mark></u>', [0], [28]])]
    #[TestWith(['background', '<mark>AB</mark>', '<mark>A<u>B</u></mark>', [0], [28]])]
    public function testHighlightsAndUnderlinesCoverLetterSpacingIndependently(
        string $kind,
        string $plain,
        string $mixed,
        array $starts,
        array $widths,
    ): void {
        $css = 'p {font:20px/25px Courier; letter-spacing:4px}';
        foreach ([$plain, $mixed] as $body) {
            [[$line]] = $this->pages('<p>'.$body.'</p>', $css, '@page {margin:0}');
            $rectangles = $line->decorations()[$kind];
            self::assertEquals($starts, array_column($rectangles, 'leftPx'));
            self::assertEquals($widths, array_column($rectangles, 'widthPx'));
        }
    }

    public function testBackgroundsPaintBehindUnderlinesAndDoNotSplitTextOrHeadings(): void
    {
        $html = '<h1 style="font:20px Courier; text-decoration:underline">A<mark>B</mark>C</h1>';
        $pdf = Pdf::html($html)->output();
        self::assertSame(1, substr_count($pdf, '/S /H1 '));
        self::assertStringContainsString('/Title <414243>', $pdf);
        self::assertMatchesRegularExpression('~9.00 15.00 re f.*27.00 0.75 re f.*BT.*<414243> Tj~s', $pdf);
    }

    #[TestWith(['</p><p>', '<41> Tj'])]
    #[TestWith(['<br>', '<4120> Tj'])]
    public function testAnOverlappingHighlightPaintsBehindThePreviousLine(string $break, string $first): void
    {
        $html = '<style>@page {size:80px 60px; margin:0} p {font:20px/8px Courier; background:blue}'
            .'u {text-decoration-color:red}</style><p><u>A</u>'.$break.'<mark>B</mark></p>';
        $pdf = Pdf::html($html)->output();
        preg_match_all('/^[0-9. ]+ rg|<[0-9a-f]+> Tj/m', $pdf, $paint);
        $blue = '0.000000 0.000000 1.000000 rg';
        $yellow = '1.000000 1.000000 0.000000 rg';
        $red = '1.000000 0.000000 0.000000 rg';
        $blocks = $break === '<br>' ? [$blue] : [$blue, $blue];
        self::assertSame([...$blocks, $yellow, $red, $first, '<42> Tj'], $paint[0]);
    }

    public function testAHighlightContinuesFromInsideASpanAfterAWidthChange(): void
    {
        $css = 'p {font:20px/20px monospace}';
        $page = '@page {size:60px 40px; margin:0} @page:first {size:36px 20px}';
        $pages = $this->pages('<p>A<mark>BCDEFGHIJ</mark>K</p>', $css, $page);
        self::assertSame([[['ABC', 0, 16]], [['DEFGH', 0, 16], ['IJK', 0, 36]]], $this->lines($pages));
        $lines = array_merge(...$pages);
        foreach ([[12, 1, 24], [0, 1, 60], [0, 21, 24]] as $index => [$x, $y, $width]) {
            self::assertEquals([new Rectangle('ffff00', $x, $y, $width, 20)],
                $lines[$index]->decorations()['background']);
        }
    }

    public function testEmptyAndHiddenHighlightsHaveNoInkAndAddNoText(): void
    {
        $html = '<p>A<mark></mark>B<mark hidden>C</mark> D<mark> </mark></p>';
        self::assertSame(Pdf::html('AB D')->output(), Pdf::html($html)->output());
    }

    #[TestWith(['<html style="background:red">A'])]
    #[TestWith(['<br style="background:navy">'])]
    #[TestWith(['<wbr style="background-color:navy">'])]
    #[TestWith(['<mark style="background:url(example.png)">A</mark>'])]
    #[TestWith(['<mark style="background-color:#fff8">A</mark>'])]
    public function testUnsupportedBackgroundsFail(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }
}
