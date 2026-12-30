<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\MarginLayout;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLine;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class MarginBoxNegativeMarginTest extends PaginationTestCase
{
    public function testTheHeaderSpansBothSheetsAndTheFooterCornersOverlapTheBody(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/margin-box-negative-margins-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(['Document', 'P', 'P'], $this->structure($bytes, [1, 1]));
        preg_match_all('/^stream\n(.*?)endstream/ms', $bytes, $streams);
        foreach (['North', 'South'] as $i => $body) {
            $stream = $streams[1][$i];
            preg_match_all('/<([0-9a-f]*)>\s+Tj\b/i', $stream, $text);
            self::assertSame([$body, 'Orders'], array_map(hex2bin(...), $text[1]));
            preg_match_all('/^([\d. ]+) re f$/m', $stream, $fills);
            self::assertSame([
                '0.00 0.00 45.00 45.00', '30.00 30.00 90.00 45.00',
                '0.00 75.00 150.00 30.00', '105.00 0.00 45.00 45.00',
            ], $fills[1]);
            self::assertStringContainsString('30.00 59.25 Tm <'.bin2hex($body).'> Tj', $stream);
            self::assertStringContainsString('48.00 85.50 Tm <'.bin2hex('Orders').'> Tj', $stream);
            self::assertSame(1, substr_count($stream, '/Type /Pagination'));
        }
    }

    public function testCornerSquaresFollowTheReferenceInWptPaintOrder003WithExplicitHeaderOverlap(): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-page/margin-boxes/paint-order-003-print';
        $input = file_get_contents($path.'.html');
        $reference = file_get_contents($path.'-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        self::assertStringContainsString('height:100px; background:green;', $reference);
        self::assertStringContainsString('z-index:-1; left:0; bottom:0; width:100px; height:100px; background:cyan;', $reference);
        self::assertStringContainsString('right:0; bottom:0; width:100px; height:100px; background:yellow;', $reference);
        $html = str_replace(['@top-left {', '@top-right {'],
            ['@top-left {margin-right:-50px;', '@top-right {margin-left:-50px;'], $input);
        $flow = Flow::read($html, new Paper());
        $layout = new MarginLayout(null);
        $boxes = $flow->marginsFor('', 0)['boxes'];
        self::assertEquals([
            new Rectangle('008000', 50, 0, 200, 100),
            new Rectangle('ff0000', 50, 0, 50, 100),
            new Rectangle('ff0000', 200, 0, 50, 100),
            new Rectangle('008000', 250, 0, 200, 100),
            new Rectangle('ff0000', 250, 0, 50, 100),
            new Rectangle('ff0000', 400, 0, 50, 100),
            new Rectangle('008000', 0, 0, 100, 100),
            new Rectangle('008000', 400, 0, 100, 100),
            new Rectangle('00ffff', 0, 400, 100, 100),
            new Rectangle('ffff00', 400, 400, 100, 100),
            new Rectangle('008000', 200, 0, 100, 100),
        ], iterator_to_array($layout->items($flow->paper, $boxes, ['page' => 1, 'pages' => 1])));
        self::assertMatchesRegularExpression('~0.00 0.00 75.00 75.00 re f.*37.50 37.50 300.00 262.50 re f'
            .'.*300.00 0.00 75.00 75.00 re f~s', Pdf::html($html)->output());
    }

    public function testAHeaderCanUseTheSpaceInBothCornersForItsText(): void
    {
        [$fill, $line] = $this->items('@top-center {content:"012345678901234"; margin:0 -25%; background:blue}');
        self::assertEquals(new Rectangle('0000ff', 10, 0, 180, 40), $fill);
        self::assertInstanceOf(TextLine::class, $line);
        self::assertSame(10, $line->leftPx);
    }

    public function testNegativePercentagesUseTheMarginBoxContainingBlockOnEachAxis(): void
    {
        self::assertEquals([
            new Rectangle('ff0000', 10, 0, 180, 50),
            new Rectangle('0000ff', 140, 25, 60, 90),
        ], $this->items('@top-center {content:""; margin:0 -25% -25%; background:red}'
            .'@right-middle {content:""; margin:-25% 0 -25% -50%; background:blue}'));
    }

    #[TestWith(['@top-left {content:""; width:80px; margin-right:-20px; background:red}'
        .'@top-right {content:""; background:blue}', [40, 0, 80, 40], [100, 0, 60, 40]])]
    #[TestWith(['@top-left {content:""; min-width:80px; margin-right:-20px; background:red}'
        .'@top-right {content:""; background:blue}', [40, 0, 80, 40], [100, 0, 60, 40]])]
    #[TestWith(['@top-left {content:""; margin-right:-20px; background:red}'
        .'@top-right {content:""; margin-left:-20px; background:blue}', [40, 0, 80, 40], [80, 0, 80, 40]])]
    #[TestWith(['@top-left {content:""; margin-right:-20px; background:red}'
        .'@top-right {content:""; padding-left:5px; background:blue}', [40, 0, 20, 40], [40, 0, 120, 40]])]
    #[TestWith(['@top-left {content:""; max-width:10px; padding:0 10px; margin-right:-20px; background:red}'
        .'@top-right {content:""; width:115px; background:blue}', [40, 0, 25, 40], [45, 0, 115, 40]])]
    #[TestWith(['@top-left {content:""; width:5px; max-width:10px; margin-right:-20px; background:red}'
        .'@top-right {content:""; background:blue}', [40, 0, 5, 40], [25, 0, 135, 40]])]
    #[TestWith(['@left-top {content:""; margin-bottom:-10px; background:red}'
        .'@left-bottom {content:""; height:20px; background:blue}', [0, 40, 40, 50], [0, 80, 40, 20]])]
    public function testOverlappingBoxesShareTheAvailableLength(string $css, array $red, array $blue): void
    {
        $items = $this->items($css);
        self::assertCount(2, $items);
        self::assertContainsEquals(new Rectangle('ff0000', ...$red), $items);
        self::assertContainsEquals(new Rectangle('0000ff', ...$blue), $items);
    }

    #[TestWith(['top-left-corner', 'margin-right:-20px; margin-bottom:-20px', 0, 0])]
    #[TestWith(['top-right-corner', 'margin-left:-20px; margin-bottom:-20px', 140, 0])]
    #[TestWith(['bottom-left-corner', 'margin-right:-20px; margin-top:-20px', 0, 80])]
    #[TestWith(['bottom-right-corner', 'margin-left:-20px; margin-top:-20px', 140, 80])]
    public function testFixedCornerBoxesCanReachIntoThePage(string $box, string $margin, int $x, int $y): void
    {
        self::assertEquals([new Rectangle('008000', $x, $y, 60, 60)],
            $this->items('@'.$box.' {content:""; background:green; width:60px; height:60px;'.$margin.'}'));
    }

    #[TestWith(['max-width:10px'])]
    #[TestWith(['min-width:10px; max-width:10px'])]
    #[TestWith(['min-width:10px; max-width:5px'])]
    public function testANegativeOuterMaximumMakesRoomForTheOppositeBox(string $limit): void
    {
        $css = '@top-left {content:""; background:red; margin-right:-20px; %s}'
            .'@top-right {content:""; background:blue; width:130px}';
        $fixed = $this->items(sprintf($css, 'width:10px'));
        self::assertEquals([
            new Rectangle('ff0000', 40, 0, 10, 40),
            new Rectangle('0000ff', 30, 0, 130, 40),
        ], $fixed);
        self::assertEquals($fixed, $this->items(sprintf($css, $limit)));
    }

    public function testANegativeOuterMaximumInTheMiddleLeavesEqualSpaceAtBothEnds(): void
    {
        $css = '@right-top {content:""; background:red; height:35px}'
            .'@right-middle {content:""; background:green; margin:-10px 0; max-height:10px}'
            .'@right-bottom {content:""; background:blue; height:35px}';
        self::assertEquals([
            new Rectangle('ff0000', 160, 40, 40, 35),
            new Rectangle('008000', 160, 65, 40, 10),
            new Rectangle('0000ff', 160, 65, 40, 35),
        ], $this->items($css));
    }

    public function testAnAutomaticMarginAndAHeightLimitUseTheSignedOppositeMargin(): void
    {
        self::assertEquals([new Rectangle('008000', 40, 20, 120, 30)],
            $this->items('@top-center {content:""; max-height:30px; margin:auto +0px -.5em; background:green}'));
    }

    public function testSignedLengthsRetainTheirSignAcrossCachedAndChangingBases(): void
    {
        $value = Length::parse('-25%', percentage: true, signed: true);
        self::assertNotNull($value);
        self::assertNotSame(Length::parse('25%', percentage: true)?->key(), $value->key());
        foreach ([120, 120, 40, 120] as $size) {
            self::assertSame(-intdiv($size, 4), $value->resolve(percentOf: $size));
        }
        self::assertSame(Length::parse('0px')?->key(), Length::parse('-0px', signed: true)?->key());
        self::assertSame(0, Length::parse('-.0', signed: true)?->resolve());
        self::assertSame(0, Length::parse('+0.0', signed: true)?->resolve());
        self::assertNull(Length::parse('-1px'));
    }

    #[TestWith(['@top-left {margin-left:-41px}'])]
    #[TestWith(['@top-right {margin-right:-41px}'])]
    #[TestWith(['@left-top {margin-top:-41px}'])]
    #[TestWith(['@right-middle {margin-bottom:-41px}'])]
    #[TestWith(['@top-left-corner {margin-left:-1px}'])]
    #[TestWith(['@bottom-left-corner {margin-bottom:-1px}'])]
    #[TestWith(['@top-left {max-width:10px; margin-right:-20px} @top-right {width:131px}'])]
    #[TestWith(['@top-center {margin:0 -10px; width:141px}'])]
    #[TestWith(['@top-center {margin:0 -25%; content:"0123456789012345"}'])]
    public function testTheBorderMustStayOnTheSheetAndTheLabelMustFit(string $box): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->items(str_replace('{', '{content:""; ', $box));
    }

    #[TestWith(['-.1px'])]
    #[TestWith(['-1%'])]
    #[TestWith(['-19201px'])]
    public function testInvalidSignedMarginsReportThePixelLimits(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Each CSS length must resolve to a whole number of pixels with an absolute value of at most 19,200.'
        );
        $this->items('@top-center {content:""; margin-bottom:'.$value.'}');
    }

    #[TestWith(['@page {margin:-1px}'])]
    #[TestWith(['@page {@top-center {padding:-1px}}'])]
    #[TestWith(['@page {@top-center {margin:-2vw}}'])]
    #[TestWith(['@page {@top-center {margin:-+2px}}'])]
    #[TestWith(['@page {@top-center {margin:- 2px}}'])]
    #[TestWith(['@page {@top-center {margin:-19201px}}'])]
    #[TestWith(['p {margin:-1px}'])]
    public function testOtherContextsAndMalformedValuesStillFailInInactiveMedia(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {'.$css.'}</style>X');
    }

    private function items(string $css): array
    {
        $html = '<style>@page {size:200px 140px; margin:40px; font:20px/30px Courier;'.$css.'}</style>X';
        $flow = Flow::read($html, new Paper());
        $boxes = $flow->marginsFor('', 0)['boxes'];

        return iterator_to_array((new MarginLayout(null))->items($flow->paper, $boxes, ['page' => 1, 'pages' => 1]));
    }
}
