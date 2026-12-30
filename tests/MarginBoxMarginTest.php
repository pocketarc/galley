<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\MarginLayout;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLine;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class MarginBoxMarginTest extends PaginationTestCase
{
    public function testAdjacentMarginsLeaveAGapOnBothSheets(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/margin-box-margins-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(['Document', 'P', 'P'], $this->structure($bytes, [1, 1]));
        preg_match_all('/^stream\n(.*?)endstream/ms', $bytes, $streams);
        self::assertCount(2, $streams[1]);
        foreach (['North', 'South'] as $i => $body) {
            $stream = $streams[1][$i];
            self::assertSame(2, substr_count($stream, '/Artifact << /Type /Pagination >> BDC'));
            self::assertSame(3, substr_count($stream, '/Artifact BMC'));
            preg_match_all('/^([\d. ]+) re f$/m', $stream, $fills);
            self::assertSame([
                '15.00 67.50 40.50 18.75', '64.50 67.50 81.00 18.75', '15.00 7.50 121.50 18.75',
            ], $fills[1]);
            self::assertStringContainsString('15.00 46.50 Tm <'.bin2hex($body).'> Tj', $stream);
            self::assertStringContainsString('109.50 72.75 Tm <436f6465> Tj', $stream);
            self::assertStringContainsString('118.50 12.75 Tm <'.bin2hex('P'.($i + 1)).'> Tj', $stream);
        }
    }

    public function testPercentageMarginsAndPaddingUseTheFinalDimensionsOfEachSheet(): void
    {
        $html = '<style>@page {size:280px 180px; margin:40px;'
            .'@top-left {content:""; margin:5%; padding:5%; background:red content-box}}'
            .'@page :left {width:110px; margin-top:20px; padding:0 10px; border:5px solid}'
            .'p {break-before:page}</style><p>One</p><p>Two</p>';
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        self::assertSame(140, $pdf->papers[1]->widthInsideMarginsPx);
        $bytes = $pdf->output();
        self::assertStringContainsString('45.00 108.00 120.00 24.00 re f', $bytes);
        self::assertStringContainsString('40.50 121.50 84.00 12.00 re f', $bytes);
    }

    public function testPercentageMarginsMatchTheTopAndRightEdgesOfWptDimensions012(): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-page/margin-boxes/dimensions-012-print';
        $input = file_get_contents($path.'.html');
        $reference = file_get_contents($path.'-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        self::assertStringContainsString('width:4em; background:hotpink;', $reference);
        self::assertStringContainsString('margin-left:5em; margin-top:1em; margin-bottom:1em; width:6em;', $reference);
        self::assertStringContainsString('margin-top:1em; height:3em; background:hotpink;', $reference);
        self::assertStringContainsString('margin-left:1.25em; margin-top:4em; width:2.5em; height:4em;', $reference);
        $html = preg_replace(['/<link rel="stylesheet"[^>]*>/', '/@top-left-corner\s*\{[^}]*\}/'], '', $input);
        self::assertIsString($html);
        $html = str_replace(
            ['16px/1 Ahem', 'white-space: pre-wrap;', 'content: "xxx";', 'content: "xx";', 'content: "x\ax";'],
            ['20px/1 Courier', '', 'content: "xxx"; letter-spacing:12px;', 'content: "xx"; letter-spacing:16px;',
                'content: "x"; line-height:2em;'],
            $html,
        );
        $flow = Flow::read($html, new Paper());
        self::assertSame([640, 560], [$flow->paper->widthPx, $flow->paper->heightPx]);
        $rectangles = [];
        foreach ($this->items($flow) as $item) {
            if ($item instanceof Rectangle) {
                $rectangles[] = $item;
            }
        }
        self::assertEquals([
            new Rectangle('ff69b4', 140, 0, 80, 80), new Rectangle('ffff00', 320, 20, 120, 40),
            new Rectangle('ff69b4', 540, 100, 100, 60), new Rectangle('ffff00', 565, 240, 50, 80),
        ], $rectangles);
    }

    #[TestWith(['border-box', [6, 4, 42, 30]])]
    #[TestWith(['padding-box', [6, 4, 42, 28]])]
    #[TestWith(['content-box', [9, 5, 34, 25]])]
    public function testCornerMarginsStayOutsideTheBorderAndAllThreeClips(string $clip, array $bounds): void
    {
        $html = '<style>@page {size:240px 150px; margin:40px 60px; font:20px/25px Courier;'
            .'@top-left-corner {content:"X"; background:navy '.$clip.'; margin:10% 20% 15% 10%;'
            .'padding:1px 5px 2px 3px; border-bottom:2px solid red}}</style>X';
        [$fill, $border, $text] = $this->items(Flow::read($html, new Paper()));
        self::assertEquals(new Rectangle('000080', ...$bounds), $fill);
        self::assertEquals(new Rectangle('ff0000', 6, 32, 42, 2), $border);
        self::assertInstanceOf(TextLine::class, $text);
        self::assertSame([31, 23], [$text->leftPx, $text->baselinePx]);
    }

    public function testNamedPagesResolveMarginsWithTheWinningBoxFont(): void
    {
        $html = '<style>html {font:16px/20px Helvetica} @page {margin:100px;'
            .'@top-left {content:"X"; margin:1px 2px 0.5rlh 1rem; margin-top:0.5em !important}}'
            .'@page Report {@top-left {font:20px/25px Courier; margin-top:0; margin-right:1ch; margin-left:auto}'
            .'@bottom-left {content:"Y"}}</style>X';
        $flow = Flow::read($html, new Paper());
        self::assertSame([8, 2, 10, 16], $flow->marginsFor('', 0)['boxes']['top-left']['margin']);
        $boxes = $flow->marginsFor('Report', 0)['boxes'];
        self::assertSame([10, 12, 10, null], $boxes['top-left']['margin']);
        self::assertSame([0, 0, 0, 0], $boxes['bottom-left']['margin']);
        self::assertFalse($flow->needsSectionPlan());
    }

    public function testAutoCancelsEachSideAndSuppressedBoxesNeedNoSpace(): void
    {
        $html = '<style>@page {margin:40px; @right-middle {content:"X"; background:blue; %s}'
            .'@top-left {content:none; margin:300px}}</style>Body';
        self::assertSame(Pdf::html(sprintf($html, ''))->output(),
            Pdf::html(sprintf($html, 'margin:12px; margin:auto'))->output());
        $zero = '<style>@page {margin:0; @bottom-left-corner {margin:50%; background:red; content:""}}</style>X';
        self::assertSame([], $this->items(Flow::read($zero, new Paper())));
    }

    #[TestWith(['@top-left {content:"X"; margin-left:189px}'])]
    #[TestWith(['@top-center {content:"X"; margin:8px 0}'])]
    #[TestWith(['@bottom-right-corner {content:"X"; margin-right:20px; padding-left:7px; border:1px solid}'])]
    #[TestWith(['@left-top {content:"X"; margin:20px 0} @left-bottom {content:"X"; margin-top:11px}'])]
    #[TestWith(['@bottom-left {content:""; margin:0 26%} @bottom-center {content:""}'])]
    #[TestWith(['@right-middle {content:"X"; margin-right:1%}'])]
    public function testMarginsMustFitInWholePixels(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@page {size:280px 180px; margin:40px; font:20px/25px Courier;'.$css.'}</style>X');
    }

    #[TestWith(['margin-block:1px 2px 3px'])]
    #[TestWith(['margin-left:1vw'])]
    #[TestWith(['margin-bottom:1px auto'])]
    #[TestWith(['margin:0 auto 0 auto 0'])]
    #[TestWith(['margin-right:- 1%'])]
    public function testInvalidMarginsFailEvenInInactiveRules(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {@page {@left-top {'.$css.'}}}</style>X');
    }

    private function items(Flow $flow): array
    {
        $boxes = $flow->marginsFor('', 0)['boxes'];

        return iterator_to_array((new MarginLayout(null))->items($flow->paper, $boxes, ['page' => 1, 'pages' => 1]));
    }
}
