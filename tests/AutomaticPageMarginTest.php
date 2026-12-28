<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class AutomaticPageMarginTest extends TestCase
{
    #[TestWith(['css-box', 'margin', 8])]
    #[TestWith(['css-logical', 'margin-block-inline', 12])]
    public function testUpstreamComputedMarginsOnSquareSheets(string $module, string $name, int $count): void
    {
        $path = __DIR__.'/../proof/wpt/css/'.$module.'/parsing/'.$name.'-computed.html';
        $html = file_get_contents($path);
        self::assertIsString($html);
        self::assertStringContainsString('width: 200px', $html);
        self::assertStringContainsString('font-size: 40px', $html);
        preg_match_all('/test_computed_value\(["\']([^"\']+)["\'], ["\']([^"\']+)["\'](?:, ["\']([^"\']+)["\'])?\);/',
            $html, $cases, PREG_SET_ORDER);
        self::assertCount($count, $cases);
        foreach ($cases as $case) {
            [, $property, $value] = $case;
            $css = $property.':'.$value;
            $paper = Pdf::html('<style>@page {size:200px; margin:0; font-size:40px; '.$css.'}</style>A')->paper;
            $px = explode(' ', $case[3] ?? $value);
            $expected = match ($property) {
                'margin' => count($px) === 1 ? array_fill(0, 4, $px[0]) : $px,
                'margin-block' => [$px[0], '0px', $px[1] ?? $px[0], '0px'],
                'margin-inline' => ['0px', $px[1] ?? $px[0], '0px', $px[0]],
                'margin-top', 'margin-block-start' => [$px[0], '0px', '0px', '0px'],
                'margin-right', 'margin-inline-end' => ['0px', $px[0], '0px', '0px'],
                'margin-bottom', 'margin-block-end' => ['0px', '0px', $px[0], '0px'],
                'margin-left', 'margin-inline-start' => ['0px', '0px', '0px', $px[0]],
                default => self::fail($css),
            };
            self::assertSame($expected, [
                $paper->marginTopPx.'px', $paper->marginRightPx.'px', $paper->marginBottomPx.'px', $paper->marginLeftPx.'px',
            ], $css);
            self::assertSame(200, $paper->marginLeftPx + $paper->printableWidthPx + $paper->marginRightPx, $css);
            self::assertSame(200, $paper->marginTopPx + $paper->printableHeightPx + $paper->marginBottomPx, $css);
        }
    }

    #[TestWith(['auto', [
        [64, 32, 192, 48], [64, 0, 192, 48], [64, 64, 192, 48],
        [0, 0, 192, 48], [128, 0, 192, 48], [128, 64, 192, 48],
    ]])]
    #[TestWith(['auto-and-non-zero', [
        [33, 33, 254, 46], [33, 3, 254, 76], [33, 33, 254, 76],
        [3, 3, 284, 76], [33, 3, 284, 76], [33, 33, 284, 76],
    ]])]
    public function testAutomaticPageMarginsPositionThePrintableArea(string $name, array $areas): void
    {
        $path = __DIR__.'/../proof/wpt/with-local-references/page-margins/page-margin-'.$name.'-print.html';
        $html = file_get_contents($path);
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertSame($areas, array_map(static fn (Paper $sheet) => [
            $sheet->printableLeftPx, $sheet->printableTopPx, $sheet->printableWidthPx, $sheet->printableHeightPx,
        ], $pdf->papers));
    }

    public function testThePageFontChangesTheSpaceLeftForAutomaticMargins(): void
    {
        $html = '<style>@page {size:300px 180px; width:160px; margin:0 calc(.5em + 10px) 0 auto}'
            .'@page :first {font-size:32px} @page :left {margin-inline-end:calc(10% - .5em)}</style>X';
        $flow = Flow::read($html, new Paper());
        foreach ([[114, 26], [118, 22], [122, 18]] as $index => $expected) {
            $paper = $flow->paperFor('', $index);
            self::assertSame($expected, [$paper->marginLeftPx, $paper->marginRightPx]);
        }
    }

    #[TestWith(['margin:auto min(10%, 2em) max(25%, 1lh) auto; width:200px; height:120px',
        [30, 32, 50, 168], [200, 120]])]
    #[TestWith(['margin:clamp(16px, 10%, 36px); padding:0 min(5%, 1em)', [20, 36, 20, 36], [296, 160]])]
    #[TestWith(['margin:auto calc(10% + 8px) calc(25% - 10px) auto; width:200px; height:120px',
        [40, 48, 40, 152], [200, 120]])]
    #[TestWith(['margin-block:calc(5% + 10px); margin-inline:auto calc(1em / 2); max-inline-size:60%',
        [20, 8, 20, 152], [240, 160]])]
    #[TestWith(['margin:20px auto; width:calc(50% + 4px); box-sizing:border-box; padding-inline:10px',
        [20, 98, 20, 98], [184, 160]])]
    #[TestWith(['margin:auto', [0, 0, 0, 0], [400, 200]])]
    #[TestWith(['margin:auto; width:240px; height:120px', [40, 80, 40, 80], [240, 120]])]
    #[TestWith(['margin:10% auto; width:50%', [20, 100, 20, 100], [200, 160]])]
    #[TestWith(['margin:auto 10% 20px; height:100px', [80, 40, 20, 40], [320, 100]])]
    #[TestWith(['margin:auto 10px 30px auto; width:200px; height:120px', [50, 10, 30, 190], [200, 120]])]
    #[TestWith(['margin:auto; max-inline-size:75%; max-block-size:50%', [50, 50, 50, 50], [300, 100]])]
    #[TestWith(['margin:auto; max-width:180px; min-width:240px', [0, 80, 0, 80], [240, 200]])]
    #[TestWith(['margin-block:AUTO; margin-inline:auto 5%; inline-size:70%', [0, 20, 0, 100], [280, 200]])]
    #[TestWith(['margin-left:auto !important; margin:10px; width:100px', [10, 10, 10, 290], [100, 180]])]
    #[TestWith(['margin:auto; width:200px; padding:5%; border:2px solid', [0, 78, 0, 78], [200, 176]])]
    #[TestWith(['margin:auto; width:200px; padding:5%; border:2px solid; box-sizing:border-box',
        [0, 100, 0, 100], [156, 176]])]
    #[TestWith(['margin:auto; width:60%; height:6em; font-size:20px', [40, 80, 40, 80], [240, 120]])]
    #[TestWith(['margin:auto 1px 0 auto; width:200px; height:99px', [101, 1, 0, 199], [200, 99]])]
    public function testOnlyUnusedSpaceGoesToAutomaticMargins(string $rule, array $margins, array $content): void
    {
        $paper = Pdf::html('<style>@page {size:400px 200px;'.$rule.'}</style>X')->paper;
        self::assertSame([400, 200], [$paper->widthPx, $paper->heightPx]);
        self::assertSame($margins, [$paper->marginTopPx, $paper->marginRightPx, $paper->marginBottomPx, $paper->marginLeftPx]);
        self::assertSame($content, [$paper->printableWidthPx, $paper->printableHeightPx]);
    }

    public function testOnlyOmittedMarginsKeepTheirPhpDefaults(): void
    {
        $defaults = new Paper(400, 200, 0, 12, 14, 16, 18);
        $paper = Pdf::html('<style>@page {width:200px; height:120px; margin-top:auto; margin-left:auto}</style>X',
            $defaults)->paper;
        self::assertEquals(new Paper(400, 200, 0, 64, 14, 16, 186), $paper);
        self::assertSame([12, 18], [$defaults->marginTopPx, $defaults->marginLeftPx]);
    }

    public function testTheSheetCanGrowWhenTheContentAndFixedMarginsExceedTheStartingSize(): void
    {
        $html = '<style>@page {size:200px 100px; margin:auto 20px auto auto; width:211px; min-height:101px}</style>X';
        self::assertEquals(new Paper(231, 101, 0, marginRightPx: 20), Pdf::html($html)->paper);
    }

    public function testAnAutomaticMarginDoesNotChangeTheOtherAxisOrThePageNameCache(): void
    {
        $html = '<style>@page {size:300px 180px; width:160px; height:80px; margin:20px}'
            .'@page :first {margin:auto} @page :left {margin-right:auto} @page Note {margin-block:auto}</style>X';
        $flow = Flow::read($html, new Paper());
        self::assertEquals(new Paper(300, 180, 0, 50, 70, 50, 70), $flow->paper);
        self::assertEquals(new Paper(300, 120, 20, marginRightPx: 120), $flow->paperFor('', 1));
        self::assertEquals(new Paper(200, 120, 20), $flow->paperFor('', 2));
        self::assertEquals(new Paper(300, 180, 0, 50, 120, 50, 20), $flow->paperFor('Note', 1));
        self::assertEquals(new Paper(200, 180, 0, 50, 20, 50, 20), $flow->paperFor('Note', 2));
    }

    public function testTheHeaderBodyAndFooterMoveWithTheFrame(): void
    {
        $path = __DIR__.'/../proof/fixtures/automatic-page-margins-';
        $html = file_get_contents($path.'print.html');
        $ref = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($ref);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        self::assertSame(Pdf::html($ref)->output(), $pdf->output());
        preg_match_all('/^stream\n(.*?)endstream/ms', $pdf->output(), $streams);
        foreach ([
            ['North', 70, 58, '45.00 127.50', '52.50 93.00', '162.00 13.50'],
            ['South', 106, 42, '72.00 133.50', '79.50 105.00', '189.00 19.50'],
        ] as $i => [$text, $x, $y, $header, $body, $footer]) {
            $paper = $pdf->papers[$i];
            self::assertSame([$x, $y, 160, 84], [$paper->printableLeftPx, $paper->printableTopPx,
                $paper->printableWidthPx, $paper->printableHeightPx]);
            $stream = $streams[1][$i];
            self::assertStringContainsString($header.' Tm <'.bin2hex('Orders').'> Tj', $stream);
            self::assertStringContainsString($body.' Tm <'.bin2hex($text).'> Tj', $stream);
            self::assertStringContainsString($footer.' Tm <'.bin2hex('P'.($i + 1)).'> Tj', $stream);
        }
    }

    #[TestWith(['width:201px', [0, 99, 0, 100], [201, 200]])]
    #[TestWith(['max-block-size:99px', [51, 0, 50, 0], [400, 99]])]
    #[TestWith(['width:399px;height:199px', [1, 0, 0, 1], [399, 199]])]
    public function testGalleyCentersThePageBoxOnTheSecondSheetWithOnePixelLeftOver(
        string $rule, array $margins, array $content,
    ): void {
        $html = '<style>@page {size:400px 200px; margin:auto} @page :left {'.$rule.'}</style>A';
        $sheets = Pdf::html($html.'<p style="break-before:page">B</p>')->papers;
        self::assertCount(2, $sheets);
        self::assertEquals(new Paper(400, 200, 0), $sheets[0]);
        self::assertEquals(new Paper(400, 200, 0, ...$margins), $sheets[1]);
        self::assertSame($content, [$sheets[1]->printableWidthPx, $sheets[1]->printableHeightPx]);
    }

    public function testGalleyPreservesTheA4SheetSizeWhenCenteringOnBothAxes(): void
    {
        $pdf = Pdf::html('<style>@page{size:A4;width:501px;height:800px;margin:auto}</style>A');
        $paper = $pdf->paper;
        self::assertSame([162, 146, 161, 147],
            [$paper->marginTopPx, $paper->marginRightPx, $paper->marginBottomPx, $paper->marginLeftPx]);
        self::assertSame([501, 800], [$paper->printableWidthPx, $paper->printableHeightPx]);
        self::assertStringContainsString('/MediaBox [0 0 595.275591 841.889764]', $pdf->output());
    }

    public function testLabelAndContentPositionsMatchWithAutoAndExplicitMargins(): void
    {
        $html = '<style>@page{size:400px 200px;width:201px;height:99px;margin:auto;border:2px solid navy;padding:5px;'
            .'@top-left{content:"Header"}@bottom-right{content:"Footer"}}body{background:yellow}</style>A';
        $fixed = str_replace('margin:auto', 'margin:44px 92px 43px 93px', $html);
        self::assertSame(Pdf::html($fixed)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['content-box', [48, 96, 47, 97], [202, 100]])]
    #[TestWith(['border-box', [50, 99, 50, 99], [197, 95]])]
    public function testGalleySplitsTheSpaceLeftAfterBordersAndPaddingBetweenAutoPageMargins(
        string $sizing, array $margins, array $content,
    ): void {
        $css = '@page{size:400px 200px;width:202px;height:100px;margin:auto;box-sizing:'.$sizing
            .';padding:1px 1px 0 0;border:2px solid}';
        $paper = Pdf::html('<style>'.$css.'</style>A')->paper;
        self::assertSame($margins, [$paper->marginTopPx, $paper->marginRightPx, $paper->marginBottomPx, $paper->marginLeftPx]);
        self::assertSame($content, [$paper->printableWidthPx, $paper->printableHeightPx]);
    }

    public function testAutomaticMarginsMustStillLeaveEnoughSpaceForALabel(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@page {size:200px 120px; margin:auto; height:100px; @top-left {content:"Title"}}'
            .'</style>X');
    }
}
