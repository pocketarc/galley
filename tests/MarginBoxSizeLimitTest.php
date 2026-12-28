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

final class MarginBoxSizeLimitTest extends TestCase
{
    public function testTheHeaderShrinksToItsMaximumAndTheFooterGrowsToItsMinimum(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/margin-box-size-limits-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        preg_match_all('/^stream\n(.*?)endstream/ms', $pdf->output(), $streams);
        self::assertCount(2, $streams[1]);
        foreach (['North', 'South'] as $i => $body) {
            $stream = $streams[1][$i];
            self::assertSame(6, substr_count($stream, ' re f'));
            self::assertStringContainsString('45.00 90.75 90.00 21.00 re f', $stream);
            self::assertStringContainsString('121.50 15.00 36.00 18.00 re f', $stream);
            self::assertStringContainsString('63.00 96.75 Tm <4f7264657273> Tj', $stream);
            self::assertStringContainsString('15.00 69.00 Tm <'.bin2hex($body).'> Tj', $stream);
            self::assertStringContainsString('139.50 19.50 Tm <'.bin2hex('P'.($i + 1)).'> Tj', $stream);
        }
    }

    #[TestWith(['min-width', 11, '0'])]
    #[TestWith(['max-width', 12, '100%'])]
    #[TestWith(['min-height', 11, '0'])]
    #[TestWith(['max-height', 12, '100%'])]
    public function testUpstreamComputedSizeLimits(string $property, int $count, string $size): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-sizing/parsing/'.$property.'-computed.html');
        self::assertIsString($html);
        self::assertStringContainsString('font-size: 40px', $html);
        preg_match_all('/test_computed_value\(["\']'.$property.'["\'], ["\']([^"\']+)["\'](?:, ["\']([^"\']+)["\'])?\);/',
            $html, $cases, PREG_SET_ORDER);
        self::assertCount($count, $cases);
        $width = str_ends_with($property, 'width');
        $checked = 0;
        foreach ($cases as $case) {
            $value = $case[1];
            if (str_contains($value, 'content') && $value !== 'max-content') {
                continue;
            }
            $expected = match ($case[2] ?? $value) {
                'none' => $width ? 200 : 100,
                '10px' => 10,
                '20%' => $width ? 40 : 20,
                'calc(10% + 40px)' => $width ? 60 : 50,
                '0px', 'max-content' => 0,
                '30px' => 30,
                default => self::fail($value),
            };
            $box = ($width ? '@top-left {width:' : '@left-top {height:').$size
                .'; content:""; background:blue; font-size:40px; '.$property.':'.$value.'}';
            $bounds = $width ? [40, 0, $expected, 40] : [0, 40, 40, $expected];
            self::assertSame($expected === 0 ? [] : [$bounds], $this->bounds($box), $box);
            ++$checked;
        }
        self::assertSame($count - 5, $checked);
    }

    public function testCalculatedLimitsShareTheFullRowBetweenLabels(): void
    {
        self::assertSame([[40, 0, 90, 40], [130, 0, 110, 40]],
            $this->bounds('@top-left {content:"XXX"; max-width:calc(50% + 1em); background:blue}'
                .'@top-right {content:"X"; min-inline-size:calc(50% + .5em); background:red}'));
    }

    public function testACalculatedWidthCanShrinkToZeroBeforeTheMinimumApplies(): void
    {
        self::assertSame([[40, 0, 60, 40]],
            $this->bounds('@top-left {content:"X"; background:blue; width:calc(5% - 1em); min-width:calc(25% + 10px)}'));
    }

    public function testTheSameCalculationUsesDifferentWidthsInTheHeaderAndCorner(): void
    {
        $style = ' {content:""; width:calc(50% + .5em); margin:auto; background:navy}';
        self::assertSame([[85, 0, 110, 40]], $this->bounds('@top-center'.$style));
        self::assertSame([[5, 0, 30, 40]], $this->bounds('@top-left-corner'.$style));
    }

    public function testTheRightMinimumLeavesTheLeftBelowItsMaximum(): void
    {
        $left = '@top-left {content:"XXX"; max-width:120px; background:blue}';
        self::assertSame([[40, 0, 120, 40], [160, 0, 80, 40]],
            $this->bounds($left.'@top-right {content:"X"; background:red}'));
        self::assertSame([[40, 0, 90, 40], [130, 0, 110, 40]],
            $this->bounds($left.'@top-right {content:"X"; background:red; min-width:55%}'));
    }

    public function testCappingTheCenterCanBringAnEndToItsOwnMaximum(): void
    {
        self::assertSame([[40, 0, 60, 40], [120, 0, 40, 40], [160, 0, 80, 40]],
            $this->bounds('@top-left {content:"X"; background:navy; max-width:5ch}'
                .'@top-center {content:"AB"; background:blue; max-width:20%}'
                .'@top-right {content:"X"; background:yellow}'));
    }

    public function testAnEndMinimumReservesTheSameRoomAcrossTheCenter(): void
    {
        self::assertSame([[40, 0, 80, 40], [120, 0, 40, 40], [160, 0, 80, 40]],
            $this->bounds('@top-left {content:"X"; background:navy; min-width:80px}'
                .'@top-center {content:"XX"; background:blue}'
                .'@top-right {content:"X"; background:yellow}'));
    }

    public function testTheHeightCalculationUsesTheFullSideColumn(): void
    {
        self::assertSame([[240, 40, 40, 30], [240, 70, 40, 70]],
            $this->bounds('@right-top {content:"A"; background:blue; max-height:calc(50% - .5em)}'
                .'@right-bottom {content:"B"; background:red; min-block-size:calc(50% + 1em)}'));
    }

    public function testTheHeightLimitsUseTheFullColumn(): void
    {
        self::assertSame([[240, 40, 40, 30], [240, 70, 40, 70]],
            $this->bounds('@right-top {content:"A"; background:blue; max-height:40%}'
                .'@right-bottom {content:"B"; background:red; min-height:70%}'));
        self::assertSame([[0, 105, 40, 35], [0, 75, 40, 30], [0, 40, 40, 35]],
            $this->bounds('@left-top {content:""; background:red} @left-bottom {content:""; background:red}'
                .'@left-middle {content:"X"; background:yellow; max-height:30%}'));
    }

    public function testAutomaticMarginsCenterACornerAfterBothLimitsApply(): void
    {
        self::assertSame([[10, 5, 20, 30]],
            $this->bounds('@top-left-corner {content:"X"; margin:auto; max-width:50%; max-height:75%;'
                .'box-sizing:border-box; padding:1px; border:2px solid transparent; background:navy}'));
    }

    #[TestWith(['content-box', [72, 2, 136, 36]])]
    #[TestWith(['border-box', [80, 5, 120, 30]])]
    public function testOnlyTheBorderBoxCountsPaddingAndBordersInTheLimits(string $sizing, array $expected): void
    {
        self::assertSame([$expected], $this->bounds('@top-center {content:"X"; margin:auto; max-width:60%;'
            .'max-height:30px; box-sizing:'.$sizing.'; padding:1px 6px; border:2px solid transparent; background:navy}'));
    }

    public function testMarginBoxesInheritBoxSizingFromTheSelectedPage(): void
    {
        $html = '<style>html{box-sizing:border-box}@page{size:280px 180px;margin:40px;'
            .'@top-center{content:"X";box-sizing:var(--sizing, inherit);max-width:60%;'
            .'padding:1px 6px;border:2px solid transparent;background:navy}}'
            .'@page :left{box-sizing:inherit}@page Notes{box-sizing:content-box}</style>A';
        $flow = Flow::read($html, new Paper());
        foreach ([['', 0, 136], ['', 1, 120], ['Notes', 1, 136], ['', 3, 120]] as [$name, $index, $expected]) {
            $boxes = $flow->marginsFor($name, $index)['boxes'];
            $items = (new MarginLayout(null))->items($flow->paper, $boxes, $index + 1, 4);
            $widths = [];
            foreach ($items as $item) {
                if ($item instanceof Rectangle) {
                    $widths[] = $item->widthPx;
                }
            }
            self::assertEquals([$expected], $widths);
        }
    }

    public function testTheMinimumWinsOverTheMaximumAndTheSpecifiedSize(): void
    {
        self::assertSame([[40, 10, 100, 30], [140, 0, 100, 40]],
            $this->bounds('@top-left {content:"A"; background:blue; width:0; height:1px;'
                .'min-width:50%; max-width:10%; min-height:30px; max-height:0}'
                .'@top-right {content:"B"; background:yellow}'));
    }

    public function testTheBorderBoxCannotBeSmallerThanItsPaddingAndBorders(): void
    {
        self::assertSame([[40, 30, 14, 10], [54, 0, 186, 40]],
            $this->bounds('@top-left {content:""; box-sizing:border-box; width:1px; height:2px; background:blue;'
                .'padding:3px 5px; border:2px solid transparent} @top-right {content:""; background:yellow}'));
    }

    public function testOuterMarginsRemainOutsideTheBorderBoxAndTheClip(): void
    {
        self::assertSame([[50, 10, 52, 24], [120, 0, 120, 40]],
            $this->bounds('@top-left {content:"X"; box-sizing:border-box; width:70px; height:32px; margin:6px 8px 2px 2px;'
                .'border:2px solid transparent; padding:2px 8px 2px 6px; background:blue content-box}'
                .'@top-right {content:"B"; background:red}'));
    }

    public function testAWinningFontSizesTheLimitsAndAutoAndNoneRemoveThem(): void
    {
        $html = '<style>@page {size:280px 180px; margin:40px; @top-center {content:"A"; background:navy;'
            .'max-width:5ch !important; min-width:150px; min-height:80px; max-height:10px}}'
            .'@page :first {@top-center {font:20px/24px Courier; max-width:none; min-width:auto; min-height:AUTO;'
            .'max-height:NONE}}</style>X';
        $flow = Flow::read($html, new Paper());
        $box = $flow->marginsFor('', 0)['boxes']['top-center'];
        self::assertSame(60, $box['max-width']);
        self::assertNull($box['min-width']);
        self::assertNull($box['min-height']);
        self::assertNull($box['max-height']);
        self::assertFalse($flow->needsSectionPlan());
        self::assertStringContainsString('82.50 105.00 45.00 30.00 re f', Pdf::html($html)->output());
    }

    public function testAutomaticSizesWithoutLimitsIgnoreBoxSizing(): void
    {
        $html = '<style>@page {size:280px 180px; margin:40px; @top-left {content:"X"; padding:1px;'
            .'border:2px solid; background:navy; %s}@top-right {content:"YY"; background:red}}</style>X';
        self::assertSame(Pdf::html(sprintf($html, ''))->output(),
            Pdf::html(sprintf($html, 'box-sizing:BORDER-BOX'))->output());
    }

    #[TestWith(['@top-center {content:"X"; max-width:11px}'])]
    #[TestWith(['@top-center {content:"X"; max-height:23px}'])]
    #[TestWith(['@top-left {content:"X"; max-width:20px; padding:0 5px; box-sizing:border-box}'])]
    #[TestWith(['@left-top {content:""; min-width:41px}'])]
    #[TestWith(['@right-bottom {content:"X"; height:100%; max-height:25px; border:1px solid; box-sizing:border-box}'])]
    #[TestWith(['@top-center {content:"X"; min-width:100px} @top-right {content:"X"; min-width:51px}'])]
    #[TestWith(['@left-top {content:""; min-height:51%} @left-bottom {content:""; min-height:50%}'])]
    #[TestWith(['@bottom-left {content:""; max-height:1%}'])]
    public function testLimitsMustFitBothTheLabelAndItsNeighbors(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->bounds($css);
    }

    #[TestWith(['max-inline-size:calc(1vw + 10px)'])]
    #[TestWith(['width:calc(100% -/**/1em)'])]
    #[TestWith(['min-block-size:calc(10px + 2vh)'])]
    #[TestWith(['height:calc(1lh -/**/1px)'])]
    #[TestWith(['min-width:none'])]
    #[TestWith(['max-height:auto'])]
    #[TestWith(['min-height:-1px'])]
    #[TestWith(['max-width:1vw'])]
    #[TestWith(['max-height:1px 2px'])]
    public function testInvalidLimitsFailInInactiveRules(string $declaration): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {@page {@top-right {'.$declaration.'}}}</style>X');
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
