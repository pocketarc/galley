<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\MarginDimension;
use PocketArc\Galley\Layout\MarginLayout;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLine;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class MarginBoxDimensionTest extends PaginationTestCase
{
    public function testEqualHeightLimitsFixTheSpaceLeftForAnUnfinishedLabel(): void
    {
        $heights = [
            'left-top' => new MarginDimension(null, 24000, 0, 0, 0, 31, 31),
            'left-bottom' => new MarginDimension(null, null, 0, 0, 0),
        ];
        self::assertSame([
            'left-top' => [40, 31, 31, 1],
            'left-bottom' => [71, 69, 69, 1],
        ], MarginDimension::along($heights, ['left-top', 'left-middle', 'left-bottom'], 40, 100, ''));
    }

    public function testTheCenteredTitleAndPageNumberKeepTheirSizesOnBothSheets(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/margin-box-dimensions-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(['Document', 'P', 'P'], $this->structure($bytes, [1, 1]));
        preg_match_all('/^stream\n(.*?)endstream/ms', $bytes, $streams);
        self::assertCount(2, $streams[1]);
        foreach (['North', 'South'] as $i => $body) {
            $stream = $streams[1][$i];
            $page = 'P'.($i + 1);
            preg_match_all('/<([0-9a-f]*)>\s+Tj\b/i', $stream, $text);
            self::assertSame([$body, 'Code', $page], array_map(hex2bin(...), $text[1]));
            self::assertSame(2, substr_count($stream, '/Artifact << /Type /Pagination >> BDC'));
            self::assertSame(6, substr_count($stream, '/Artifact BMC'));
            self::assertSame(6, substr_count($stream, ' re f'));
            self::assertStringContainsString('45.00 90.75 90.00 21.00 re f', $stream);
            self::assertStringContainsString('130.50 15.00 27.00 18.00 re f', $stream);
            self::assertStringContainsString('72.00 96.75 Tm <436f6465> Tj', $stream);
            self::assertStringContainsString('15.00 69.00 Tm <'.bin2hex($body).'> Tj', $stream);
            self::assertStringContainsString('139.50 19.50 Tm <'.bin2hex($page).'> Tj', $stream);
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
        $boxes = $flow->marginsFor('', 0)['boxes'];
        $items = iterator_to_array((new MarginLayout(null))->items($flow->paper, $boxes, ['page' => 1, 'pages' => 1]));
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
    #[TestWith(['@left-top {content:""; width:39px; margin-left:2px; margin-right:auto}'])]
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
        $boxes = $flow->marginsFor('', 0)['boxes'];
        $items = (new MarginLayout(null))->items($flow->paper, $boxes, ['page' => 1, 'pages' => 1]);
        $bounds = [];
        foreach ($items as $item) {
            if ($item instanceof Rectangle) {
                $bounds[] = [$item->leftPx, $item->topPx, $item->widthPx, $item->heightPx];
            }
        }

        return $bounds;
    }
}
