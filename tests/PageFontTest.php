<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class PageFontTest extends PaginationTestCase
{
    public function testFacingPagesUseDistinctFontsWithoutRestylingTheBody(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/page-fonts-print.html');
        self::assertIsString($html);
        $flow = Flow::read($html, new Paper());
        self::assertTrue($flow->needsSectionPlan());
        $pages = iterator_to_array(TextLayout::pages($flow));
        self::assertSame([[['Order 17', 20, 34]], [['0123456789', 24, 34]]], $this->lines($pages));
        self::assertSame([Font::Courier, Font::Courier], array_column(array_merge(...$pages), 'font'));
        $pdf = Pdf::html($html);
        self::assertEquals([new Paper(240, 80, 20), new Paper(288, 80, 0, 20, 24, 20, 24)], $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(4, preg_match_all('~/BaseFont /(\S+)~', $bytes, $fonts));
        self::assertSame(['Courier', 'Times-BoldItalic', 'Helvetica', 'Courier-BoldOblique'], $fonts[1]);
        self::assertSame(6, substr_count($bytes, '/Type /Pagination'));
        foreach ([
            [3, '15.00 49.50', 'Orders'], [5, '140.988000 49.50', 'Paid'], [7, '121.80 4.50', 'Page 1'],
            [7, '18.00 49.50', 'Orders'], [5, '173.988000 49.50', 'Paid'], [7, '154.80 4.50', 'Page 2'],
        ] as [$font, $position, $text]) {
            self::assertStringContainsString("/F{$font} 12.00 Tf 1 0 0 1 {$position} Tm <".bin2hex($text).'> Tj', $bytes);
        }
    }

    public function testPageAndMarginCascadeUseTheParentsComputedWeight(): void
    {
        $html = '<style>html {font-weight:700; font-style:italic} body {font-weight:normal}'
            .'@page {font-family:"Times Roman"; font-weight:bolder;'
            .'@top-left {content:"A"; font-weight:lighter}'
            .'@top-right {content:"B"; font-style:normal !important}'
            .'@bottom-left {content:"C"; font-family:"Helvetica"} }'
            .'@page Orders { @top-right {font-style:italic} font-family:"Courier"; font-weight:700 }'
            .'@page Orders:first {font-style:normal; @bottom-left {font-family:serif}}'
            .'@media screen {@page {font-weight:normal !important}}</style>X';
        $flow = Flow::read($html, new Paper());
        self::assertSame([
            Font::TimesBoldItalic, Font::TimesBold, Font::HelveticaBoldOblique,
        ], array_column($flow->marginsFor('', 1)['boxes'], 'font'));
        self::assertSame([
            Font::CourierOblique, Font::CourierBold, Font::HelveticaBoldOblique,
        ], array_column($flow->marginsFor('Orders', 1)['boxes'], 'font'));
        self::assertSame([
            Font::Courier, Font::CourierBold, Font::TimesBold,
        ], array_column($flow->marginsFor('Orders', 0)['boxes'], 'font'));
        self::assertSame($flow->paper, $flow->paperFor('Orders', 1));
    }

    public function testEachPageLengthUsesThePageOrRootFaceAfterTheCascade(): void
    {
        $html = '<style>html {font-size:100px} @page {size:20ch 30rch; margin:1ch 1rch;'
            .'padding:1ch 1rch; border:1ch solid; outline:1ch solid; outline-offset:-1rch;'
            .'width:10ex; height:10cap; font-family:Times; font-style:italic}'
            .'@page Orders {width:auto; height:auto; font-weight:bold; outline-offset:-1ch}</style>X';
        $flow = Flow::read($html, new Paper());
        $paper = $flow->paper;
        self::assertSame([441, 653], [$paper->printableWidthPx, $paper->printableHeightPx]);
        self::assertSame([781, 953], [$paper->widthPx, $paper->heightPx]);
        self::assertSame([50, 60], [$paper->marginTopPx, $paper->marginLeftPx]);
        self::assertSame([50, 60], [$paper->paddingBottomPx, $paper->paddingRightPx]);
        self::assertSame(50, $paper->borderRightPx);
        self::assertSame(['000000', 50, -60, 'solid'], $flow->pageOutlineFor('', 0));
        $named = $flow->paperFor('Orders', 1);
        self::assertSame([1000, 1800], [$named->widthPx, $named->heightPx]);
        self::assertSame(['000000', 50, -50, 'solid'], $flow->pageOutlineFor('Orders', 1));
    }

    public function testOnlyThePageFontChangesTheWidthOfAlternatingSheets(): void
    {
        $html = '<style>@page {size:10ch 40px; margin:0} @page :left {font-family:serif}'
            .'p + p {break-before:page}</style><p>0123456789</p><p>0123456789</p><p>0123456789</p>';
        $flow = Flow::read($html, new Paper());
        $pages = iterator_to_array(TextLayout::pages($flow));
        self::assertSame([['0123456789'], ['01234567', '89'], ['0123456789']], array_map(
            static fn (array $page) => array_column($page, 'text'), $pages,
        ));
        $pdf = Pdf::html($html);
        self::assertSame([96, 80, 96], array_column($pdf->papers, 'widthPx'));
        self::assertSame($pdf->papers[0], $pdf->papers[2]);
        self::assertStringNotContainsString('/BaseFont /Times-Roman ', $pdf->output());
    }

    public function testAFontChangeWithoutLocalFontUnitsKeepsTheSamePaper(): void
    {
        $html = '<style>@page {size:20rch 120px; margin:10px; padding:0ex}'
            .'@page :first {font-style:italic} @page :left {font-family:Times}'
            .'@page Orders {font-weight:bold} p {break-before:page}</style>X<p>A</p>';
        $flow = Flow::read($html, new Paper());
        self::assertFalse($flow->needsSectionPlan());
        self::assertFalse($flow->needsPageNumbers());
        self::assertSame($flow->paper, $flow->paperFor('', 1));
        self::assertSame($flow->paper, $flow->paperFor('Orders', 2));
    }

    public function testAdjacentLabelsFitExactlyInTheirOwnFonts(): void
    {
        $html = '<style>@page {margin:20px 0; @top-left {content:"0123456789"; font-family:Times}'
            .'@top-right {content:"0000000000"}}</style>X';
        $bytes = Pdf::html($html, new Paper(176, 60, 0))->output();
        self::assertStringContainsString('/F3 12.00 Tf 1 0 0 1 0.00 34.50 Tm', $bytes);
        self::assertStringContainsString('/F1 12.00 Tf 1 0 0 1 60.00 34.50 Tm', $bytes);
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html, new Paper(175, 60, 0));
    }

    #[TestWith(['top-left-corner'])]
    #[TestWith(['right-middle'])]
    #[TestWith(['bottom-right-corner'])]
    public function testSidesAndCornersCheckTheSelectedFace(string $box): void
    {
        $html = '<style>@page {size:120px; margin:20px 14px; font-family:Times; font-style:italic;'
            .'@'.$box.' {content:"W"}}</style>X';
        self::assertStringContainsString('/BaseFont /Times-Italic ', Pdf::html($html)->output());
        $this->expectException(InvalidArgumentException::class);
        Pdf::html(str_replace('italic', 'normal', $html));
    }

    public function testEmptyLabelsAndHiddenLabelsNeedNoExtraResources(): void
    {
        $html = '<style>@page {font-family:serif; @top-left {content:""}'
            .'@top-center {content:none; font-family:Helvetica}}</style>X';
        self::assertSame(Pdf::html('X')->output(), Pdf::html($html)->output());
    }
}
