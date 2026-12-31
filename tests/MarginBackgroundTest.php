<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\MarginLayout;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class MarginBackgroundTest extends PaginationTestCase
{
    public function testUpstreamEmptyBoxesAndNonbreakingSpacesHaveDifferentDimensions(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/with-local-references/margin-boxes/dimensions-010-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html, font: Font::TimesRoman);
        self::assertEquals([new Paper(650, 500, 100)], $pdf->papers);
        self::assertSame(9, substr_count($pdf->output(), ' re f'));
        self::assertSame(2, substr_count($pdf->output(), '<20> Tj'));
        self::assertSame([
            ['ff69b4', 100, 0, 150, 100], ['00ffff', 250, 0, 150, 100], ['ffff00', 400, 0, 150, 100],
            ['00ffff', 550, 100, 100, 300],
            ['ffff00', 325, 400, 225, 100], ['ff69b4', 100, 400, 225, 100],
            ['ff69b4', 0, 300, 100, 100], ['00ffff', 0, 200, 100, 100], ['ffff00', 0, 100, 100, 100],
        ], $this->rectangles($html, Font::TimesRoman));
    }

    public function testAllSixteenBoxesPaintClockwiseWithEmptyContent(): void
    {
        $positions = [
            'top-left-corner' => [0, 0, 10, 20], 'top-left' => [10, 0, 40, 20],
            'top-center' => [50, 0, 40, 20], 'top-right' => [90, 0, 40, 20],
            'top-right-corner' => [130, 0, 30, 20], 'right-top' => [130, 20, 30, 30],
            'right-middle' => [130, 50, 30, 30], 'right-bottom' => [130, 80, 30, 30],
            'bottom-right-corner' => [130, 110, 30, 40], 'bottom-right' => [90, 110, 40, 40],
            'bottom-center' => [50, 110, 40, 40], 'bottom-left' => [10, 110, 40, 40],
            'bottom-left-corner' => [0, 110, 10, 40], 'left-bottom' => [0, 80, 10, 30],
            'left-middle' => [0, 50, 10, 30], 'left-top' => [0, 20, 10, 30],
        ];
        $css = '';
        $expected = [];
        foreach ($positions as $name => $bounds) {
            $color = sprintf('%06x', count($expected) + 1);
            $css = '@'.$name.' {content:""; background:#'.$color.'}'.$css;
            $expected[] = [$color, ...$bounds];
        }
        $html = '<style>@page {size:160px 150px; margin:20px 30px 40px 10px;'.$css.'}</style><body hidden>';
        self::assertSame($expected, $this->rectangles($html));
        $bytes = Pdf::html($html)->output();
        self::assertSame(16, substr_count($bytes, '/Artifact BMC'));
        self::assertStringNotContainsString(' Tj', $bytes);
        self::assertStringNotContainsString('/MCID', $bytes);
    }

    #[TestWith(['@top-left', 20, 0, 120, 20])]
    #[TestWith(['@bottom-center', 20, 80, 120, 20])]
    #[TestWith(['@top-right', 20, 0, 120, 20])]
    #[TestWith(['@left-top', 0, 20, 20, 60])]
    #[TestWith(['@right-middle', 140, 20, 20, 60])]
    #[TestWith(['@left-bottom', 0, 20, 20, 60])]
    public function testOneEmptyBoxFillsItsEdge(string $box, int $x, int $y, int $w, int $h): void
    {
        $html = '<style>@page {size:160px 100px; margin:20px; padding:4px; border:2px solid;'
            .$box.' {content:"   "; background:navy} }</style>X';
        self::assertSame([['000080', $x, $y, $w, $h]], $this->rectangles($html));
    }

    public function testEmptyBoxesCanSplitAnEdgeOrKeepTheMiddleCentered(): void
    {
        $html = '<style>@page {size:160px 100px; margin:20px;'
            .'@top-left {content:""; background:blue} @top-right {content:""; background:red}'
            .'@left-middle {content:""; background:blue} @left-top {content:""; background:red}'
            .'@right-middle {content:""; background:blue} @right-bottom {content:""; background:red}'
            .'@bottom-left {content:""; background:blue} @bottom-right {content:"X"; background:red}}</style>X';
        self::assertSame([
            ['0000ff', 20, 0, 60, 20], ['ff0000', 80, 0, 60, 20],
            ['0000ff', 140, 40, 20, 20], ['ff0000', 140, 60, 20, 20],
            ['ff0000', 20, 80, 120, 20],
            ['0000ff', 0, 40, 20, 20], ['ff0000', 0, 20, 20, 20],
        ], $this->rectangles($html));
    }

    public function testTheHeaderBandStaysOnTheCoverWithoutChangingBodyTagsOrLanguages(): void
    {
        $html = '<html lang=en><style>@page {size:160px 80px; margin:20px;'
            .'@top-center {content:"Orders"; background:navy; color:white; text-transform:uppercase}}'
            .'@page:first {@top-center {content:""}}</style><h1>Order</h1>'
            .'<p style="break-before:page">One <span lang=fr>livre</span></p>';
        $bytes = Pdf::html($html)->output();
        self::assertSame(['Document', 'H1', 'P'], $this->structure($bytes, [1, 1]));
        self::assertStringContainsString('/L1 << /Lang (fr) >>', $bytes);
        self::assertStringContainsString("/Span /L1 BDC\n<".bin2hex('livre')."> Tj\nEMC", $bytes);
        self::assertSame(2, preg_match_all('~^stream\n(/(?:H1|P) << .*?)endstream~ms', $bytes, $streams));
        [$cover, $next] = $streams[1];
        foreach ([$cover, $next] as $stream) {
            self::assertStringContainsString("/Artifact BMC\nq\n0.000000 0.000000 0.501961 rg\n"
                ."15.00 45.00 90.00 15.00 re f\nQ\nEMC", $stream);
        }
        self::assertStringNotContainsString('/Type /Pagination', $cover);
        self::assertStringContainsString('/Type /Pagination', $next);
        preg_match_all('/<([0-9a-f]+)> Tj/', $next, $text);
        self::assertSame('One livreORDERS', hex2bin(implode('', $text[1])));
    }

    #[TestWith(['top-center', 'line-height:21px'])]
    #[TestWith(['bottom-right-corner', 'line-height:21px'])]
    #[TestWith(['top-center', 'line-height:20px; padding-bottom:1px'])]
    #[TestWith(['bottom-right-corner', 'line-height:19px; padding-top:10%'])]
    public function testAnOversizedLabelFailsBeforeItsBackgroundIsPainted(string $box, string $style): void
    {
        $html = '<style>@page {margin:20px; @'.$box.' {content:"X"; background:navy; '.$style.'}}</style>X';
        $flow = Flow::read($html, new Paper());
        $boxes = $flow->marginsFor('', 0)['boxes'];
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must fit within the height');
        (new MarginLayout(null))->items($flow->paper, $boxes, ['page' => 1, 'pages' => 1])->current();
    }

    public function testPageNumberChangesTheSplitWithoutMovingBodyText(): void
    {
        $html = '<style>@page {size:160px 60px; margin:20px; font:16px/20px Courier;'
            .'@top-left {content:"A"; background:blue; color:white}'
            .'@top-right {content:counter(page); background:yellow}}'
            .'@page:first {counter-set:page 9}</style><p>X</p><p>Y</p>';
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        $bytes = $pdf->output();
        self::assertStringContainsString('/PageLabels << /Nums [0 << /S /D /St 9 >>]', $bytes);
        self::assertSame(2, substr_count($bytes, '/P << /MCID '));
        self::assertSame(2, substr_count($bytes, '/Type /MCR '));
        preg_match_all('/^stream\n(.*?)endstream/ms', $bytes, $streams);
        self::assertCount(2, $streams[1]);
        foreach ([
            ['X', '45.00', '60.00', '45.00', '97.80', '9'],
            ['Y', '30.00', '45.00', '60.00', '90.60', '10'],
        ] as $i => [$body, $first, $start, $last, $x, $number]) {
            $stream = $streams[1][$i];
            self::assertStringContainsString('15.00 19.50 Tm <'.bin2hex($body)."> Tj\nET\nEMC\n/Artifact BMC\n"
                ."q\n0.000000 0.000000 1.000000 rg\n15.00 30.00 $first 15.00 re f\nQ\nEMC\n"
                ."/Artifact << /Type /Pagination >> BDC\nBT\n1.000000 1.000000 1.000000 rg", $stream);
            self::assertStringContainsString("15.00 34.50 Tm <41> Tj\n0 g\nET\nEMC\n/Artifact BMC\n"
                ."q\n1.000000 1.000000 0.000000 rg\n$start 30.00 $last 15.00 re f\nQ\nEMC\n"
                ."/Artifact << /Type /Pagination >> BDC\nBT\n", $stream);
            self::assertStringContainsString($x.' 34.50 Tm <'.bin2hex($number).'> Tj', $stream);
        }
    }

    public function testBackgroundResolvesTheWinningBoxColorIndependentlyOfPagePaint(): void
    {
        $html = '<style>html {color:navy} @page {background:red; @top-left {content:""; background:currentColor}'
            .'@top-right {content:"X"}} @page Report {color:green; @top-left {background:yellow}}'
            .'@page :left {@top-left {background-color:currentColor !important}}'
            .'@page Report:left {@top-left {color:blue; background:yellow}}</style>X';
        $flow = Flow::read($html, new Paper());
        self::assertFalse($flow->needsSectionPlan());
        foreach ([['', 0, '000080'], ['Report', 1, '0000ff'], ['Report', 2, 'ffff00']] as [$name, $index, $color]) {
            $boxes = $flow->marginsFor($name, $index)['boxes'];
            self::assertSame($color, $boxes['top-left']['background-color']);
            self::assertNull($boxes['top-right']['background-color']);
        }
    }

    #[TestWith(['background: none padding-box navy content-box'])]
    #[TestWith(['background-color: NAVY; background-clip: content-box'])]
    #[TestWith(['background: navy; background-clip: initial'])]
    #[TestWith(['background: navy; background-clip: unset'])]
    public function testClippingAreasCoincideForAnUnpaddedBox(string $background): void
    {
        $prefix = '<style>@page { @top-center {content:"Orders"; color:white;';
        $suffix = '}}</style>Body';
        self::assertSame(Pdf::html($prefix.'background:navy'.$suffix)->output(),
            Pdf::html($prefix.$background.$suffix)->output());
    }

    #[TestWith(['background-color:transparent'])]
    #[TestWith(['background-color:#6390'])]
    #[TestWith(['background:rgb(255 0 0 / 0%)'])]
    #[TestWith(['background:none'])]
    #[TestWith(['background:content-box'])]
    #[TestWith(['background:initial'])]
    #[TestWith(['background-color:unset'])]
    public function testTransparentResetsPreserveTheLabel(string $reset): void
    {
        $prefix = '<style>@page {background:navy; @top-center {content:"Orders"; color:white;';
        $suffix = '}}</style>Body';
        self::assertSame(Pdf::html($prefix.$suffix)->output(),
            Pdf::html($prefix.'background:red;'.$reset.$suffix)->output());
    }

    #[TestWith([''])]
    #[TestWith(['content:none'])]
    #[TestWith(['content:normal'])]
    public function testSuppressedBoxesPaintNothing(string $declaration): void
    {
        $html = '<style>@page {@top-center {background:navy;'.$declaration.'}}</style>X';
        self::assertSame(Pdf::html('X')->output(), Pdf::html($html)->output());
    }

    public function testZeroAreaAndFractionalShares(): void
    {
        $html = '<style>@page {size:121px 100px; margin:20px 0 0;'
            .'@top-left {content:""; background:blue} @top-right {content:""; background:red}'
            .'@bottom-right {content:""; background:red} @top-left-corner {content:""; background:blue}}</style>X';
        self::assertSame([['0000ff', 0, 0, 60.5, 20], ['ff0000', 60.5, 0, 60.5, 20]], $this->rectangles($html));
        self::assertStringContainsString('45.375000 60.00 45.375000 15.00 re f', Pdf::html($html)->output());
    }

    #[TestWith(['background:URL(pattern.png)'])]
    #[TestWith(['background-color:#6398'])]
    #[TestWith(['background:navy blue'])]
    #[TestWith(['background-clip:text'])]
    public function testInvalidBackgroundsFailEvenWithoutGeneratedContent(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {@page {@top-center {'.$rule.'}}}</style>X');
    }

    private function rectangles(string $html, Font $font = Font::Courier): array
    {
        $flow = Flow::read($html, new Paper(), $font);
        $boxes = $flow->marginsFor('', 0)['boxes'];
        $rectangles = [];
        foreach ((new MarginLayout(null))->items($flow->paper, $boxes, ['page' => 1, 'pages' => 1]) as $item) {
            if ($item instanceof Rectangle) {
                $rectangles[] = [$item->color, $item->leftPx, $item->topPx, $item->widthPx, $item->heightPx];
            }
        }

        return $rectangles;
    }
}
