<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\MarginLayout;
use PocketArc\Galley\Layout\PatternedLine;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Layout\TextLine;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class MarginBoxDecorationTest extends TestCase
{
    #[DataProviderExternal(TextDecorationTest::class, 'upstreamValues')]
    public function testUpstreamDecorationSyntaxInMarginBoxes(string $name, string $value, bool $supported): void
    {
        $css = $name.':'.$value;
        if (!$supported) {
            $this->expectException(InvalidArgumentException::class);
        }
        [$line] = $this->lines('<style>@page {margin:20px 48px; @top-left {content:"A";'.$css.'}}</style>X');
        $paragraph = Flow::read('<style>@page {margin:0 48px}p {'.$css.'}</style><p>A</p>', new Paper());
        [[$body]] = iterator_to_array(TextLayout::pages($paragraph));
        self::assertEquals($body->decorations(), $line->decorations());
    }

    public function testTheWaveIsSharedAcrossTheTwoNumberedPages(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/margin-box-decorations-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(1, substr_count($bytes, '/Subtype /Form'));
        self::assertSame(2, substr_count($bytes, '/Wave Do'));
        preg_match_all('/^stream\n(.*?)endstream/ms', $bytes, $streams);
        foreach (['North', 'South'] as $i => $body) {
            $stream = $streams[1][$i];
            self::assertSame(1, substr_count($stream, '/MCID '));
            self::assertSame(2, substr_count($stream, '/Type /Pagination'));
            self::assertSame(3, substr_count($stream, '/Artifact BMC'));
            self::assertStringContainsString('48.00 67.50 54.00 0.75 re f', $stream);
            self::assertStringContainsString('48.00 66.00 54.00 0.75 re f', $stream);
            self::assertStringContainsString('117.000000 6.000000 18.000000 2.250000 re W n', $stream);
            self::assertStringContainsString('48.00 70.50 Tm <'.bin2hex('Orders').'> Tj', $stream);
            self::assertStringContainsString('15.00 46.50 Tm <'.bin2hex($body).'> Tj', $stream);
            self::assertStringContainsString('117.00 10.50 Tm <'.bin2hex('P'.($i + 1)).'> Tj', $stream);
        }
    }

    public function testTheStrikeFollowsTheLabelAndBothOtherLinesPrecedeIt(): void
    {
        $html = '<style>@page {size:200px 120px; margin:40px 20px; font:20px/24px Courier;'
            .'@top-left {content:"X"; background:yellow; text-decoration:underline overline line-through 1px red}}'
            .'</style>Body';
        $pdf = Pdf::html($html)->output();
        self::assertMatchesRegularExpression('~15.00 60.00 120.00 30.00 re f.*15.00 68.25 9.00 0.75 re f'
            .'.*15.00 81.75 9.00 0.75 re f.*/Type /Pagination.*<58> Tj.*ET\nEMC'
            .'.*15.00 74.25 9.00 0.75 re f~s', $pdf);
    }

    #[TestWith(['calc(10% + 1px)', 4])]
    #[TestWith(['calc(10% - .1em)', 1])]
    #[TestWith(['-1px', 1])]
    public function testCalculatedDecorationMetricsOnPageLabels(string $thickness, int $height): void
    {
        $html = '<style>@page {margin:50px; font-size:20px; text-underline-offset:calc(10% + .1em);'
            .'@top-left {content:"X"; font:30px/40px Courier; text-decoration:underline navy '.$thickness.'}}</style>X';
        [$line] = $this->lines($html);
        self::assertEquals([new Rectangle('000080', 50, $line->baselinePx + 5, 18, $height)],
            $line->decorations()['underline']);
    }

    #[TestWith(['', '', 'calc(10% + .25em)', 7])]
    #[TestWith(['calc(20% - .1em)', 'inherit', '10%', 4])]
    #[TestWith(['calc(20% - .1em)', 'calc(1em / 3 - 20%)', '10%', 4])]
    #[TestWith(['', '', '0.25em', 4])]
    #[TestWith(['0.25em', '', '0.5em', 5])]
    #[TestWith(['20%', 'inherit', '0.5em', 6])]
    #[TestWith(['0.25em', 'unset', '0.5em', 5])]
    #[TestWith(['0.25em', 'initial', '0.5em', 3])]
    #[TestWith(['inherit', 'inherit', '10%', 3])]
    #[TestWith(['initial', '', '0.5em', 3])]
    #[TestWith(['10%', '-0.2em', '0.5em', -6])]
    public function testOffsetsUseTheDeclaringFontOrTheLabelPercentage(
        string $page, string $label, string $root, int $expected,
    ): void {
        $page = $page === '' ? '' : 'text-underline-offset:'.$page.';';
        $label = $label === '' ? '' : 'text-underline-offset:'.$label.';';
        $html = '<style>html {font-size:16px; text-underline-offset:'.$root.'} @page {margin:50px; font-size:20px;'
            .$page.'@top-left {content:"X"; font:30px/40px Courier; color:navy; '.$label
            .'text-decoration:underline 10%}}</style>X';
        [$line] = $this->lines($html);
        self::assertEquals([new Rectangle('000080', 50, $line->baselinePx + $expected, 18, 3)],
            $line->decorations()['underline']);
    }

    #[TestWith(['', '', 7])]
    #[TestWith(['inherit', 'unset', 7])]
    #[TestWith(['initial', '', 2])]
    #[TestWith(['from-font', 'inherit', 4])]
    #[TestWith(['from-font', 'right under', 7])]
    #[TestWith(['under', 'initial', 2])]
    #[TestWith(['under', 'from-font left', 4])]
    public function testThePageLabelInheritsTheUnderlinePosition(string $page, string $label, int $distance): void
    {
        $page = $page === '' ? '' : 'text-underline-position:'.$page.';';
        $label = $label === '' ? '' : 'text-underline-position:'.$label.';';
        $html = '<style>html{text-underline-position:under}@page{margin:40px;text-underline-offset:2px;'
            .$page.'@top-left{font:20px/32px Courier;content:"g";'.$label.'text-decoration:underline 1px}}</style>X';
        [$line] = $this->lines($html);
        self::assertEquals($distance, $line->decorations()['underline'][0]->topPx - $line->baselinePx);
    }

    public function testChangedCounterTextAndSpacingDetermineTheLineLength(): void
    {
        $html = '<style>@page {font:20px/24px Courier; @bottom-right {content:"P " counter(page);'
            .'text-decoration:underline dotted currentColor 2px; color:navy; word-spacing:5px; letter-spacing:1px;'
            .'padding-right:5px}} @page Report:left {@bottom-right {color:green; text-decoration-style:dashed}}'
            .'</style>Body';
        [$one] = $this->lines($html);
        [$ten] = $this->lines($html, 'Report', 9);
        foreach ([[$one, 43, '000080', 'dotted'], [$ten, 56, '008000', 'dashed']] as [$line, $width, $color, $style]) {
            [$mark] = $line->decorations()['underline'];
            self::assertInstanceOf(PatternedLine::class, $mark);
            self::assertSame($style, $mark->style);
            self::assertEquals(new Rectangle($color, $line->leftPx, $line->baselinePx + 2, $width, 2), $mark->bounds);
        }
    }

    public function testTheJustifiedLabelUsesTheFullContentWidth(): void
    {
        $html = '<style>html {text-align-last:justify} @page {font:20px/24px Courier;'
            .'@top-left {content:"A B"; width:100px; padding:0 12px; text-align:inherit;'
            .'text-decoration:underline 1px}}</style>Body';
        [$line] = $this->lines($html);
        self::assertEquals([new Rectangle('000000', 60, $line->baselinePx + 2, 100, 1)],
            $line->decorations()['underline']);
    }

    public function testShorthandResetsAndImportantLonghandsCascadeIndependently(): void
    {
        $html = '<style>@page {font:20px/24px Courier; @top-left {content:"X"; text-decoration:overline double 4px;'
            .'text-decoration-color:red !important; text-underline-offset:5px}}'
            .'@page :first {@top-left {text-decoration:underline blue}}</style>X';
        [$line] = $this->lines($html);
        self::assertEquals(['underline' => [new Rectangle('ff0000', 48, $line->baselinePx + 5, 12, 1)]],
            $line->decorations());
    }

    #[TestWith(['text-decoration:none'])]
    #[TestWith(['text-decoration:underline wavy transparent'])]
    #[TestWith(['text-decoration:blink'])]
    #[TestWith(['text-decoration:inherit'])]
    public function testRootAndBodyLinesDoNotPropagateIntoPageLabels(string $declaration): void
    {
        $html = '<style>html,body {text-decoration:underline red} @page {@top-left {content:"X"; %s}}</style>Body';
        self::assertSame(Pdf::html(sprintf($html, ''))->output(), Pdf::html(sprintf($html, $declaration))->output());
        [$line] = $this->lines(sprintf($html, $declaration));
        self::assertSame([], $line->decorations());
    }

    #[TestWith(['text-decoration:underline 1vw'])]
    #[TestWith(['text-decoration-thickness:calc(1vh + 1px)'])]
    #[TestWith(['text-decoration:underline calc(5vw - 2px)'])]
    #[TestWith(['text-underline-offset:calc(20% + 5vi)'])]
    #[TestWith(['text-decoration-style:striped'])]
    #[TestWith(['text-underline-offset:1vh'])]
    #[TestWith(['text-underline-position:under from-font'])]
    public function testInvalidDecorationsFailInInactiveRules(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {@page {@left-middle {'.$css.'}}}</style>Body');
    }

    private function lines(string $html, string $name = '', int $index = 0): array
    {
        $flow = Flow::read($html, new Paper());
        $boxes = $flow->marginsFor($name, $index)['boxes'];

        return iterator_to_array((new MarginLayout(null))->lines($flow->paper, $boxes, $index + 1, 12));
    }
}
