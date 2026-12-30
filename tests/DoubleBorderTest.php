<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\BorderSide;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class DoubleBorderTest extends PaginationTestCase
{
    public function testPageAndBlockBordersLeaveTheirGapsOpenToTheBackground(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/double-borders-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([[['Border', 24, 38], ['Padding', 24, 82]]], $this->lines($pages));
        self::assertContainsEquals(new Rectangle('ffff00', 12, 12, 120, 44), $pages[0]);
        self::assertContainsEquals(new Rectangle('ffff00', 18, 62, 108, 32), $pages[0]);
        $pdf = Pdf::html($html);
        self::assertCount(1, $pdf->papers);
        self::assertSame([120, 88], [$pdf->paper->printableWidthPx, $pdf->paper->printableHeightPx]);
        self::assertSame(8, substr_count($pdf->output(), '0.000000 0.000000 0.501961 rg'));
        self::assertSame(16, substr_count($pdf->output(), '0.000000 0.501961 0.000000 rg'));
    }

    public function testStripesOnBothSidesContinueAcrossAPageBreak(): void
    {
        $rule = '@page {size:60px 26px; margin:0}';
        $body = '<p>ABCDEFGHIJ</p>';
        $pages = $this->pages($body, 'p {border:6px double navy}', $rule);
        self::assertSame([[['ABCDE', 6, 20]], [['FGHIJ', 6, 14]]], $this->lines($pages));
        self::assertSame($this->lines($pages), $this->lines($this->pages($body, 'p {border:6px solid navy}', $rule)));
        foreach ($pages as $index => $items) {
            self::assertCount(7, $items);
            $first = $index === 0;
            self::assertContainsEquals(new Rectangle('000080', 0, $first ? 0 : 24, 60, 2), $items);
            self::assertContainsEquals(new Rectangle('000080', 4, $first ? 4 : 20, 52, 2), $items);
            foreach ([0, 58] as $x) {
                self::assertContainsEquals(new Rectangle('000080', $x, $first ? 2 : 0, 2, 24), $items);
            }
            foreach ([4, 54] as $x) {
                self::assertContainsEquals(new Rectangle('000080', $x, $first ? 6 : 0, 2, 20), $items);
            }
        }
    }

    #[TestWith(['top', 'bottom'])]
    #[TestWith(['right', 'left'])]
    #[TestWith(['bottom', 'top'])]
    #[TestWith(['left', 'right'])]
    public function testSolidSideOppositeADoubleBorderIsPaintedOnce(string $double, string $solid): void
    {
        foreach (['@page', 'body', 'p'] as $target) {
            $html = '<style>@page {size:72px 48px; margin:0} '.$target
                .' {border-'.$double.':6px double blue; border-'.$solid.':6px solid green}</style><p>A</p>';
            $output = Pdf::html($html)->output();
            self::assertSame(3, substr_count($output, ' re f'), $target);
            self::assertSame(1, substr_count($output, '0.000000 0.501961 0.000000 rg'), $target);
            self::assertSame(2, substr_count($output, '0.000000 0.000000 1.000000 rg'), $target);
        }
    }

    public function testStripePassesStopAtTheInnerEdgeOfTheOppositeSolidBorder(): void
    {
        $shapes = iterator_to_array(BorderSide::shapes(
            ['0000ff', '008000', 'ff0000', '000080'], [6, 9, 0, 15], 0, 0, 72, 36,
            ['solid', 'double', 'none', 'solid'],
        ));
        self::assertCount(6, $shapes);
        self::assertSame([[0, 0], [15, 6], [15, 36], [0, 36]], $shapes[1]->corners);
        self::assertEquals(new Rectangle('0000ff', 15, 0, 57, 2), $shapes[2]);
        self::assertEquals(new Rectangle('0000ff', 15, 4, 51, 2), $shapes[4]);
    }

    #[TestWith(['border-box', '19.50'])]
    #[TestWith(['padding-box', '15.00'])]
    #[TestWith(['content-box', '15.00'])]
    public function testClippingChangesTheGapBackgroundOnlyOnContentBlocks(string $clip, string $height): void
    {
        $css = ' {border-top:6px double blue; background:yellow '.$clip.'}';
        $page = '<style>@page {size:72px 48px; margin:0} ';
        $body = Pdf::html($page.'body'.$css.'</style><p>A</p>')->output();
        $block = Pdf::html($page.'p'.$css.'</style><p>A</p>')->output();
        self::assertStringContainsString("1.000000 1.000000 0.000000 rg\n0.00 0.00 54.00 36.00 re f", $body);
        self::assertStringContainsString("1.000000 1.000000 0.000000 rg\n0.00 16.50 54.00 {$height} re f", $block);
    }

    public function testUnequalAdjacentSidesMeetAlongOneDiagonal(): void
    {
        $css = 'div {border-inline-end:6px solid green; border-block-end:12px DOUBLE blue}';
        [[$right, $outer, $outerJoin, $inner, $innerJoin, $text]] = $this->pages('<div>X</div>', $css, '@page {size:60px 40px; margin:0}');
        self::assertSame(14, $text->baselinePx);
        self::assertInstanceOf(BorderSide::class, $right);
        self::assertSame([[60, 0], [54, 0], [54, 20], [60, 32]], $right->corners);
        self::assertSame('008000', $right->bounds->color);
        self::assertEquals(new Rectangle('0000ff', 0, 28, 60, 4), $outer);
        self::assertEquals(new Rectangle('0000ff', 0, 20, 56, 4), $inner);
        self::assertSame([[60, 0], [58, 0], [58, 28], [60, 32]], $outerJoin->corners);
        self::assertSame([[56, 0], [54, 0], [54, 20], [56, 24]], $innerJoin->corners);
    }

    public function testMatchingColorsMeetWithoutClippingTheEndsOfBothStripes(): void
    {
        $shapes = iterator_to_array(BorderSide::shapes(
            array_fill(0, 4, 'ff0000'), [12, 0, 0, 12], 0, 0, 60, 40, ['solid', 'none', 'none', 'double'],
        ));
        self::assertCount(5, $shapes);
        self::assertSame([[0, 0], [12, 12], [60, 12], [60, 0]], $shapes[0]->corners);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 60, 4), $shapes[1]);
        self::assertEquals(new Rectangle('ff0000', 0, 4, 4, 36), $shapes[2]);
        self::assertEquals(new Rectangle('ff0000', 8, 8, 52, 4), $shapes[3]);
        self::assertEquals(new Rectangle('ff0000', 8, 12, 4, 28), $shapes[4]);
    }

    #[TestWith([1, '0.25', '20.25'])]
    #[TestWith([2, '0.50', '19.50'])]
    #[TestWith([5, '1.25', '17.25'])]
    public function testNarrowStripesUseExactFractionsOfAPoint(int $width, string $stripe, string $bottom): void
    {
        $pdf = Pdf::html('<style>@page {size:60px 28px; margin:0; border-top:'.$width.'px double}</style>');
        self::assertSame(28 - $width, $pdf->paper->printableHeightPx);
        self::assertSame(2, substr_count($pdf->output(), "45.00 {$stripe} re f"));
        self::assertStringContainsString("0.00 {$bottom} 45.00 {$stripe} re f", $pdf->output());
    }

    public function testPageStyleChangesWithoutChangingPaperDimensions(): void
    {
        $paper = new Paper(120, 60, 4, borderLeftPx: 6);
        $html = '<style>@page :first {border-left-style:double} @page :left {border-left-color:transparent}</style>'
            .'<p>A</p><p style="break-before:page">B</p><p style="break-before:page">C</p>';
        $pdf = Pdf::html($html, $paper);
        self::assertEquals([$paper, $paper, $paper], $pdf->papers);
        self::assertSame(3, preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $streams));
        self::assertSame([2, 0, 1], array_map(static fn (string $s) => substr_count($s, ' re f'), $streams[1]));
    }

    public function testTransparentDoubleBordersReserveSpaceWithoutPaintingEitherLine(): void
    {
        foreach (['@page', 'body', 'p'] as $target) {
            $html = '<style>'.$target.' {border:6px double transparent} p {background:yellow}</style><p>A</p>';
            self::assertSame(Pdf::html(str_replace('double', 'solid', $html))->output(), Pdf::html($html)->output());
        }
    }
}
