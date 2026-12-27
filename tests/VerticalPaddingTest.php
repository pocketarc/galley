<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class VerticalPaddingTest extends TestCase
{
    private static function pages(string $html, ?Paper $paper = null): array
    {
        return iterator_to_array(TextLayout::pages(Flow::read($html, $paper ?? new Paper())));
    }

    public function testPaddingAppearsOnlyAtTheEndsOfASplitParagraph(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/vertical-padding-print.html');
        self::assertIsString($html);
        $pages = self::pages($html);
        self::assertCount(2, $pages);
        self::assertSame(['Order 17', 'Two books'], array_column($pages[0], 'text'));
        self::assertSame(['Paid'], array_column($pages[1], 'text'));
        self::assertSame([31, 51], array_column($pages[0], 'baselinePx'));
        self::assertSame([24], array_column($pages[1], 'baselinePx'));
        self::assertContainsEquals(new Rectangle('ffff00', 10, 10, 220, 47), $pages[0]);
        self::assertContainsEquals(new Rectangle('ffff00', 10, 10, 220, 31), $pages[1]);
        self::assertContainsEquals(new Rectangle('000080', 10, 41, 220, 16), $pages[1]);
        self::assertSame(1, substr_count(Pdf::html($html)->output(), '/S /P '));
    }

    #[TestWith(['padding:5px', 5, 5])]
    #[TestWith(['padding:6pt 10%', 8, 8])]
    #[TestWith(['padding:0.5em 0 1rem', 8, 16])]
    #[TestWith(['padding:5vh 0 10vw 0', 5, 20])]
    #[TestWith(['padding-top:7px; padding-bottom:0%', 7, 0])]
    #[TestWith(['padding-bottom:9px; padding-top:0.0%', 0, 9])]
    public function testTopAndBottomApplyEvenWithoutPaint(string $css, int $top, int $bottom): void
    {
        $pages = self::pages('<p style="'.$css.'">A</p>B', new Paper(200, 100, 0));
        self::assertCount(1, $pages);
        self::assertSame([14 + $top, 34 + $top + $bottom], array_column($pages[0], 'baselinePx'));
    }

    public function testNestedPaddingCascadesSeparatelyOnBodyAndChildBlocks(): void
    {
        $html = '<style>body {padding:3px 0 2px} div {padding-top:4px !important; padding:6px 0}'
            .'p {padding:2px} </style><div style="padding-top:1px"><p style="padding-bottom:5px">A</p>B</div>C';
        $pages = self::pages($html, new Paper(120, 82, 0));
        self::assertCount(1, $pages);
        self::assertSame([23, 48, 74], array_column($pages[0], 'baselinePx'));
        self::assertSame([2, 0, 0], array_column($pages[0], 'leftPx'));
    }

    #[TestWith(['height:20px'])]
    #[TestWith(['min-height:20px'])]
    #[TestWith(['box-sizing:border-box; height:36px'])]
    #[TestWith(['box-sizing:border-box; min-height:36px'])]
    #[TestWith(['box-sizing:border-box; height:10px; min-height:36px'])]
    public function testSizingAccountsForPaddingAndBothBorders(string $height): void
    {
        $html = '<p style="border:2px solid navy; padding:5px 0 7px; background:yellow; '.$height.'">A</p>B';
        $pages = self::pages($html, new Paper(100, 56, 0));
        self::assertCount(1, $pages);
        self::assertSame([21, 50], array_column($pages[0], 'baselinePx'));
        self::assertContainsEquals(new Rectangle('ffff00', 2, 2, 96, 32), $pages[0]);
        self::assertContainsEquals(new Rectangle('000080', 0, 34, 100, 2), $pages[0]);
    }

    #[TestWith([70, true])]
    #[TestWith([71, false])]
    public function testThickerPaddingDoesNotCancelTheBorderBoxMinimum(int $minimum, bool $fits): void
    {
        $html = '<p style="box-sizing:border-box; padding:40px 0; min-height:'.$minimum.'px">A<br>B</p>';
        if (!$fits) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('does not fit');
        }
        $pages = self::pages($html, new Paper(100, 70, 0));
        self::assertSame([['A'], ['B']], array_map(static fn (array $page) => array_column($page, 'text'), $pages));
        self::assertSame([54], array_column($pages[0], 'baselinePx'));
        self::assertSame([14], array_column($pages[1], 'baselinePx'));
    }

    public function testBorderBoxCannotShrinkThePaddingOfAnEmptyBlock(): void
    {
        $html = '<div style="height:1px; box-sizing:border-box; padding:7px 0 13px; background:red"></div>A';
        [$page] = self::pages($html, new Paper(100, 40, 0));
        self::assertContainsEquals(new Rectangle('ff0000', 0, 0, 100, 20), $page);
        self::assertSame([34], array_column($page, 'baselinePx'));
    }

    #[TestWith(['padding-block:clamp(10px, 50vh, 40px) min(50vh, 36px)'])]
    #[TestWith(['padding-top:max(100vh, 1em)'])]
    #[TestWith(['padding-block:calc(25vh - 5px) calc(75vh + 5px)'])]
    #[TestWith(['padding-top:calc(30vh * 2 + 24px)'])]
    #[TestWith(['padding-top:100vh'])]
    #[TestWith(['padding-bottom:100vh'])]
    #[TestWith(['padding:25vh 0 75vh'])]
    public function testPaddedEmptyCoverSelectsItsOwnViewport(string $padding): void
    {
        $html = '<style>@page {size:120px 40px; margin:0} @page Cover:first {size:80px 60px}</style>'
            .'<div style="page:Cover; background:navy; '.$padding.'"></div>A';
        self::assertEquals([new Paper(80, 60, 0), new Paper(120, 40, 0)], Pdf::html($html)->papers);
        [$first, $second] = self::pages($html);
        self::assertEquals([new Rectangle('000080', 0, 0, 80, 60)], $first);
        self::assertSame(['A'], array_column($second, 'text'));
    }

    public function testAnEmptyBlockCannotChangeItsOwnViewportThroughPadding(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fixed border width or padding');
        Pdf::html('<style>@page {size:120px 40px; margin:0} @page Cover:first {size:80px 60px}</style>'
            .'<div style="page:Cover; padding-top:calc(10vw - 8px)"></div>A');
    }

    public function testUnprintedPaddingDoesNotReserveACover(): void
    {
        $html = '<style>@page {size:120px 40px; margin:0} @page Cover:first {size:80px 60px}'
            .'body {font-size:20px}</style><div style="page:Cover; padding:calc(20px - 1em) 0 calc(10vh - 6px)"></div>A';
        self::assertEquals([new Paper(120, 40, 0)], Pdf::html($html)->papers);
    }

    public function testZeroPercentagePaddingLeavesAnEmptyCoverInvisible(): void
    {
        $html = '<style>@page {size:120px 40px; margin:0} @page Cover:first {size:80px 60px}</style>'
            .'<div style="page:Cover; padding:0%"></div>A';
        self::assertEquals([new Paper(120, 40, 0)], Pdf::html($html)->papers);
    }

    public function testPaddingStaysInsideTheBordersAfterRewrapping(): void
    {
        $html = '<style>@page {size:100px 31px; margin:0} @page :first {size:52px 29px}</style>'
            .'<p style="border:2px solid navy; padding:7px 0 9px; background:yellow">123456789012345</p>';
        $pages = self::pages($html);
        self::assertCount(2, $pages);
        self::assertSame(['12345'], array_column($pages[0], 'text'));
        self::assertSame(['6789012345'], array_column($pages[1], 'text'));
        self::assertSame([23], array_column($pages[0], 'baselinePx'));
        self::assertSame([14], array_column($pages[1], 'baselinePx'));
        self::assertContainsEquals(new Rectangle('ffff00', 2, 2, 48, 27), $pages[0]);
        self::assertContainsEquals(new Rectangle('ffff00', 2, 0, 96, 29), $pages[1]);
        self::assertContainsEquals(new Rectangle('000080', 0, 29, 100, 2), $pages[1]);
    }

    public function testForcedBreakInsideAMinimumHeightPreservesOnlyTheRemainingSpace(): void
    {
        $html = '<div style="padding:5px 0 7px; min-height:50px; background:yellow">'
            .'A<p style="break-before:page">B</p></div>C';
        $pages = self::pages($html, new Paper(100, 62, 0));
        self::assertCount(2, $pages);
        self::assertSame([19], array_column($pages[0], 'baselinePx'));
        self::assertSame([14, 51], array_column($pages[1], 'baselinePx'));
        self::assertContainsEquals(new Rectangle('ffff00', 0, 0, 100, 25), $pages[0]);
        self::assertContainsEquals(new Rectangle('ffff00', 0, 0, 100, 37), $pages[1]);
    }

    #[TestWith(['padding-top:5px', [['X'], ['A', 'B']]])]
    #[TestWith(['padding-bottom:5px', [['X', 'A'], ['B']]])]
    #[TestWith(['padding-bottom:5px; break-inside:avoid', [['X'], ['A', 'B']]])]
    public function testPaddingAffectsWhichRowsFitBeforeTheBreak(string $css, array $expected): void
    {
        $html = '<style>@page {size:100px 45px; margin:0} @page :first {height:40px}</style>'
            .'X<p style="'.$css.'">A<br>B</p>';
        self::assertSame($expected, array_map(static fn (array $page) => array_column($page, 'text'), self::pages($html)));
    }

    #[TestWith(['<p style="padding:5px; height:29px; box-sizing:border-box">A</p>', 'fixed height'])]
    #[TestWith(['<p style="padding-top:21px">A<br>B</p>', 'does not fit'])]
    #[TestWith(['<p style="padding-bottom:21px">A<br>B</p>', 'does not fit'])]
    #[TestWith(['<p style="padding:6px 0; min-height:29px">A<br>B</p>', 'does not fit'])]
    #[TestWith(['<div style="padding:21px 0"></div>', 'does not fit'])]
    #[TestWith(['<body style="padding-bottom:21px">A</body>', 'does not fit'])]
    #[TestWith(['<div style="padding:0.1px"></div>', 'whole number of pixels'])]
    #[TestWith(['<div style="padding:10px 0 2%"></div>', 'Unsupported CSS declaration'])]
    #[TestWith(['<div style="padding:4px -1px"></div>', 'Unsupported CSS declaration'])]
    #[TestWith(['<div style="margin:4%"></div>', 'Unsupported CSS declaration'])]
    public function testInvalidSpacingAndOverflowAreRejected(string $html, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        Pdf::html($html, new Paper(120, 40, 0));
    }
}
