<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Clip;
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

    #[TestWith(['padding-block:10% 5%'])]
    #[TestWith(['padding:10% 0 5%'])]
    #[TestWith(['padding-top:calc(5% + 6px); padding-bottom:min(5%, 1em)'])]
    #[TestWith(['padding-block-start:clamp(8px, 10%, 20px); padding-block-end:5%'])]
    public function testPercentagePaddingUsesTheParentsContentWidth(string $padding): void
    {
        $html = '<style>div {width:160px; box-sizing:border-box; padding:0 18px; border:2px solid}'
            .'p {width:60px; '.$padding.'}</style><div><p>A</p>B</div>';
        [$page] = self::pages($html, new Paper(200, 100, 0));
        self::assertSame([28, 54], array_column($page, 'baselinePx'));
    }

    public function testPercentagePaddingMatchesFixedPaddingInThePdf(): void
    {
        $path = __DIR__.'/../proof/fixtures/percentage-block-padding-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
        [$first, $second] = self::pages($html);
        self::assertEquals(new Rectangle('000080', 10, 0, 80, 40), $first[0]);
        self::assertEquals(new Rectangle('ffff00', 10, 8, 80, 20), $first[1]);
        self::assertEquals(new Rectangle('000080', 20, 0, 160, 56), $second[0]);
        self::assertEquals(new Rectangle('ffff00', 20, 16, 160, 20), $second[1]);
    }

    public function testPercentagePaddingOnTheRootAndBody(): void
    {
        [$page] = self::pages('<style>html {padding:5%} body {padding:10%}</style>A', new Paper(200, 100, 0));
        self::assertSame([42], array_column($page, 'baselinePx'));
        self::assertSame([28], array_column($page, 'leftPx'));
    }

    #[TestWith(['padding-top:75%'])]
    #[TestWith(['padding:25% 0 50%'])]
    #[TestWith(['padding-block:calc(25% + 4px) calc(50% - 4px)'])]
    public function testPercentagePaddingOnAnEmptyNamedCover(string $padding): void
    {
        $html = '<style>@page {size:120px 40px; margin:0} @page Cover:first {size:80px 60px}</style>'
            .'<div style="page:Cover; background:navy; '.$padding.'"></div>A';
        self::assertEquals([new Paper(80, 60, 0), new Paper(120, 40, 0)], Pdf::html($html)->papers);
        [$first, $second] = self::pages($html);
        self::assertEquals([new Rectangle('000080', 0, 0, 80, 60)], $first);
        self::assertSame([14], array_column($second, 'baselinePx'));
    }

    #[TestWith(['<p>A<br>B</p>C', ''])]
    #[TestWith(['<p>A<br>B</p>C', 'body > p:first-child {padding-bottom:12.5%}', 45])]
    #[TestWith(['<div>A<p>B</p></div>C', 'p {break-before:page}'])]
    public function testPercentagePaddingOnTheFirstAndLastSheets(string $body, string $css, int $height = 50): void
    {
        $html = '<style>@page {size:200px 160px; margin:0} @page :first {size:100px 32px}'
            .'body > :first-child {background:red; padding-block:10% 15%}'.$css.'</style>'.$body;
        $pages = self::pages($html);
        self::assertCount(2, $pages);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 100, 30), $pages[0][0]);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 200, $height), $pages[1][0]);
        self::assertSame([24], array_column($pages[0], 'baselinePx'));
        self::assertSame([14, $height + 14], array_column($pages[1], 'baselinePx'));
    }

    #[TestWith(['break-before:page'])]
    #[TestWith(['page:Wide'])]
    public function testAPaddedParentFollowsItsFirstChildToANewPage(string $break): void
    {
        $style = '<style>@page {size:200px 160px; margin:0} @page :first {width:100px}'
            .'div {background:red; padding-block:10% 5%; margin:5% 0} p {margin:10px 0; '.$break.'}';
        $body = '</style>X<div><p>A</p></div>';
        $pages = self::pages($style.$body);
        self::assertEquals(new Rectangle('ff0000', 0, 10, 200, 70), $pages[1][0]);
        self::assertSame([54], array_column($pages[1], 'baselinePx'));
        $pages = self::pages($style.'div {padding-block:calc(10% - 10px) 0}'.$body);
        self::assertSame([44], array_column($pages[1], 'baselinePx'));
        $pages = self::pages($style.'div {padding-block:calc(20px - 10%) 0}'.$body);
        self::assertSame([24], array_column($pages[1], 'baselinePx'));
    }

    #[TestWith(['break-before:page'])]
    #[TestWith(['page:Wide'])]
    public function testPercentagePaddingLimitsTheHeightAvailableToChildren(string $break): void
    {
        $html = '<style>@page {size:200px 160px; margin:0} @page :first {width:99px}'
            .'div {height:100px; box-sizing:border-box; padding-block:10%; background:red}'
            .'p {height:50%; background:blue; '.$break.'}</style>X<div><p></p></div>';
        $pages = self::pages($html);
        self::assertCount(2, $pages);
        self::assertEquals([new Rectangle('ff0000', 0, 0, 200, 100), new Rectangle('0000ff', 0, 20, 200, 30)], $pages[1]);
    }

    #[TestWith(['top'])]
    #[TestWith(['bottom'])]
    public function testUpstreamPaddingWithTheFinalContainerWidth(string $edge): void
    {
        $path = __DIR__.'/../proof/wpt/css/CSS2/normal-flow/containing-block-percent-padding-'.$edge.'.html';
        $source = file_get_contents($path);
        self::assertIsString($source);
        self::assertSame(1, preg_match('/#container > div \{[^}]+\}/', $source, $rule));
        self::assertSame(1, preg_match('/data-expected-width="(\d+)" data-expected-height="(\d+)"/', $source, $size));
        self::assertSame(1, preg_match('/style\.width = "(\d+px)"/', $source, $width));
        // The WPT script sets the parent's width to 500px before measuring the child. The expected square
        // includes 50px of padding.
        $html = '<style>#container {width:'.$width[1].'}'.$rule[0].'</style><div id="container"><div></div></div>';
        $pages = self::pages($html, new Paper(600, 160, 0));
        self::assertCount(1, $pages);
        self::assertCount(1, $pages[0]);
        $square = $pages[0][0];
        self::assertInstanceOf(Rectangle::class, $square);
        self::assertSame('0000ff', $square->color);
        self::assertEquals([$size[1], $size[2]], [$square->widthPx, $square->heightPx]);
    }

    public function testPercentagePaddingInFeatureQueries(): void
    {
        $html = '<style>@supports (padding-block:5% 10%) {p {padding-top:10%}}</style><p>A</p>';
        [$page] = self::pages($html, new Paper(200, 100, 0));
        self::assertSame([34], array_column($page, 'baselinePx'));
    }

    #[TestWith([''])]
    #[TestWith(['break-before:page'])]
    public function testPercentagePaddingOnAReplacementSheet(string $break): void
    {
        $html = '<style>@page {size:200px 160px; margin:0} @page :first {size:99px 20px}'
            .'p {padding-block:10% 15%; '.$break.'}</style>X<p>B</p>C';
        $pages = self::pages($html);
        self::assertCount(2, $pages);
        self::assertSame([34, 84], array_column($pages[1], 'baselinePx'));
    }

    public function testClippingUsesTheContentEdgesAfterPercentagePadding(): void
    {
        $html = '<div style="overflow:clip; overflow-clip-margin:content-box; padding-block:10% 15%;'
            .' background:red content-box">A</div>B';
        [$page] = self::pages($html, new Paper(200, 120, 0));
        self::assertEquals(new Rectangle('ff0000', 0, 20, 200, 20), $page[0]);
        self::assertEquals(new Clip(0, 20, 200, 40), $page[1]->clip);
        self::assertSame([34, 84], array_column($page, 'baselinePx'));
    }

    #[TestWith(['clamp(0px, 10%, 0px)'])]
    #[TestWith(['calc(10% - 20px)'])]
    #[TestWith(['calc(10% - 40px)'])]
    public function testZeroPaddingLetsMarginsCollapse(string $padding): void
    {
        $html = '<style>div {margin-block:10px; padding-block:'.$padding.'} p {margin-block:15px}</style><div><p>A</p></div>B';
        [$page] = self::pages($html, new Paper(200, 120, 0));
        self::assertSame([29, 64], array_column($page, 'baselinePx'));
    }

    public function testPaddingOnAnEmptyBlockUsesItsParentsWidth(): void
    {
        $style = '<style>@page {size:200px 120px; margin:0} @page Cover {size:100px 80px}'
            .'div {width:100px; box-sizing:border-box; padding-inline:10px}';
        $body = '</style><div><p></p></div>B';
        $empty = $style.'p {page:Cover; padding-top:calc(10% - 8px)}'.$body;
        self::assertEquals([new Paper(200, 120, 0)], Pdf::html($empty)->papers);
        $padded = $style.'p {page:Cover; padding-top:calc(10% - 6px); background:red}'.$body;
        self::assertEquals([new Rectangle('ff0000', 10, 0, 80, 2)], self::pages($padded)[0]);
    }

    #[TestWith(['padding-top:1%', 2, 0])]
    #[TestWith(['padding-bottom:calc(10% - 2px)', 0, 18])]
    #[TestWith(['padding:calc(10% + 1px) 0', 21, 21])]
    #[TestWith(['padding-block:10% 0', 20, 0])]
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
    #[TestWith(['<div style="padding:10px 0 2%"></div>', 'whole number of pixels'])]
    #[TestWith(['<div style="padding:4px -1px"></div>', 'Unsupported CSS declaration'])]
    #[TestWith(['<div style="margin:4%"></div>', 'whole number of pixels'])]
    public function testInvalidSpacingAndOverflowAreRejected(string $html, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        Pdf::html($html, new Paper(120, 40, 0));
    }
}
