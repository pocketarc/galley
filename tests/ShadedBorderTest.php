<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Layout\BorderSide;
use PocketArc\Galley\Layout\Clip;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Pdf;

final class ShadedBorderTest extends PaginationTestCase
{
    public function testShadedBordersMatchSolidBordersInTwoColors(): void
    {
        $base = __DIR__.'/../proof/fixtures/shaded-borders-';
        $html = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $pdf = Pdf::html($html);
        self::assertCount(1, $pdf->papers);
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
    }

    #[TestWith(['groove', '606060', 'a0a0a0'])]
    #[TestWith(['ridge', 'a0a0a0', '606060'])]
    public function testRidgesAndGroovesReverseTheShadingOnTheInnerBand(string $style, string $top, string $bottom): void
    {
        $shapes = iterator_to_array(BorderSide::shapes(
            array_fill(0, 4, '808080'), [5, 5, 5, 5], 0, 0, 60, 40, array_fill(0, 4, $style),
        ));
        self::assertCount(8, $shapes);
        self::assertEquals(new Rectangle($top, 0, 0, 60, 2.5), $shapes[0]);
        self::assertEquals(new Rectangle($bottom, 0, 37.5, 60, 2.5), $shapes[1]);
        self::assertEquals(new Rectangle($bottom, 2.5, 2.5, 55, 2.5), $shapes[4]);
        self::assertEquals(new Rectangle($top, 2.5, 35, 55, 2.5), $shapes[5]);
    }

    public function testTheBandsMeetUnequalSidesAlongTheSameDiagonal(): void
    {
        [$side, $outer, $inner] = iterator_to_array(BorderSide::shapes(
            array_fill(0, 4, '808080'), [5, 8, 0, 0], 0, 0, 60, 40, ['groove', 'solid', 'none', 'none'],
        ));
        self::assertEquals([[60, 0], [52, 5], [52, 40], [60, 40]], $side->corners);
        self::assertEquals([[0, 0], [0, 2.5], [56, 2.5], [60, 0]], $outer->corners);
        self::assertEquals([[0, 2.5], [0, 5], [52, 5], [56, 2.5]], $inner->corners);
        self::assertSame('808080', $side->bounds->color);
        self::assertSame('606060', $outer->bounds->color);
        self::assertSame('a0a0a0', $inner->bounds->color);
    }

    #[TestWith(['000000', '000000', '404040'])]
    #[TestWith(['ffffff', 'bfbfbf', 'ffffff'])]
    public function testBlackAndWhiteBordersKeepTwoDistinctShades(string $color, string $dark, string $light): void
    {
        foreach (['inset' => [$dark, $light], 'outset' => [$light, $dark]] as $style => [$top, $bottom]) {
            $shapes = iterator_to_array(BorderSide::shapes(
                array_fill(0, 4, $color), [4, 4, 4, 4], 0, 0, 60, 40, array_fill(0, 4, $style),
            ));
            self::assertSame([$top, $bottom, $top, $bottom],
                array_map(static fn ($shape) => ($shape->bounds ?? $shape)->color, $shapes));
        }
    }

    public function testShadedOutlinesFollowTheOffsetWithoutMovingText(): void
    {
        $page = '@page {size:100px 60px; margin:10px}';
        $style = 'p {outline:5px groove navy; outline-offset:-2px}';
        $body = '<p>A</p>';
        self::assertSame($this->lines($this->pages($body, '', $page)), $this->lines($this->pages($body, $style, $page)));
        $output = Pdf::html('<style>'.$page.$style.'</style>'.$body)->output();
        self::assertStringContainsString("0.000000 0.000000 0.376471 rg\n5.25 37.875000 64.50 1.875000 re f", $output);
        self::assertStringContainsString("0.250980 0.250980 0.627451 rg\n7.125000 36.00 60.75 1.875000 re f", $output);
    }

    public function testPagesAndMarginBoxesUseTheirOwnTextColors(): void
    {
        $html = '<style>@page {size:160px 160px; margin:36px; color:navy; border-top:4px inset;'
            .' @top-center {content:"A"; color:maroon; border-bottom:4px inset}}</style>B';
        $pdf = Pdf::html($html);
        self::assertSame([88, 84], [$pdf->paper->printableWidthPx, $pdf->paper->printableHeightPx]);
        $output = $pdf->output();
        self::assertStringContainsString("0.000000 0.000000 0.376471 rg\n27.00 90.00 66.00 3.00 re f", $output);
        self::assertStringContainsString("0.627451 0.250980 0.250980 rg\n27.00 93.00 66.00 3.00 re f", $output);
    }

    #[TestWith(['inset'])]
    #[TestWith(['outset'])]
    #[TestWith(['ridge'])]
    #[TestWith(['groove'])]
    public function testTransparentShadedBordersKeepTheirWidth(string $style): void
    {
        foreach (['@page', 'body', 'p'] as $name) {
            $html = '<style>'.$name.' {border:5px '.$style.' transparent; background:yellow}</style><p>A</p>';
            self::assertSame(Pdf::html(str_replace($style, 'solid', $html))->output(), Pdf::html($html)->output());
        }
    }

    #[TestWith(['inset', '606060', 'a0a0a0'])]
    #[TestWith(['outset', 'a0a0a0', '606060'])]
    #[TestWith(['groove', '606060', 'a0a0a0'])]
    #[TestWith(['ridge', 'a0a0a0', '606060'])]
    public function testTheSideColorsContinueAcrossPageBreaks(string $style, string $left, string $right): void
    {
        $page = '@page {size:60px 26px; margin:0}';
        $pages = $this->pages('<p>ABCDEFGHIJ</p>', 'p {border:6px '.$style.' gray}', $page);
        self::assertSame([[['ABCDE', 6, 20]], [['FGHIJ', 6, 14]]], $this->lines($pages));
        foreach ($pages as $items) {
            $bands = array_map(static fn ($item) => ($item->bounds ?? $item)->color, $items);
            self::assertSame([$left, $right], array_slice($bands, 1, 2));
            if ($style === 'ridge' || $style === 'groove') {
                self::assertSame([$right, $left], array_slice($bands, 4, 2));
            }
        }
    }

    public function testClippingLeavesTheShadingInPlace(): void
    {
        [$outer, $inner] = iterator_to_array(BorderSide::shapes(
            array_fill(0, 4, '000080'), [0, 0, 0, 6], 0, 0, 60, 40, ['none', 'none', 'none', 'ridge'],
        ));
        $clip = new Clip(2, 10, 4, 25);
        self::assertEquals(new Rectangle('4040a0', 2, 10, 1, 15), $outer->clipped($clip));
        self::assertEquals(new Rectangle('000060', 3, 10, 1, 15), $inner->clipped($clip));
    }

    public function testMixedStylesKeepTheirOwnSides(): void
    {
        $shapes = iterator_to_array(BorderSide::shapes(
            array_fill(0, 4, '808080'), [4, 6, 3, 8], 0, 0, 60, 40, ['dashed', 'outset', 'double', 'ridge'],
        ));
        self::assertSame('dashed', $shapes[0]->pattern->style);
        self::assertEquals(new Rectangle('606060', 54, 0, 6, 40), $shapes[1]->bounds);
        self::assertEquals(new Rectangle('a0a0a0', 0, 0, 4, 40), $shapes[2]->bounds);
        self::assertEquals(new Rectangle('606060', 4, 2, 4, 36.5), $shapes[3]->bounds);
        $stripes = array_filter($shapes, static fn ($shape) => $shape->bounds->color === '808080' && $shape->pattern === null);
        self::assertEquals([39, 37], array_values(array_map(static fn ($shape) => $shape->bounds->topPx, $stripes)));
    }
}
