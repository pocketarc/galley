<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class AutomaticPageMarginTest extends PaginationTestCase
{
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
        $bytes = $pdf->output();
        self::assertSame(Pdf::html($ref)->output(), $bytes);
        self::assertSame(['Document', 'P', 'P'], $this->structure($bytes, [1, 1]));
        self::assertSame(2, preg_match_all('/^stream\n(.*?)endstream/ms', $bytes, $streams));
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

    #[TestWith(['width:201px'])]
    #[TestWith(['max-block-size:99px'])]
    public function testEqualMarginsMustUseWholePixelsOnTheSheetThatNeedsThem(string $rule): void
    {
        $html = '<style>@page {size:400px 200px; margin:auto} @page :left {'.$rule.'}</style>X';
        self::assertCount(1, Pdf::html($html)->papers);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('two automatic page margins');
        Pdf::html($html.'<p style="break-before:page">Y</p>');
    }

    public function testAutomaticMarginsMustStillLeaveEnoughSpaceForALabel(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@page {size:200px 120px; margin:auto; height:100px; @top-left {content:"Title"}}'
            .'</style>X');
    }
}
