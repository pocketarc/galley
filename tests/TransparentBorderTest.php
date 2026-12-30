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

final class TransparentBorderTest extends PaginationTestCase
{
    public function testClippingChangesThePaintedAreaAndKeepsTheSameTextInset(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/transparent-borders-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([[['Border', 18, 32], ['Padding', 18, 68], ['Content', 18, 104]]], $this->lines($pages));
        self::assertCount(6, $pages[0]);
        self::assertEquals(new Rectangle('ffff00', 10, 10, 140, 36), $pages[0][0]);
        self::assertEquals(new Rectangle('ffff00', 14, 50, 132, 28), $pages[0][2]);
        self::assertEquals(new Rectangle('ffff00', 18, 90, 124, 20), $pages[0][4]);
    }

    #[TestWith(['border-inline:4px solid transparent', false])]
    #[TestWith(['border-inline:4px solid red; border-inline-color:#abc0 rgb(1 2 3 / 0)', false])]
    #[TestWith(['border-inline:4px solid red; border-inline-color:#abc0 rgb(1 2 3 / 1)', true])]
    #[TestWith(['border-inline:4px solid transparent; border-bottom:0 solid red', false])]
    #[TestWith(['border-inline:4px solid transparent; border-right-color:red', true])]
    #[TestWith(['border-inline:4px solid transparent; background:lime', true])]
    public function testOnlyVisibleBordersAndBackgroundsNeedPainting(string $rule, bool $paints): void
    {
        $flow = Flow::read('<p style="'.$rule.'">ABCDEFGHIJ</p>', new Paper(60, 20, 0));
        [$body] = iterator_to_array($flow);
        [$paragraph] = iterator_to_array($body->children);
        self::assertSame($paints, $paragraph->paints);
        $pages = iterator_to_array(TextLayout::pages($flow));
        self::assertSame([[['ABCDE', 4, 14]], [['FGHIJ', 4, 14]]], $this->lines($pages));
    }

    #[TestWith(['border:solid transparent 4px'])]
    #[TestWith(['border:4px solid red; border-color:TRANSPARENT'])]
    #[TestWith(['border-color:transparent!important; border:4px solid blue'])]
    #[TestWith(['border:solid 4px; border-block-color:transparent; border-inline-color:transparent'])]
    #[TestWith(['border-block:4px solid transparent; border-inline:transparent 4px solid'])]
    public function testUnpaintedBordersTakeUpSpaceOnBothPages(string $rule): void
    {
        $css = '<style>@page {size:72px 32px; margin:4px} @page :left {size:120px 32px}</style>';
        $render = static fn (string $style) => Pdf::html($css.'<p style="'.$style.'">ABCDEFGHIJKLMNO</p>');
        $pdf = $render($rule);
        self::assertCount(2, $pdf->papers);
        self::assertSame($render('padding:4px')->output(), $pdf->output());
        self::assertStringNotContainsString('/Artifact BMC', $pdf->output());
    }

    public function testTheBackgroundFollowsTheTransparentEdgeOnEachFragment(): void
    {
        $css = 'p {border:4px solid transparent; background:lime}';
        $pages = $this->pages('<p>ABCDEFGHIJKLMNO</p>', $css,
            '@page {size:64px 32px; margin:4px} @page :left {size:112px 32px}');
        self::assertSame([[['ABCDE', 8, 22]], [['FGHIJKLMNO', 8, 18]]], $this->lines($pages));
        self::assertEquals(new Rectangle('00ff00', 4, 4, 56, 24), $pages[0][0]);
        self::assertEquals(new Rectangle('00ff00', 4, 4, 104, 24), $pages[1][0]);
    }

    public function testAnEmptyBlockCanPaintBehindJustItsTransparentBorders(): void
    {
        $css = 'div {background:red; border-block:5px solid transparent}';
        [$page] = $this->pages('<div></div><div style="background-clip:padding-box"></div>A', $css);
        self::assertCount(2, $page);
        self::assertEquals(new Rectangle('ff0000', 8, 4, 96, 10), $page[0]);
        self::assertSame([[['A', 8, 38]]], $this->lines([$page]));
    }

    #[TestWith(['body'])]
    #[TestWith(['p'])]
    #[TestWith(['@page'])]
    public function testTheHorizontalLineStopsAtTheDiagonalWithTransparentNeighbors(string $target): void
    {
        $style = 'border:solid transparent; border-width:4px 8px 12px 16px; border-top-color:red';
        $html = '<style>'.$target.' {'.$style.'}</style><p>X</p>';
        $output = Pdf::html($html, new Paper(120, 80, 8))->output();
        self::assertSame(1, substr_count($output, '/Artifact BMC'));
        self::assertStringContainsString("1.000000 0.000000 0.000000 rg\n"
            ."6.00 54.00 m 18.00 51.00 l 78.00 51.00 l 84.00 54.00 l h W n\n6.00 51.00 78.00 3.00 re f", $output);
        self::assertStringContainsString('18.00 40.50 Tm <58> Tj', $output);
    }

    public function testAnOpaqueSideStopsAtBothTransparentHorizontalBorders(): void
    {
        $pdf = Pdf::html('<p style="border:solid transparent; border-width:4px 8px 12px 16px; border-left-color:red;'
            .'background:yellow">X</p>', new Paper(120, 80, 8));
        $output = $pdf->output();
        self::assertSame(2, substr_count($output, '/Artifact BMC'));
        self::assertStringContainsString("1.000000 1.000000 0.000000 rg\n6.00 27.00 78.00 27.00 re f", $output);
        self::assertStringContainsString('6.00 54.00 m 18.00 51.00 l 18.00 36.00 l 6.00 27.00 l h W n', $output);
        self::assertMatchesRegularExpression('/re f.* h W n/s', $output);
    }

    public function testTransparentPageBorderKeepsPaperDefaultsAndTheBodyBackground(): void
    {
        $paper = new Paper(120, 80, 8, borderTopPx: 4, borderRightPx: 8, borderBottomPx: 12, borderLeftPx: 16);
        $pdf = Pdf::html('<style>@page {border-color:transparent; background:red} body {background:yellow}</style>X', $paper);
        self::assertEquals([$paper], $pdf->papers);
        self::assertSame(2, substr_count($pdf->output(), '/Artifact BMC'));
        self::assertStringContainsString("1.000000 1.000000 0.000000 rg\n6.00 6.00 78.00 48.00 re f", $pdf->output());
        self::assertStringContainsString('18.00 40.50 Tm <58> Tj', $pdf->output());
    }

    public function testTheSecondSheetCanSuppressPaintAndKeepTheSamePaper(): void
    {
        $html = '<style>@page {border:solid 4px red} @page:left {border-color:transparent}</style>'
            .'A<p style="break-before:page">B</p>';
        $pdf = Pdf::html($html);
        self::assertSame($pdf->papers[0], $pdf->papers[1]);
        self::assertSame(1, substr_count($pdf->output(), '/Artifact BMC'));
        self::assertSame(4, substr_count($pdf->output(), ' re f'));
    }

    #[TestWith(['p {border-left:solid transparent red}'])]
    #[TestWith(['p {border:solid transparent transparent}'])]
    #[TestWith(['p {border:solid #fff1}'])]
    #[TestWith(['p {border-color:rgb(255 0 0 / 0.001)}'])]
    #[TestWith(['p {border-top-color:rgba(0,0,0,.2)}'])]
    #[TestWith(['@page {outline:2px solid transparent red}'])]
    public function testUnsupportedColorsFailEvenInInactiveRules(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {'.$rule.'}</style><p>X</p>');
    }
}
