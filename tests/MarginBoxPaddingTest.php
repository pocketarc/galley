<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\MarginLayout;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class MarginBoxPaddingTest extends TestCase
{
    public function testEmptyPaddingReservesHeaderSpaceAndTheFooterClipsToContent(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/margin-box-padding-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        preg_match_all('/^stream\n(.*?)endstream/ms', $pdf->output(), $matches);
        self::assertCount(2, $matches[1]);
        foreach (['North', 'South'] as $index => $body) {
            $stream = $matches[1][$index];
            $page = 'P'.($index + 1);
            self::assertSame(3, substr_count($stream, ' re f'));
            self::assertStringContainsString('22.50 60.00 45.00 30.00 re f', $stream);
            self::assertStringContainsString('67.50 60.00 90.00 30.00 re f', $stream);
            self::assertStringContainsString('49.50 3.75 94.50 18.75 re f', $stream);
            self::assertStringContainsString('22.50 46.50 Tm <'.bin2hex($body).'> Tj', $stream);
            self::assertStringContainsString('126.00 72.75 Tm <414243> Tj', $stream);
            self::assertStringContainsString('87.75 9.00 Tm <'.bin2hex($page).'> Tj', $stream);
        }
    }

    public function testComparisonsUseTheEdgeAndCornerDimensions(): void
    {
        $style = 'content:"X"; background:navy content-box;';
        $rule = $style.'padding:min(25%, .25em) clamp(2px, 10%, 16px); margin-inline:0 max(-10%, -8px)';
        $expected = '@top-left-corner {'.$style.'padding:5px 4px; margin-right:-4px}'
            .'@top-left {'.$style.'padding:5px 16px; margin-right:-8px}';
        self::assertSame($this->layout($expected), $this->layout('@top-left-corner {'.$rule.'} @top-left {'.$rule.'}'));
    }

    public function testTheHeaderAndCornerUseTheirOwnPercentageBases(): void
    {
        $rule = 'content:"X"; padding:calc(25% - .25em) calc(10% + .5ch); background:navy content-box';
        [$rectangles, $lines] = $this->layout('@top-left-corner {'.$rule.'} @top-left {'.$rule.'}');
        self::assertSame([[10, 5, 20, 30], [66, 5, 148, 30]], $rectangles);
        self::assertSame([['X', 18, 25.5], ['X', 66, 25.5]], $lines);
        self::assertSame($this->layout('@top-left {content:"A"}'),
            $this->layout('@top-left {content:"A"; padding:calc(10% - 2em)}'));
    }

    public function testPercentagesUseTheFullEdgeOrTheCornerOnEachAxis(): void
    {
        $css = '';
        foreach (['top-left-corner', 'top-left', 'top-right', 'left-top', 'left-bottom'] as $box) {
            $css .= '@'.$box.' {content:"X"; padding:10%; background:navy content-box}';
        }
        [$rectangles, $lines] = $this->layout($css);
        self::assertSame([
            [4, 4, 32, 32], [60, 4, 60, 32], [160, 4, 60, 32],
            [4, 100, 32, 30], [4, 50, 32, 30],
        ], $rectangles);
        self::assertSame([
            ['X', 24, 25.5], ['X', 60, 25.5], ['X', 208, 25.5],
            ['X', 14, 123], ['X', 14, 68],
        ], $lines);
    }

    public function testSideLabelsShareTheHeightInProportionToTheirPaddedLineHeights(): void
    {
        [$rectangles, $lines] = $this->layout('@right-top {content:"A"; background:blue; padding:5px 0 10px}'
            .'@right-bottom {content:"B"; background:red; padding:5px 0; line-height:50px}');
        self::assertSame([[240, 40, 40, 40], [240, 80, 40, 60]], $rectangles);
        self::assertSame(['A', 254, 63], $lines[0]);
        self::assertSame(254, $lines[1][1]);
    }

    public function testTheWiderPaddedEndDeterminesTheSpaceAvailableForTheCenter(): void
    {
        [$rectangles, $lines] = $this->layout('@top-left {content:"A"; padding-left:12px; background:red}'
            .'@top-center {content:"XY"; background:yellow} @top-right {content:"AB"; padding-right:24px; background:blue}');
        self::assertSame([[40, 0, 80, 40], [120, 0, 40, 40], [160, 0, 80, 40]], $rectangles);
        self::assertSame([['A', 52, 25.5], ['XY', 128, 25.5], ['AB', 192, 25.5]], $lines);
    }

    public function testLonghandsUseTheWinningBoxFontAndRootMetrics(): void
    {
        $html = '<style>html {font:16px/20px Helvetica}'
            .'@page {padding:7px; @top-left {content:"X"; padding:1px 1rem 0.5rlh 1ch; padding-top:0.5em !important}}'
            .'@page :first {@top-left {font:20px/25px Courier; padding-top:4px; padding-right:1lh}}'
            .'@page {@bottom-left {content:"Y"}}</style>Text';
        $flow = Flow::read($html, new Paper());
        self::assertSame([10, 25, 10, 12], $flow->marginsFor('', 0)['boxes']['top-left']['padding']);
        self::assertSame([0, 0, 0, 0], $flow->marginsFor('', 0)['boxes']['bottom-left']['padding']);
        self::assertFalse($flow->needsSectionPlan());
    }

    public function testPercentagesUseTheFinalDimensionsOfEachSheet(): void
    {
        $html = '<style>@page {size:280px 180px; margin:40px; @top-left {content:""; padding:10%; background:red content-box}}'
            .'@page :left {width:100px; margin-top:30px; padding:0 10px; border:5px solid}'
            .'p {break-before:page}</style><p>One</p><p>Two</p>';
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        self::assertSame(130, $pdf->papers[1]->widthInsideMarginsPx);
        self::assertStringContainsString('45.00 108.00 120.00 24.00 re f', $pdf->output());
        self::assertStringContainsString('39.75 114.75 78.00 18.00 re f', $pdf->output());
    }

    #[TestWith(['border-box', [40, 0, 200, 40]])]
    #[TestWith(['padding-box', [40, 0, 200, 40]])]
    #[TestWith(['content-box', [60, 5, 170, 25]])]
    public function testTheBackgroundClipLeavesTextInPlace(string $clip, array $expected): void
    {
        [$rectangles, $lines] = $this->layout('@top-center {content:"X"; padding:5px 10px 10px 20px;'
            .'background:blue; background-clip:'.$clip.'}');
        self::assertSame([$expected], $rectangles);
        self::assertSame([['X', 139, 23]], $lines);
    }

    public function testInheritedJustificationUsesTheInnerWidth(): void
    {
        $html = '<style>html {text-align-last:justify} @page {size:160px 100px; margin:20px;'
            .' @top-left {font:20px/20px Courier; content:"A B"; text-align:inherit; padding:0 24px 0 12px}}</style>X';
        $flow = Flow::read($html, new Paper());
        $boxes = $flow->marginsFor('', 0)['boxes'];
        [$line] = iterator_to_array((new MarginLayout(null))->lines($flow->paper, $boxes, 1, 1));
        self::assertSame(32, $line->leftPx);
        self::assertSame(48.0, $line->wordSpacingPx);
    }

    public function testZeroSizeAndSuppressedBoxesNeedNoSpaceForPadding(): void
    {
        $css = '<style>@page {margin:0; @top-left-corner {content:""; padding:50%; background:blue}'
            .'@bottom-right {content:none; padding:123px} }</style>';
        self::assertSame(Pdf::html('<style>@page {margin:0}</style>X')->output(), Pdf::html($css.'X')->output());
        self::assertSame([[], []], $this->layout('@top-left {content:""; padding:50%; background:blue content-box}'));
    }

    #[TestWith(['@top-left {content:"A"; padding-left:189px}'])]
    #[TestWith(['@top-left {content:"A"; padding:8px 0}'])]
    #[TestWith(['@bottom-left-corner {content:"A"; padding:0 15px}'])]
    #[TestWith(['@bottom-left-corner {content:""; padding:21px 0}'])]
    #[TestWith(['@left-middle {content:""; padding:0 21px}'])]
    #[TestWith(['@right-top {content:"A"; padding-top:60px} @right-bottom {content:"B"}'])]
    #[TestWith(['@top-left {content:""; padding-left:101px} @top-center {content:""}'])]
    #[TestWith(['@left-bottom {content:"X"; padding-left:1%}'])]
    #[TestWith(['@top-center {content:""; padding:0.01%}'])]
    public function testOverflowAndFractionalPixelsFail(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->layout($css);
    }

    #[TestWith(['padding:max(10px, 1vw)'])]
    #[TestWith(['margin-inline:min(5%, 1vh)'])]
    #[TestWith(['padding-left:clamp(1px, none, 5px)'])]
    #[TestWith(['padding:calc(1px + 1vw)'])]
    #[TestWith(['padding-left:calc(1px +/**/2px)'])]
    #[TestWith(['padding-left:1vw'])]
    #[TestWith(['padding:5px 1px 2px 1px 0'])]
    #[TestWith(['padding-top:10px 20px'])]
    #[TestWith(['padding-right:auto'])]
    #[TestWith(['padding-inline:1px -1px'])]
    #[TestWith(['padding-bottom:-1%'])]
    public function testInvalidPaddingFailsInInactiveRules(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {@page {@top-center {'.$css.'}}}</style>X');
    }

    private function layout(string $css): array
    {
        $html = '<style>@page {size:280px 180px; margin:40px; font:20px/25px Courier;'.$css.'}</style>X';
        $flow = Flow::read($html, new Paper());
        $boxes = $flow->marginsFor('', 0)['boxes'];
        $rectangles = $lines = [];
        foreach ((new MarginLayout(null))->items($flow->paper, $boxes, 1, 1) as $item) {
            if ($item instanceof Rectangle) {
                $rectangles[] = [$item->leftPx, $item->topPx, $item->widthPx, $item->heightPx];
            } else {
                $lines[] = [$item->text, $item->leftPx, $item->baselinePx];
            }
        }

        return [$rectangles, $lines];
    }
}
