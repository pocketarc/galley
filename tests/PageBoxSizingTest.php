<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class PageBoxSizingTest extends PaginationTestCase
{
    public function testTheFrameLeavesRoomForTwoLinesOnEachSheet(): void
    {
        $source = file_get_contents(__DIR__.'/../proof/fixtures/page-box-sizing-print.html');
        self::assertIsString($source);
        $pdf = Pdf::html($source);
        self::assertCount(2, $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(['Document', 'P'], $this->structure($bytes, [1, 1]));
        self::assertSame(2, preg_match_all('/^stream\n(.*?)endstream$/ms', $bytes, $streams));
        foreach ([['North ', 'East ', 'P1'], ['South ', 'West', 'P2']] as $i => [$first, $second, $label]) {
            $paper = $pdf->papers[$i];
            self::assertSame([240, 128, 176, 48], [$paper->widthPx, $paper->heightPx,
                $paper->printableWidthPx, $paper->printableHeightPx]);
            $stream = $streams[1][$i];
            self::assertSame(3, substr_count($stream, ' Tj'));
            self::assertStringContainsString('15.000 70.500 150.000 1.500 re f', $stream);
            self::assertStringContainsString('24.00 52.50 Tm <'.bin2hex($first).'> Tj', $stream);
            self::assertStringContainsString('24.00 34.50 Tm <'.bin2hex($second).'> Tj', $stream);
            self::assertSame(1, substr_count($stream, '/Artifact << /Type /Pagination >> BDC'));
            self::assertStringEndsWith('147.00 79.50 Tm <'.bin2hex($label)."> Tj\nET\nEMC\n", $stream);
        }
    }

    #[TestWith(['width:300px', 280, 140])]
    #[TestWith(['width:auto; height:auto', 340, 140])]
    #[TestWith(['width:75%; block-size:50%', 280, 80])]
    #[TestWith(['min-width:100%; max-height:50%', 380, 80])]
    #[TestWith(['width:1px; min-width:120px; max-width:30px', 100, 140])]
    #[TestWith(['height:90px; min-block-size:110px; max-height:0', 340, 90])]
    #[TestWith(['min-width:0; max-width:none; min-height:auto', 340, 140])]
    #[TestWith(['width:300px; box-sizing:content-box', 300, 140])]
    #[TestWith(['width:300px; box-sizing:border-box !important; box-sizing:content-box', 280, 140])]
    public function testOnlyDimensionsAndTheirLimitsIncludeTheEdges(string $css, int $width, int $height): void
    {
        $html = '<style>@page {size:400px 200px; margin:20px; padding:8px; border:2px solid;'
            .'box-sizing:BORDER-BOX;'.$css.'}</style>X';
        $paper = Pdf::html($html)->paper;
        self::assertSame([$width, $height, $width + 60, $height + 60],
            [$paper->printableWidthPx, $paper->printableHeightPx, $paper->widthPx, $paper->heightPx]);
    }

    public function testEachPageSelectsItsOwnSizingModel(): void
    {
        $html = '<style>@page {size:400px 200px; margin:10%; padding:5%; border:solid 2px; width:50%; height:50%}'
            .'@page :left {box-sizing:border-box} @page :first {box-sizing:border-box}'
            .'@page Note {box-sizing:content-box}</style>X';
        $flow = Flow::read($html, new Paper());
        foreach ([['', 0, 280, 140], ['', 1, 280, 140], ['', 2, 324, 164],
            ['Note', 0, 324, 164], ['Note', 1, 324, 164], ['', 3, 280, 140]] as [$name, $index, $width, $height]) {
            $paper = $flow->paperFor($name, $index);
            self::assertSame([$width, $height, 62, 32],
                [$paper->widthPx, $paper->heightPx, $paper->printableLeftPx, $paper->printableTopPx]);
        }
    }

    public function testTextRewrapsWhenOnlyTheSizingModelChanges(): void
    {
        $this->assertPdfPages(
            '@page {width:80px; height:20px; margin:0; padding:0 20px} @page :first {box-sizing:border-box}'
            .'html {font:16px/20px Courier}',
            '<p>ABCDEFGHIJKL</p>',
            ['ABCD', 'EFGHIJKL'],
        );
    }

    public function testPhpInsetsAndHiddenBordersUseTheirActualWidths(): void
    {
        $defaults = new Paper(320, 200, 20, paddingRightPx: 14, paddingLeftPx: 6, borderRightPx: 8, borderLeftPx: 4);
        $html = '<style>@page {width:160px; border-right-style:hidden; box-sizing:border-box}</style>X';
        $paper = Pdf::html($html, $defaults)->paper;
        self::assertSame([200, 136, 30], [$paper->widthPx, $paper->printableWidthPx, $paper->printableLeftPx]);
    }

    public function testPageSizingDoesNotChangeTheBoxesInsideThePage(): void
    {
        $style = '@page {size:320px 200px; margin:40px; padding:8px; border:2px solid;'
            .'@top-left {content:"A"; width:80px; padding:4px; background:blue}}'
            .'p {width:80px; padding:4px; background:yellow}';
        $render = static fn (string $css) => Pdf::html('<style>'.$style.'@page {'.$css.'}</style><p>X</p>')->output();
        $bytes = $render('box-sizing:border-box; width:200px; height:100px');
        self::assertSame($render('width:180px; height:80px'), $bytes);
        self::assertStringContainsString('37.50 76.50 66.00 21.00 re f', $bytes);
        self::assertStringContainsString('30.00 105.00 66.00 30.00 re f', $bytes);
    }

    #[TestWith(['width:20px'])]
    #[TestWith(['height:19px'])]
    #[TestWith(['max-width:18px'])]
    #[TestWith(['max-height:20px'])]
    public function testThePrintableAreaCannotCollapse(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@page {box-sizing:border-box; padding:8px; border:2px solid;'.$rule.'}</style>X');
    }
}
