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

final class MarginBoxMaxContentTest extends TestCase
{
    public function testBackgroundWidensWhenThePageNumberGainsADigit(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/margin-box-max-content-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        preg_match_all('/^stream\n(.*?)endstream/ms', $pdf->output(), $streams);
        self::assertCount(2, $streams[1]);
        foreach ([['P9', '147.00', '18.00'], ['P10', '138.00', '27.00']] as $i => [$label, $x, $width]) {
            $stream = $streams[1][$i];
            self::assertStringContainsString('55.50 90.75 69.00 21.00 re f', $stream);
            self::assertStringContainsString('63.00 96.75 Tm <'.bin2hex('Orders').'> Tj', $stream);
            self::assertStringContainsString($x.' 19.50 '.$width.' 18.00 re f', $stream);
            self::assertStringContainsString($x.' 24.00 Tm <'.bin2hex($label).'> Tj', $stream);
        }
    }

    public function testAllSixLabelsMatchWptDimensions011(): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-page/margin-boxes/dimensions-011-print';
        $input = file_get_contents($path.'.html');
        $reference = file_get_contents($path.'-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        preg_match_all('/width:([\d.]+)em;[^>]+>(x+)</', $reference, $labels);
        self::assertSame(['4', '12', '4', '7.5', '5', '2'], $labels[1]);
        $html = preg_replace('/<link rel="stylesheet"[^>]*>/', '', $input);
        self::assertIsString($html);
        $html = str_replace(
            ['16px/1 Ahem', 'white-space: pre-wrap;', 'vertical-align: top;', 'width: 4em;', 'width: 2em;'],
            ['12px/1 Courier', '', 'vertical-align: top; font:20px/12px Courier;', 'width: 4ch;', 'width: 2ch;'],
            $html,
        );
        $pdf = Pdf::html($html);
        self::assertEquals([new Paper(384, 336, 72)], $pdf->papers);
        $flow = Flow::read($html, new Paper());
        $layers = (new MarginLayout(null))->layers($flow->paper, $flow->marginsFor('', 0)['boxes'], 1, 1);
        $boxes = iterator_to_array($layers);
        self::assertCount(6, $boxes);
        foreach ([
            [0, 'ff69b4', 72, 20], [1, '00ffff', 120, 40], [2, 'ffff00', 264, 60],
            [5, 'ffff00', 72, 284], [4, '00ffff', 162, 304], [3, 'ff69b4', 288, 324],
        ] as $i => [$index, $color, $left, $top]) {
            [$fill, $line] = $boxes[$index][1];
            self::assertEquals(new Rectangle($color, $left, $top, $labels[1][$i] * 12, 12), $fill);
            self::assertSame([$left, $labels[2][$i]], [$line->leftPx, $line->text]);
        }
    }

    #[TestWith(['border-box'])]
    #[TestWith(['content-box'])]
    public function testPageMarginBoxesAddBordersAndPaddingAfterMeasuringText(string $sizing): void
    {
        self::assertSame([[118, 2, 44, 36]],
            $this->bounds('@top-center {content:"XX"; background:navy; box-sizing:'.$sizing.'; margin:auto;'
                .'inline-size:max-content; block-size:MAX-CONTENT; padding:4px 8px; border:2px solid transparent}'));
    }

    #[TestWith(['width:0; height:0; min-width:max-content; min-height:max-content'])]
    #[TestWith(['max-width:max-content; max-height:max-content'])]
    #[TestWith(['inline-size:100%; block-size:100%; max-inline-size:max-content; max-block-size:max-content'])]
    #[TestWith(['width:max-content; height:max-content; max-width:5px; min-width:max-content'])]
    public function testSizeLimitsUseTextWidthAndLineHeight(string $css): void
    {
        self::assertSame([[126, 6, 28, 28]],
            $this->bounds('@top-center {content:"XX"; background:navy; padding:2px; margin:auto; box-sizing:border-box; '.$css.'}'));
    }

    public function testSpaceForAdjacentBoxesAccountsForFractionalGlyphWidths(): void
    {
        self::assertEquals([[40, 0, 9.6, 40], [49.6, 0, 190.4, 40]],
            $this->bounds('@top-left {content:"X"; font-size:16px; width:max-content; background:navy}'
                .'@top-right {content:"A"; background:yellow}'));
        self::assertEquals([[40, 0, 95.2, 40], [135.2, 0, 9.6, 40], [144.8, 0, 95.2, 40]],
            $this->bounds('@top-left {content:"A"; background:navy}'
                .'@top-center {content:"X"; font-size:16px; width:max-content; background:yellow}'
                .'@top-right {content:"B"; background:navy}'));
        self::assertEqualsWithDelta([[40, 0, 18.88, 40], [58.88, 0, 181.12, 40]],
            $this->bounds('@top-left {content:"W"; font:20px/24px Helvetica; max-width:max-content; background:navy}'
                .'@top-right {content:"A"; background:yellow}'), 1e-10);
    }

    public function testLabelWidthIncludesIndentAndSpacingAfterCaseConversion(): void
    {
        self::assertSame([[40, 0, 48, 40], [214, 0, 26, 40]],
            $this->bounds('@top-left {content:"a b"; text-transform:uppercase; letter-spacing:2px;'
                .'word-spacing:3px; text-indent:5px; width:max-content; background:navy}'
                .'@top-right {content:"ß"; text-transform:uppercase; letter-spacing:2px; width:max-content; background:navy}'));
    }

    public function testEmptyLabelsHaveNoIntrinsicSize(): void
    {
        self::assertSame([[137, 17, 6, 6]], $this->bounds('@top-center {content:""; margin:auto; text-indent:4px;'
            .'width:max-content; height:max-content; padding:3px; background:navy}'));
    }

    public function testTheCascadeCanOverrideAnIntrinsicSize(): void
    {
        self::assertSame([[40, 0, 12, 40], [190, 0, 50, 40]], $this->bounds(
            '@top-left {content:"X"; background:navy; --size:max-content; width:var(--size) !important; width:30px}'
            .'@top-right {content:"Y"; background:yellow; width:max-content; inline-size:50px}'));
    }

    public function testAutomaticMarginsCenterTheMeasuredLabelAtEachCorner(): void
    {
        $css = '';
        foreach (['top-left', 'top-right', 'bottom-left', 'bottom-right'] as $corner) {
            $css .= '@'.$corner.'-corner {content:"A"; background:navy; font:16px/20px Courier; margin:auto;'
                .'width:max-content; height:max-content}';
        }
        self::assertEquals([[15.2, 10, 9.6, 20], [255.2, 10, 9.6, 20], [255.2, 150, 9.6, 20], [15.2, 150, 9.6, 20]],
            $this->bounds($css));
    }

    public function testWholePixelIndentsArePreservedWithFractionalWidths(): void
    {
        self::assertEquals([[40, 0, 9.6, 40], [49.6, 0, 190.4, 40]], $this->bounds(
            '@top-left {content:"X"; font-size:16px; width:max-content; background:navy}'
            .'@top-right {content:"A"; background:navy; text-indent:62.5%}'));
    }

    public function testFractionalWidthsArePreservedOnTheLargestSheet(): void
    {
        $html = '<style>@page {size:19200px 180px; margin:40px; font:16px/20px Courier;'
            .'@top-left {content:"X"; width:max-content; background:navy}'
            .'@top-center {content:"'.str_repeat('A', 990).'"; background:navy}'
            .'@top-right {content:"'.str_repeat('B', 490).'"; background:navy}}</style>X';
        $flow = Flow::read($html, new Paper());
        $boxes = iterator_to_array((new MarginLayout(null))->layers($flow->paper, $flow->marginsFor('', 0)['boxes'], 1, 1));
        self::assertEquals(9.6, $boxes[0][1][0]->widthPx);
        self::assertEqualsWithDelta(19120 * 990 / 1970, $boxes[1][1][0]->widthPx, 1e-9);
        self::assertEqualsWithDelta(19120 * 490 / 1970, $boxes[2][1][0]->widthPx, 1e-9);
        self::assertCount(1, Pdf::html($html)->papers);
    }

    public function testEachHeaderFitsItsRunningTitle(): void
    {
        $html = '<style>@page {size:280px 180px; margin:40px; font:20px/24px Courier;'
            .'@top-center {content:string(t); width:max-content; height:max-content; background:navy}}'
            .'p {string-set:t content()} p + p {break-before:page}</style><p>Code</p><p>Orders</p>';
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        self::assertStringContainsString('87.00 105.00 36.00 18.00 re f', $pdf->output());
        self::assertStringContainsString('78.00 105.00 54.00 18.00 re f', $pdf->output());
    }

    #[TestWith(['@top-center {content:"X"; width:max-content; max-width:11px}'])]
    #[TestWith(['@top-center {content:"X"; height:max-content; max-height:23px}'])]
    #[TestWith(['@top-left {content:"X"; width:max-content} @top-right {content:""; width:189px}'])]
    #[TestWith(['@left-top {content:"Code"; width:max-content}'])]
    #[TestWith(['@top-center {content:"X"; width:max-content; text-indent:50%}'])]
    public function testTheLabelAndAdjacentBoxesMustFitTogether(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->bounds($css);
    }

    #[TestWith(['p {width:max-content}'])]
    #[TestWith(['@page {height:max-content}'])]
    #[TestWith(['@page {@top-left {padding:max-content}}'])]
    #[TestWith(['@page {@top-left {width:max-content()}}'])]
    #[TestWith(['@page {@top-left {width:max-content auto}}'])]
    public function testMaxContentAppliesOnlyToPageMarginBoxes(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p>X</p>');
    }

    private function bounds(string $css): array
    {
        $flow = Flow::read('<style>@page {size:280px 180px; margin:40px; font:20px/24px Courier;'.$css.'}</style>X', new Paper());
        $items = (new MarginLayout(null))->items($flow->paper, $flow->marginsFor('', 0)['boxes'], 1, 1);
        $bounds = [];
        foreach ($items as $item) {
            if ($item instanceof Rectangle) {
                $bounds[] = [$item->leftPx, $item->topPx, $item->widthPx, $item->heightPx];
            }
        }

        return $bounds;
    }
}
