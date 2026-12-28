<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class PagePaddingTest extends TestCase
{
    public function testUpstreamPercentagePaddingSurroundsTheViewportOnAllFourSides(): void
    {
        $file = dirname(__DIR__).'/proof/wpt/css/css-page/page-box-007-print.html';
        $html = file_get_contents($file);
        self::assertIsString($html);
        $pdf = Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman);
        self::assertCount(1, $pdf->papers);
        $paper = $pdf->paper;
        self::assertSame([400, 800, 0], [$paper->widthPx, $paper->heightPx, $paper->marginPx]);
        self::assertSame([40, 80, 120, 160], [$paper->paddingTopPx, $paper->paddingRightPx,
            $paper->paddingBottomPx, $paper->paddingLeftPx]);
        self::assertSame([160, 40, 160, 640], [$paper->printableLeftPx, $paper->printableTopPx,
            $paper->printableWidthPx, $paper->printableHeightPx]);
        $bytes = $pdf->output();
        self::assertSame(3, substr_count($bytes, ' re f'));
        self::assertStringContainsString("1.000000 0.411765 0.705882 rg\n0.00 0.00 300.00 600.00 re f", $bytes);
        self::assertYellowBlockAndText($bytes);
    }

    public function testUpstreamReferenceUsesFourBordersWithoutPagePadding(): void
    {
        $html = file_get_contents(dirname(__DIR__).'/proof/wpt/css/css-page/page-box-007-print-ref.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman);
        self::assertEquals([new Paper(400, 800, 0)], $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(5, substr_count($bytes, ' re f'));
        foreach ([
            '0.00 570.00 300.00 30.00',
            '240.00 90.00 60.00 480.00',
            '0.00 0.00 300.00 90.00',
            '0.00 90.00 120.00 480.00',
        ] as $edge) {
            self::assertStringContainsString("1.000000 0.411765 0.705882 rg\n{$edge} re f", $bytes);
        }
        self::assertYellowBlockAndText($bytes);
    }

    private static function assertYellowBlockAndText(string $bytes): void
    {
        self::assertStringContainsString("1.000000 1.000000 0.000000 rg\n120.00 90.00 120.00 480.00 re f", $bytes);
        self::assertStringContainsString('123.00 556.50 Tm', $bytes);
        preg_match_all('/<([0-9a-f]+)> Tj/', $bytes, $lines);
        self::assertSame('The page padding (in hotpink) should be smallest at the top, larger at the right, '
            .'even larger at the bottom, and largest at the left. There should be no red.',
            hex2bin(implode('', $lines[1])));
    }

    #[TestWith(['css-box', 'padding', 13])]
    #[TestWith(['css-logical', 'padding-block-inline', 16])]
    public function testUpstreamComputedPaddingOnSquareSheets(string $module, string $name, int $count): void
    {
        $path = __DIR__.'/../proof/wpt/css/'.$module.'/parsing/'.$name.'-computed.html';
        $html = file_get_contents($path);
        self::assertIsString($html);
        self::assertStringContainsString('width: 200px', $html);
        self::assertStringContainsString('font-size: 40px', $html);
        preg_match_all('/test_computed_value\(["\']([^"\']+)["\'], ["\']([^"\']+)["\'](?:, ["\']([^"\']+)["\'])?\);/',
            $html, $cases, PREG_SET_ORDER);
        self::assertCount($count, $cases);
        $render = static fn (string $property, string $value) => Pdf::html(
            '<style>@page {size:200px; margin:0; font-size:40px; '.$property.':'.$value.'}</style>A'
        )->paper;
        foreach ($cases as $case) {
            [, $property, $value] = $case;
            $paper = $render($property, $value);
            self::assertEquals($render($property, $case[3] ?? $value), $paper, $property.':'.$value);
            self::assertSame(200, $paper->printableWidthPx + $paper->paddingLeftPx + $paper->paddingRightPx);
            self::assertSame(200, $paper->printableHeightPx + $paper->paddingTopPx + $paper->paddingBottomPx);
        }
    }

    public function testPagePaddingUsesTheCurrentPageFont(): void
    {
        $html = '<style>@page {size:200px 120px; margin:0; font-size:20px; padding:calc(10% - .5em)}'
            .'@page :first {font-size:32px} @page :left {font-size:16px}</style>A';
        $flow = Flow::read($html, new Paper());
        foreach ([[192, 120], [176, 112], [180, 116]] as $index => $expected) {
            $paper = $flow->paperFor('', $index);
            self::assertSame($expected, [$paper->printableWidthPx, $paper->printableHeightPx]);
        }
    }

    #[TestWith(['max(10px, .1%)', [10, 10, 10, 10]])]
    #[TestWith(['min(10%, 1em)', [10, 16, 10, 16]])]
    #[TestWith(['clamp(4px, 10% - 10px, 5px) max(10%, 1em)', [4, 20, 4, 20]])]
    #[TestWith(['min(-5px, 1em) max(10px, min(15%, 25px))', [0, 25, 0, 25]])]
    #[TestWith(['calc(10% - 6px)', [4, 14, 4, 14]])]
    #[TestWith(['calc(10% + 5px) calc(.5em) calc(1rem - 2lh) calc(1lh + 2% / 2)', [15, 8, 0, 22]])]
    #[TestWith(['10%', [10, 20, 10, 20]])]
    #[TestWith(['1em 2px', [16, 2, 16, 2]])]
    #[TestWith(['1lh 5% 0', [20, 10, 0, 10]])]
    #[TestWith(['1rlh 1rem 5% 1.25ch', [20, 16, 5, 12]])]
    public function testShorthandUsesTheSheetDimensionOnEachAxis(string $padding, array $expected): void
    {
        $html = '<style>@page {size:200px 100px; margin:10px; padding:'.$padding.'}</style>A';
        $paper = Pdf::html($html)->paper;
        self::assertSame($expected, [$paper->paddingTopPx, $paper->paddingRightPx,
            $paper->paddingBottomPx, $paper->paddingLeftPx]);
        self::assertSame(10, $paper->marginPx);
    }

    public function testCssOverridesIndividualPaperDefaultsAndEachSideCascadesSeparately(): void
    {
        $defaults = new Paper(200, 100, 8, paddingTopPx: 1, paddingRightPx: 2, paddingBottomPx: 3, paddingLeftPx: 4);
        $html = '<style>@page {padding-bottom:5px !important; padding-right:10%}'
            .'@page Notes {padding:6px; padding-left:0} @page Notes:left {padding-top:1rem}'
            .'p {page:Notes}</style>A<p>B</p>C';
        $pdf = Pdf::html($html, $defaults);
        self::assertSame([178, 80], [$defaults->printableWidthPx, $defaults->printableHeightPx]);
        self::assertCount(3, $pdf->papers);
        self::assertEquals(new Paper(200, 100, 8, paddingTopPx: 1, paddingRightPx: 20,
            paddingBottomPx: 5, paddingLeftPx: 4), $pdf->papers[0]);
        self::assertEquals(new Paper(200, 100, 8, paddingTopPx: 16, paddingRightPx: 6,
            paddingBottomPx: 5), $pdf->papers[1]);
        self::assertSame($pdf->papers[0], $pdf->papers[2]);
    }

    public function testExplicitPageAreaAddsMarginsAndPaddingAfterPercentagesResolve(): void
    {
        $html = '<style>@page {size:400px 200px; margin:10px; padding:10% 5%; width:50%; height:40%}'
            .'p {width:50vw; height:50vh; background:yellow}</style><p>A</p>';
        $pdf = Pdf::html($html);
        $paper = $pdf->paper;
        self::assertSame([260, 140], [$paper->widthPx, $paper->heightPx]);
        self::assertSame([240, 120], [$paper->widthInsideMarginsPx, $paper->heightInsideMarginsPx]);
        self::assertSame([200, 80], [$paper->printableWidthPx, $paper->printableHeightPx]);
        self::assertStringContainsString('/MediaBox [0 0 195.00 105.00]', $pdf->output());
        self::assertStringContainsString('22.50 52.50 75.00 30.00 re f', $pdf->output());
    }

    public function testPagePaddingMovesTheBlockButLeavesTheBackgroundAndMarginLabelsInPlace(): void
    {
        $html = '<style>@page {size:140px 100px; margin:20px; padding:10px 15px 30px 35px; background:blue;'
            .' @top-left {content:"1234567890"} @left-top {content:"T"} @left-middle {content:"M"}'
            .' @left-bottom {content:"B"} @bottom-right {content:"R"} }'
            .'body {background:yellow} p {background:red}</style><p>12345</p>';
        $pdf = Pdf::html($html);
        self::assertCount(1, $pdf->papers);
        $bytes = $pdf->output();
        self::assertStringContainsString("0.000000 0.000000 1.000000 rg\n0.00 0.00 105.00 75.00 re f", $bytes);
        self::assertStringContainsString("1.000000 1.000000 0.000000 rg\n15.00 15.00 75.00 45.00 re f", $bytes);
        self::assertStringContainsString("1.000000 0.000000 0.000000 rg\n41.25 37.50 37.50 15.00 re f", $bytes);
        self::assertSame(6, substr_count($bytes, ' Tj'));
        foreach (['41.25 42.00' => '12345', '15.00 64.50' => '1234567890', '82.80 4.50' => 'R',
            '3.90 49.50' => 'T', '3.90 34.50' => 'M', '3.90 19.50' => 'B'] as $position => $text) {
            self::assertStringContainsString($position.' Tm <'.bin2hex($text).'> Tj', $bytes);
        }
    }

    public function testAutomaticBreaksMoveTextAndBackgroundsWithFacingPagePadding(): void
    {
        $html = '<style>@page {margin:4px; size:76px 68px} @page :right {padding:0 20px 20px 0}'
            .'@page :left {padding:20px 0 20px 20px} p {background:yellow}</style><p>A<br>B<br>C<br>D<br>E</p>';
        $pdf = Pdf::html($html);
        self::assertSame([40, 20, 40], array_column($pdf->papers, 'printableHeightPx'));
        self::assertSame([4, 24, 4], array_column($pdf->papers, 'printableLeftPx'));
        self::assertSame(1, substr_count($pdf->output(), '/S /P '));
        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $streams);
        self::assertCount(3, $streams[1]);
        foreach (['AB', 'C', 'DE'] as $index => $text) {
            $stream = $streams[1][$index];
            $left = $index === 1 ? '18.00' : '3.00';
            $height = $index === 1 ? '15.00' : '30.00';
            self::assertStringContainsString("{$left} 18.00 36.00 {$height} re f", $stream);
            self::assertSame(strlen($text), substr_count($stream, ' Tj'));
            foreach (str_split($text) as $line => $letter) {
                $baseline = $index === 1 || $line === 1 ? '22.50' : '37.50';
                $encoded = bin2hex($letter === 'E' ? $letter : $letter.' ');
                self::assertStringContainsString("{$left} {$baseline} Tm <{$encoded}> Tj", $stream);
            }
        }
    }

    public function testNarrowFirstSheetRewrapsTheRemainingTextAfterTheBreak(): void
    {
        $html = '<style>@page {margin:4px; size:104px 48px} @page :first {padding:5px 0 15px 48px}</style>'
            .'<p style="background:yellow">123456789012345</p>';
        $pdf = Pdf::html($html);
        self::assertSame([48, 96], array_column($pdf->papers, 'printableWidthPx'));
        self::assertSame(2, substr_count($pdf->output(), ' Tj'));
        self::assertStringContainsString('39.00 18.75 Tm <'.bin2hex('12345').'> Tj', $pdf->output());
        self::assertStringContainsString('3.00 22.50 Tm <'.bin2hex('6789012345').'> Tj', $pdf->output());
    }

    public function testSectionPlanningUsesThePrintableSizeAfterPagePadding(): void
    {
        $flow = static fn (string $css) => Flow::read('<style>'.$css.'p {min-height:20px; break-before:page}'
            .'</style><p>A</p><p>B</p>', new Paper());
        self::assertTrue($flow('@page :first {padding:1px}')->needsSectionPlan());
        self::assertTrue($flow('@page :left {padding-bottom:1px}')->needsSectionPlan());
        self::assertFalse($flow('@page :right {padding-left:1px} @page :left {padding-right:1px}')->needsSectionPlan());
    }

    #[TestWith([-1, 0, 0, 0])]
    #[TestWith([0, 80, 0, 100])]
    #[TestWith([20, 0, 60, 0])]
    #[TestWith([0, 0, 0, PHP_INT_MAX])]
    public function testInvalidPaperPaddingFails(int $top, int $right, int $bottom, int $left): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Paper(200, 100, 10, paddingTopPx: $top, paddingRightPx: $right,
            paddingBottomPx: $bottom, paddingLeftPx: $left);
    }

    public function testGalleyRoundsPagePaddingAfterEvaluatingPercentages(): void
    {
        $css = '@page{size:200px 100px;margin:10px;padding-inline:min(10px, .1%);'
            .'padding-top:calc(1px + 0.1%);padding-bottom:0.1%}';
        $paper = Pdf::html('<style>'.$css.'</style>X')->paper;
        self::assertSame([1, 0, 0, 0], [$paper->paddingTopPx, $paper->paddingRightPx,
            $paper->paddingBottomPx, $paper->paddingLeftPx]);
    }

    #[TestWith(['padding-inline:calc(1px/**/+ 1px)'])]
    #[TestWith(['padding:auto'])]
    #[TestWith(['padding:0 -1px'])]
    #[TestWith(['padding-left:0 1px'])]
    #[TestWith(['padding:0 1px 2px 3px 4px'])]
    #[TestWith(['padding:50%'])]
    #[TestWith(['padding-bottom:81px'])]
    #[TestWith(['width:19180px; padding-left:1px'])]
    #[TestWith(['padding-inline:10px 0 1px'])]
    #[TestWith(['@top-left {padding:-1px}'])]
    public function testInvalidPagePaddingIsRejected(string $declaration): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@page {size:200px 100px; margin:10px; '.$declaration.'}</style>A');
    }
}
