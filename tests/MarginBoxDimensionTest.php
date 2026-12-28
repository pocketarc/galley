<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\MarginLayout;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLine;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class MarginBoxDimensionTest extends TestCase
{
    public function testTheCenteredTitleAndPageNumberKeepTheirSizesOnBothSheets(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/margin-box-dimensions-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        preg_match_all('/^stream\n(.*?)endstream/ms', $pdf->output(), $streams);
        self::assertCount(2, $streams[1]);
        foreach (['North', 'South'] as $i => $body) {
            $stream = $streams[1][$i];
            self::assertSame(6, substr_count($stream, ' re f'));
            self::assertStringContainsString('45.00 90.75 90.00 21.00 re f', $stream);
            self::assertStringContainsString('130.50 15.00 27.00 18.00 re f', $stream);
            self::assertStringContainsString('72.00 96.75 Tm <436f6465> Tj', $stream);
            self::assertStringContainsString('15.00 69.00 Tm <'.bin2hex($body).'> Tj', $stream);
            self::assertStringContainsString('139.50 19.50 Tm <'.bin2hex('P'.($i + 1)).'> Tj', $stream);
        }
    }

    #[TestWith(['001', [
        ['20%', 100, 74, 66, 26], ['70%', 400, 127, 76, 146],
        ['auto', 100, 300, 300, 100], ['auto', 0, 100, 100, 200],
    ]])]
    #[TestWith(['002', [
        ['20%', 100, 74, 66, 26], ['auto', 166, 0, 234, 100],
        ['auto', 400, 100, 100, 54], ['70%', 400, 154, 76, 146],
        ['70px', 324, 300, 76, 76], ['auto', 100, 300, 224, 100],
        ['auto', 0, 176, 100, 124], ['70px', 24, 100, 76, 76],
    ]])]
    public function testTheBorderAndLabelPositionsInWebPlatformTests(string $case, array $expected): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-page/margin-boxes/dimensions-'.$case.'-print';
        $input = file_get_contents($path.'.html');
        $reference = file_get_contents($path.'-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        self::assertStringContainsString('size: 500px 400px', $reference);
        preg_match_all('/>\s*(20%|70%|70px|auto)\s*</', $reference, $labels);
        self::assertEqualsCanonicalizing(array_column($expected, 0), $labels[1]);

        $pdf = Pdf::html($input, font: Font::TimesRoman);
        self::assertEquals([new Paper(500, 400, 100)], $pdf->papers);
        self::assertSame(4 * count($expected), substr_count($pdf->output(), ' re f'));
        $flow = Flow::read($input, new Paper(), Font::TimesRoman);
        $items = iterator_to_array((new MarginLayout(null))->items($flow->paper, $flow->marginsFor('', 0)['boxes'], 1, 1));
        self::assertCount(5 * count($expected), $items);
        foreach ($expected as $i => [$label, $x, $y, $w, $h]) {
            self::assertEquals([
                new Rectangle('000000', $x, $y, $w, 3), new Rectangle('000000', $x, $y + $h - 3, $w, 3),
                new Rectangle('000000', $x, $y + 3, 3, $h - 6), new Rectangle('000000', $x + $w - 3, $y + 3, 3, $h - 6),
            ], array_slice($items, $i * 5, 4));
            $line = $items[$i * 5 + 4];
            self::assertInstanceOf(TextLine::class, $line);
            self::assertSame([$label, $x + 3, $y + 17], [$line->text, $line->leftPx, $line->baselinePx]);
        }
    }

    #[TestWith(['auto-margins-001', 400, [
        [34.5, 34.5, 31, 31], [100, 34.5, 31, 31], [131, 34.5, 238, 31], [369, 34.5, 31, 31], [434.5, 34.5, 31, 31],
        [434.5, 100, 31, 31], [434.5, 131, 31, 138], [434.5, 269, 31, 31],
        [434.5, 334.5, 31, 31], [369, 334.5, 31, 31], [234.5, 334.5, 31, 31], [100, 334.5, 31, 31], [34.5, 334.5, 31, 31],
        [34.5, 269, 31, 31], [34.5, 184.5, 31, 31], [34.5, 100, 31, 31],
    ]])]
    #[TestWith(['auto-margins-002', 440, [
        [0, 0, 100, 100], [100, 0, 100, 100], [200, 0, 100, 100], [300, 0, 100, 100], [400, 0, 100, 100],
        [400, 100, 100, 80], [400, 180, 100, 80], [400, 260, 100, 80],
        [400, 340, 100, 100], [300, 340, 100, 100], [200, 340, 100, 100], [100, 340, 100, 100], [0, 340, 100, 100],
        [0, 260, 100, 80], [0, 180, 100, 80], [0, 100, 100, 80],
    ]])]
    #[TestWith(['auto-margins-003', 400, [
        [69, 69, 31, 31], [100, 69, 31, 31], [234.5, 69, 31, 31], [369, 69, 31, 31], [400, 69, 31, 31],
        [400, 100, 31, 31], [400, 184.5, 31, 31], [400, 269, 31, 31],
        [400, 300, 31, 31], [369, 300, 31, 31], [234.5, 300, 31, 31], [100, 300, 31, 31], [69, 300, 31, 31],
        [69, 269, 31, 31], [69, 184.5, 31, 31], [69, 100, 31, 31],
    ]])]
    #[TestWith(['overconstrained-001', 400, [
        [66, 66, 31, 31], [103, 66, 31, 31], [234.5, 66, 31, 31], [366, 66, 31, 31], [403, 66, 31, 31],
        [403, 103, 31, 31], [403, 184.5, 31, 31], [403, 266, 31, 31],
        [403, 303, 31, 31], [366, 303, 31, 31], [234.5, 303, 31, 31], [103, 303, 31, 31], [66, 303, 31, 31],
        [66, 266, 31, 31], [66, 184.5, 31, 31], [66, 103, 31, 31],
    ]])]
    public function testAllSixteenMarginBoxesMatchUpstreamPositions(string $case, int $height, array $expected): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-page/margin-boxes/'.$case.'-print';
        $html = file_get_contents($path.'.html');
        $reference = file_get_contents($path.'-ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        self::assertStringContainsString('size: 500px '.$height.'px', $reference);
        self::assertStringContainsString('grid-template-columns: 100px auto 100px', $reference);
        self::assertStringContainsString('grid-template-rows: 100px auto 100px', $reference);
        self::assertSame(16, substr_count($reference, '<div class="square'));
        $pdf = Pdf::html($html, font: Font::TimesRoman);
        self::assertEquals([new Paper(500, $height, 100,
            borderTopPx: 3, borderRightPx: 3, borderBottomPx: 3, borderLeftPx: 3)], $pdf->papers);

        $flow = Flow::read($html, new Paper(), Font::TimesRoman);
        $layers = (new MarginLayout(null))->layers($flow->paper, $flow->marginsFor('', 0)['boxes'], 1, 1);
        $boxes = iterator_to_array($layers);
        self::assertCount(16, $boxes);
        foreach ($expected as $i => [$x, $y, $w, $h]) {
            $items = [];
            if ($case === 'auto-margins-002') {
                $items[] = new Rectangle('008000', $x, $y, $w, $h);
            }
            $items[] = new Rectangle('000000', $x, $y, $w, 3);
            $items[] = new Rectangle('000000', $x, $y + $h - 3, $w, 3);
            $items[] = new Rectangle('000000', $x, $y + 3, 3, $h - 6);
            $items[] = new Rectangle('000000', $x + $w - 3, $y + 3, 3, $h - 6);
            self::assertEquals($items, $boxes[$i][1], $case.' #'.$i);
        }
    }

    #[TestWith([0, 0])]
    #[TestWith([1, 1])]
    #[TestWith([2, 1])]
    #[TestWith([90, 1])]
    public function testAutomaticInnerMarginsCannotBeNegative(int $outer, int $offset): void
    {
        self::assertSame([[40, $offset, 200, 39], [241 - $offset, 40, 39, 100],
            [40, 141 - $offset, 200, 39], [$offset, 40, 39, 100]],
            $this->bounds('@top-center {content:""; background:navy; height:39px; margin:'.$outer.'px 0 auto}'
                .'@right-top {content:""; background:navy; width:39px; margin-right:'.$outer.'px; margin-left:auto}'
                .'@bottom-center {content:""; background:navy; height:39px; margin:auto 0 '.$outer.'px}'
                .'@left-top {content:""; background:navy; width:39px; margin-left:'.$outer.'px; margin-right:auto}'));
    }

    #[TestWith(['height:21px; padding:3px; border:2px solid transparent', 9, 31])]
    #[TestWith(['height:31px; box-sizing:border-box; padding:3px; border:2px solid transparent', 9, 31])]
    #[TestWith(['min-height:31px', 9, 31])]
    #[TestWith(['height:80px; max-height:10px', 20, 10])]
    #[TestWith(['height:31px; margin-bottom:-2px', 11, 31])]
    public function testAutomaticMarginsUseTheFinalBorderBoxSize(string $css, int $offset, int $height): void
    {
        self::assertSame([[40, $offset, 200, $height]],
            $this->bounds('@top-center {content:""; background:navy; margin:20px 0 auto; '.$css.'}'));
    }

    #[TestWith(['@top-left {content:""; height:39px; margin:auto 0 2px}'])]
    #[TestWith(['@bottom-right {content:""; height:39px; margin:2px 0 auto}'])]
    #[TestWith(['@left-top {content:""; width:39px; margin-left:auto; margin-right:2px}'])]
    #[TestWith(['@right-bottom {content:""; width:39px; margin-right:auto; margin-left:2px}'])]
    public function testLayoutFailsWhenMarginBoxesExtendPastTheSheetEdge(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->bounds($css);
    }

    public function testTheMarginFacingThePageAreaWinsAtEachCorner(): void
    {
        $css = '';
        foreach (['top-left', 'top-right', 'bottom-left', 'bottom-right'] as $corner) {
            $css .= '@'.$corner.'-corner {content:""; width:50%; height:25%; background:navy; margin:3px 4px 5px 6px}';
        }
        self::assertSame([[16, 25, 20, 10], [246, 25, 20, 10], [246, 143, 20, 10], [16, 143, 20, 10]],
            $this->bounds($css));
    }

    public function testAutoMarginsCenterAcrossTheEdgeAndResolveToZeroAlongIt(): void
    {
        self::assertSame([[40, 9.5, 40, 21], [249.5, 120, 21, 20], [9.5, 80, 21, 20]],
            $this->bounds('@top-left {content:""; background:blue; width:20%; height:21px; margin:auto}'
                .'@right-bottom {content:""; background:red; width:21px; height:20%; margin:auto}'
                .'@left-middle {content:""; background:green; width:21px; height:20%; margin:auto}'));
    }

    public function testOneAutoMarginTakesAllTheSpaceOnItsSide(): void
    {
        self::assertSame([[40, 3, 200, 20], [240, 40, 15, 100], [40, 154, 200, 20], [17, 40, 20, 100]],
            $this->bounds('@top-left {content:""; background:blue; height:20px; margin:3px 0 auto}'
                .'@right-top {content:""; background:red; width:15px; margin-right:auto}'
                .'@bottom-center {content:""; background:red; height:20px; margin:auto 0 6px}'
                .'@left-bottom {content:""; background:blue; width:20px; margin-right:3px; margin-left:auto}'));
    }

    public function testFixedNeighborsLeaveTheCenterInTheMiddleOfTheWholeRow(): void
    {
        self::assertSame([[44, 0, 30, 40], [119.5, 0, 41, 40], [180, 0, 60, 40]],
            $this->bounds('@top-left {content:""; background:red; width:30px; margin-left:4px}'
                .'@top-center {content:""; background:navy; width:41px}'
                .'@top-right {content:""; background:blue; width:60px}'));
        self::assertSame([[40, 0, 30, 40], [190, 0, 50, 40]],
            $this->bounds('@top-left {content:""; background:red; width:30px}'
                .'@top-right {content:""; background:blue; width:50px}'));
    }

    #[TestWith([20, 50, 100])]
    #[TestWith([80, 80, 40])]
    public function testBothNeighborsLimitTheWidthOfAnAutomaticCenter(int $fixed, int $side, int $center): void
    {
        self::assertSame([[40, 0, $fixed, 40], [40 + $side, 0, $center, 40], [240 - $side, 0, $side, 40]],
            $this->bounds('@top-left {content:"X"; background:red; width:'.$fixed.'px}'
                .'@top-center {content:"XY"; background:navy}'
                .'@top-right {content:"X"; background:blue}'));
    }

    public function testAZeroContentSizeStillLeavesSpaceForPaddingAndBorders(): void
    {
        self::assertSame([[132, 31, 16, 9]],
            $this->bounds('@top-center {content:""; background:navy; width:0; height:0%; padding:3px 5px;'
                .'border:solid transparent; border-bottom:none}'));
    }

    public function testTheWinningFontAndPaperDetermineTheSizeOnEachPage(): void
    {
        $html = '<style>@page {size:280px 180px; margin:40px;'
            .'@top-left {content:"X"; background:navy; width:50%; height:1lh !important; font:20px/24px Courier}}'
            .'@page :left {size:300px 180px; @top-left {height:10px; line-height:30px}}'
            .'p + p {break-before:page}</style><p>One</p><p>Two</p>';
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        self::assertStringContainsString('30.00 105.00 75.00 18.00 re f', $pdf->output());
        self::assertStringContainsString('30.00 105.00 82.50 22.50 re f', $pdf->output());
    }

    public function testAutoOverridesADeclaredSizeWithoutChangingThePaper(): void
    {
        $html = '<style>@page {size:280px 180px; margin:40px; @top-left {content:"X"; %s}}</style>Body';
        self::assertSame(Pdf::html(sprintf($html, ''))->output(),
            Pdf::html(sprintf($html, 'width:1px; height:0; width:auto; height:AUTO'))->output());
    }

    public function testTheCounterMustFitEvenAfterItGainsADigit(): void
    {
        $html = '<style>@page {font:20px/24px Courier; @bottom-left {content:counter(page); width:1ch}}'
            .'@page :first {counter-set:page 9} p + p {break-before:page}</style><p>One</p>';
        self::assertCount(1, Pdf::html($html)->papers);
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html.'<p>Two</p>');
    }

    #[TestWith(['@top-left {content:"X"; width:11px}'])]
    #[TestWith(['@left-top {content:"X"; height:23px}'])]
    #[TestWith(['@top-right-corner {content:""; width:39px; padding-right:2px}'])]
    #[TestWith(['@bottom-left {content:""; height:40px; margin-top:1px}'])]
    #[TestWith(['@top-center {content:""; height:101px; margin:auto}'])]
    #[TestWith(['@top-left {content:""; width:100px; padding:1px} @top-right {content:""; width:99px}'])]
    #[TestWith(['@right-top {content:""; height:45px} @right-middle {content:""; height:11px}'])]
    #[TestWith(['@top-center {content:""; width:0.2%}'])]
    #[TestWith(['@bottom-left {content:""; height:1%}'])]
    public function testContentAndBoxesMustFitInWholePixels(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->bounds($css);
    }

    #[TestWith(['width:1vw'])]
    #[TestWith(['height:fit-content'])]
    #[TestWith(['width:10px auto'])]
    #[TestWith(['height:-1%'])]
    #[TestWith(['width:1'])]
    public function testInvalidDimensionsFailInInactiveRules(string $declaration): void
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
