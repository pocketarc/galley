<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\ComputedFont;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\LengthSum;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class BlockSpacingTest extends TestCase
{
    #[TestWith(['margin', 'valid', 15, 11])]
    #[TestWith(['margin', 'invalid', 7])]
    #[TestWith(['padding', 'valid', 11, 11])]
    #[TestWith(['padding', 'invalid', 10])]
    public function testUpstreamSpacingValues(string $property, string $kind, int $count, int $expected = 0): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-box/parsing/'.$property.'-'.$kind.'.html';
        $html = file_get_contents($path);
        self::assertIsString($html);
        preg_match_all('/test_'.$kind.'_value\("([^"]+)", "([^"]+)"/', $html, $matches, PREG_SET_ORDER);
        self::assertCount($count, $matches);

        $supported = [
            'margin:10px' => ['margin-top' => 10, 'margin-right' => 10, 'margin-bottom' => 10, 'margin-left' => 10],
            'margin-top:10px' => ['margin-top' => 10],
            'margin:20%' => ['margin-top' => 60, 'margin-right' => 60, 'margin-bottom' => 60, 'margin-left' => 60],
            'margin:auto calc(2em + 3ex) 20%' => [
                'margin-top' => null, 'margin-right' => 67, 'margin-bottom' => 60, 'margin-left' => 67,
            ],
            'margin:auto' => ['margin-top' => null, 'margin-right' => null, 'margin-bottom' => null, 'margin-left' => null],
            'margin-right:20%' => ['margin-right' => 60],
            'margin:calc(2em + 3ex)' => [
                'margin-top' => 67, 'margin-right' => 67, 'margin-bottom' => 67, 'margin-left' => 67,
            ],
            'margin:calc(2em + 3ex) auto' => [
                'margin-top' => 67, 'margin-right' => null, 'margin-bottom' => 67, 'margin-left' => null,
            ],
            'margin:10px 20% calc(2em + 3ex) auto' => [
                'margin-top' => 10, 'margin-right' => 60, 'margin-bottom' => 67, 'margin-left' => null,
            ],
            'margin-bottom:calc(2em + 3ex)' => ['margin-bottom' => 67],
            'margin-left:auto' => ['margin-left' => null],
            'padding:10px' => [
                'padding-top' => 10, 'padding-right' => 10, 'padding-bottom' => 10, 'padding-left' => 10,
            ],
            'padding:10px 20px 30px 40px' => [
                'padding-top' => 10, 'padding-right' => 20, 'padding-bottom' => 30, 'padding-left' => 40,
            ],
            'padding-top:10px' => ['padding-top' => 10],
            'padding-right:20px' => ['padding-right' => 20],
            'padding-bottom:30px' => ['padding-bottom' => 30],
            'padding-left:40px' => ['padding-left' => 40],
            'padding:calc(2em + 3ex)' => [
                'padding-top' => 67, 'padding-right' => 67, 'padding-bottom' => 67, 'padding-left' => 67,
            ],
            'padding-right:calc(2em + 3%)' => ['padding-right' => 49],
            'padding-right:20%' => ['padding-right' => 60],
            'padding:20%' => ['padding-top' => 60, 'padding-right' => 60, 'padding-bottom' => 60, 'padding-left' => 60],
            'padding:10px 20% 30% 40px' => [
                'padding-top' => 10, 'padding-right' => 60, 'padding-bottom' => 90, 'padding-left' => 40,
            ],
        ];
        $font = ComputedFont::root(['font-size' => [[], Length::parse('20px')]], Font::TimesRoman);
        $accepted = 0;
        foreach ($matches as [, $name, $value]) {
            $css = $name.':'.$value;
            if ($kind === 'valid' && isset($supported[$css])) {
                $sides = [];
                foreach (Declarations::parse($css) as [$side, $length]) {
                    $sides[$side] = match (true) {
                        $length instanceof LengthSum => $length->pixels($font, $font, 300, null),
                        $length instanceof Length => $length->resolve(percentOf: 300),
                        default => $length,
                    };
                }
                self::assertSame($supported[$css], $sides);
                ++$accepted;
                continue;
            }
            try {
                Declarations::parse($css);
                self::fail($css);
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString($css, $error->getMessage());
            }
        }
        self::assertSame($expected, $accepted);
    }

    public function testMarginsAndPaddingUseTheSpaceAvailableOnEachSheet(): void
    {
        $path = __DIR__.'/../proof/fixtures/spacing-comparisons-';
        $html = file_get_contents($path.'print.html');
        $ref = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($ref);
        $pdf = Pdf::html($html);
        self::assertSame([120, 240], array_column($pdf->papers, 'printableWidthPx'));
        $bytes = $pdf->output();
        self::assertSame(Pdf::html($ref)->output(), $bytes);
        self::assertStringContainsString('10.50 82.50 129.00 18.75 re f', $bytes);
        self::assertStringContainsString('18.00 82.50 219.00 18.75 re f', $bytes);
        [$first, $second] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertEquals(new Rectangle('ffff00', 60, 56, 80, 24), $first[0]);
        self::assertEquals(new Rectangle('ffff00', 78, 56, 184, 24), $second[0]);
        self::assertSame([60, 60], array_column($first, 'leftPx'));
        self::assertSame([78, 78], array_column($second, 'leftPx'));
    }

    public function testUpstreamComparisonsSetMarginsAndPadding(): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-values/clamp-length-computed.html';
        $html = file_get_contents($path);
        self::assertIsString($html);
        preg_match_all("/^test_length_equals\\('(clamp\\([^']+)', '(\\d+px)'\\);/m", $html, $cases, PREG_SET_ORDER);
        self::assertCount(15, $cases);
        $cases = array_filter($cases, static fn (array $case) => !str_contains($case[1], '/ 1rem'));
        self::assertCount(13, $cases);
        $paper = new Paper(240, 120, 0);
        $block = static fn (string $length) =>
            '<p style="margin-inline:auto '.$length.'; padding:'.$length.'; width:60px; background:navy">A</p>';
        foreach ($cases as [, $value, $expected]) {
            self::assertSame(Pdf::html($block($expected), $paper)->output(), Pdf::html($block($value), $paper)->output(), $value);
        }
    }

    public function testNestedComparisonsKeepEachShorthandValueTogether(): void
    {
        $rule = 'padding:max(0%, 4px) min(20%, max(1em, 8px)) clamp(none, 2px, 1em) min(5%, 12px);'
            .'margin:max(1px, 1lh / 4) auto min(0px, 1em) clamp(1px, calc(5% + 1px), 18px);'
            .'padding-inline-end:20px !important; padding-right:5px';
        $html = static fn (string $css) => '<p style="width:80px; background:yellow; '.$css.'">A</p>B';
        $paper = new Paper(200, 100, 0);
        $fixed = 'padding:4px 20px 2px 10px; margin:5px auto 0 11px';
        self::assertSame(Pdf::html($html($fixed), $paper)->output(), Pdf::html($html($rule), $paper)->output());
    }

    public function testCalculatedMarginsTrackTheAvailableWidthOnEachSheet(): void
    {
        $path = __DIR__.'/../proof/fixtures/calculated-margins-';
        $html = file_get_contents($path.'print.html');
        $ref = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($ref);
        self::assertSame(Pdf::html($ref)->output(), Pdf::html($html)->output());
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        foreach ([52, 134] as $index => $x) {
            self::assertEquals(new Rectangle('ffff00', $x, 52, 100, 24), $pages[$index][0]);
            self::assertSame([$x, $x], array_column($pages[$index], 'leftPx'));
            self::assertSame([70], array_column($pages[$index], 'baselinePx'));
        }
    }

    public function testCalculatedMarginsUseTheDestinationSheetForEmptyBlocks(): void
    {
        $html = '<style>@page {size:100px 40px; margin:0} @page :first {size:51px 20px}'
            .'p {margin-inline-start:calc(20% - 12px)}</style>A<div><p></p><p>B</p></div>';
        [$first, $second] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame(['A'], array_column($first, 'text'));
        self::assertSame(['B'], array_column($second, 'text'));
        self::assertSame([8], array_column($second, 'leftPx'));
    }

    #[TestWith(['@page {margin-inline:min(10% - 12px, 30px)}'])]
    #[TestWith(['p {margin-left:clamp(-5px, 10% - 12px, 0px)}'])]
    #[TestWith(['p {margin-block-end:max(-4px, 2px - 1em)}'])]
    #[TestWith(['@page {margin:calc(10% - 12px)}'])]
    #[TestWith(['p {margin-inline-start:calc(10% - 12px)}'])]
    #[TestWith(['p {margin-block-end:calc(2px - 1em)}'])]
    public function testNegativeResultsFailOutsideMarginBoxes(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Negative margins are allowed only in page margin boxes. Use a nonnegative margin on a page or block.');
        Pdf::html('<style>'.$css.'</style><p>X</p>', new Paper(100, 80, 0));
    }

    public function testOnlyTheWinningMarginNeedsToFit(): void
    {
        $html = '<style>@page {margin:calc(5% - 20px); margin:0} p {margin:calc(2px - 1em); margin:auto}</style><p>X</p>';
        $paper = new Paper(100, 80, 0);
        self::assertSame(Pdf::html('<p>X</p>', $paper)->output(), Pdf::html($html, $paper)->output());
    }

    public function testCalculatedPaddingTracksTheParentWidthAcrossSheets(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/calculated-padding-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['Order 1', 'Order 2'], array_column($pages[0], 'text'));
        self::assertSame(['Packed today', 'Ready'], array_column($pages[1], 'text'));
        self::assertEquals(new Rectangle('000080', 36, 44, 88, 48), $pages[0][0]);
        self::assertEquals(new Rectangle('000080', 54, 40, 152, 48), $pages[1][0]);
        self::assertSame([36, 36, 36], array_column($pages[0], 'leftPx'));
        self::assertSame([54, 54, 54], array_column($pages[1], 'leftPx'));
        self::assertSame(1, substr_count(Pdf::html($html)->output(), '/S /P '));
    }

    public function testNestedBlocksMoveAndRewrapAcrossSheets(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/block-spacing-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['Order 17'], array_column($pages[0], 'text'));
        self::assertSame(['paid in full'], array_column($pages[1], 'text'));
        self::assertSame([30, 62, 70], array_column($pages[0], 'leftPx'));
        self::assertSame([40, 88, 100], array_column($pages[1], 'leftPx'));
        self::assertSame([160, 120], array_column($pages[0], 'widthPx'));
        self::assertSame([240, 180], array_column($pages[1], 'widthPx'));
        self::assertSame(1, substr_count(Pdf::html($html)->output(), '/S /P '));
    }

    #[TestWith(['margin-inline:auto min(10%, 30px); width:50%', 46, 100])]
    #[TestWith(['margin:0 auto 0 clamp(10px, 10vw, 18px); width:50%', 18, 100])]
    #[TestWith(['margin-inline:auto calc(5% + 10px); width:50%', 46, 100])]
    #[TestWith(['margin:0 auto 0 calc(10vw - 2px); width:50%', 18, 100])]
    #[TestWith(['margin:auto', 0, 166])]
    #[TestWith(['margin:0 10% 0', 20, 126])]
    #[TestWith(['margin:auto 5% 0 auto', 0, 156])]
    #[TestWith(['margin:0 auto; width:50%', 33, 100])]
    #[TestWith(['margin:0 auto; max-width:50%', 33, 100])]
    #[TestWith(['margin:auto; width:10px; min-width:50%', 33, 100])]
    #[TestWith(['margin:auto; max-width:50%; box-sizing:border-box', 50, 66])]
    #[TestWith(['margin-left:auto; width:50%', 66, 100])]
    #[TestWith(['margin:0 10% 0 auto; width:50%', 46, 100])]
    #[TestWith(['margin:0 auto 0 5%; width:50%', 10, 100])]
    #[TestWith(['margin:0 auto; margin-left:0; width:50%', 0, 100])]
    public function testMarginsUseSpaceLeftAfterSizing(string $css, int $left, int $width): void
    {
        $paper = new Paper(220, 120, 10);
        $html = static fn (string $style) => '<p style="border:2px solid; background:yellow; text-align:right; '
            .$style.'">123456789012345</p>';
        $fixed = 'margin-left:'.$left.'px; width:'.$width.'px; padding-left:20px; padding-right:10px';
        $expected = Pdf::html($html($fixed), $paper)->output();
        self::assertSame($expected, Pdf::html($html('padding:0 5% 0 10%; '.$css), $paper)->output());
    }

    public function testShorthandAndLonghandCascadeIndependentlyThroughUnpaintedAncestors(): void
    {
        $html = '<style>body { margin:0 10% } div { width:100px; margin:AUTO !important }'
            .'p { padding-left:10% !important; margin-left:auto; margin-right:20px }</style>'
            .'<div style="margin-left:0"><p style="margin:0; padding:0% 5% 0; padding-bottom:0px; '
            .'margin-bottom:auto; background:red">123456789</p></div>';
        $fixed = '<p style="margin-left:50px; width:85px; padding-left:10px; padding-right:5px; background:red">'
            .'123456789</p>';
        $paper = new Paper(200, 100, 0);
        self::assertSame(Pdf::html($fixed, $paper)->output(), Pdf::html($html, $paper)->output());
    }

    public function testOddFreeSpaceKeepsTheHalfPixelInTheBackgroundAndText(): void
    {
        $html = '<p style="margin:0 auto; width:60px; background:yellow">X</p>';
        $paper = new Paper(101, 40, 0);
        [$page] = iterator_to_array(TextLayout::pages(Flow::read($html, $paper)));
        self::assertContainsEquals(new Rectangle('ffff00', 20.5, 0, 60, 20), $page);
        self::assertSame([20.5, 20.5], array_column($page, 'leftPx'));
        $pdf = Pdf::html($html, $paper)->output();
        self::assertStringContainsString('15.375000 15.00 45.00 15.00 re f', $pdf);
        self::assertStringContainsString('1 0 0 1 15.375000 19.50 Tm', $pdf);
    }

    public function testPageMarginsShiftTheSameCenteredBlockOnEqualPrintableWidths(): void
    {
        $html = '<style>@page {size:120px 20px; margin:0 15px 0 5px} @page :left {margin:0 5px 0 15px}</style>'
            .'<div style="width:80%; margin:auto"><p style="padding:0 25%; background:red">A<br>B<br>C</p></div>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([[15, 35], [25, 45], [15, 35]], array_map(
            static fn (array $page) => array_column($page, 'leftPx'), $pages,
        ));
    }

    public function testRepeatedEmptyBlocksShareTheSamePaddingCheck(): void
    {
        $html = '<style>@page {size:48px 60px; margin:0} @page Wide {size:200px 60px}'
            .'.item {padding-inline:calc(5% + 8px) calc(20% - 4px)}</style>'
            .'A<div style="width:50%">'.str_repeat('<div class="item"></div>', 5000).'<p style="page:Wide">B</p></div>';
        $flow = Flow::read($html, new Paper());
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $pages = iterator_to_array(TextLayout::pages($flow));
        self::assertLessThan(1024 * 1024, memory_get_peak_usage() - $before);
        self::assertSame([['A'], ['B']], array_map(static fn (array $page) => array_column($page, 'text'), $pages));
    }

    #[TestWith(['10%'])]
    #[TestWith(['min(10%, 15px)'])]
    #[TestWith(['clamp(2px, 10%, 10px)'])]
    #[TestWith(['calc(10% + 1px)'])]
    public function testFractionalSpacingOnTheCoverCanResolveOnTheNextSheet(string $padding): void
    {
        $html = '<style>@page {size:100px 40px; margin:0} @page :first {size:51px 20px}</style>'
            .'A<div><p style="padding-left:'.$padding.'"></p><p style="margin-left:20%">B</p></div>';
        [$first, $second] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame(['A'], array_column($first, 'text'));
        self::assertSame(['B'], array_column($second, 'text'));
        self::assertSame([20], array_column($second, 'leftPx'));
    }

    #[TestWith(['margin-left:max(90%, 10px)', 'margin-left:min(90%, 10px)'])]
    #[TestWith(['padding-right:max(90%, 10px)', 'padding-right:min(90%, 10px)'])]
    #[TestWith(['margin-inline-start:calc(35px + 20%)', 'margin-inline-start:calc(35px - 20%)'])]
    #[TestWith(['margin-right:calc(80% + 5px)', 'margin-right:calc(80% + 0px)'])]
    #[TestWith(['margin-left:90%', 'margin-left:80%'])]
    #[TestWith(['margin-right:90%', 'margin-right:auto'])]
    #[TestWith(['padding-right:calc(80% + 5px)', 'padding-right:calc(80% + 0px)'])]
    #[TestWith(['padding-left:calc(35px + 20%)', 'padding-left:calc(35px - 20%)'])]
    #[TestWith(['padding-left:calc(20% + 70%)', 'padding-left:calc(20% + 60%)'])]
    #[TestWith(['padding-inline:calc(40% + 5px) calc(40% + 0px)', 'padding-inline:calc(40% + 0px) calc(40% + 0px)'])]
    #[TestWith(['padding-right:90%', 'padding-right:80%'])]
    #[TestWith(['padding-left:90%', 'padding-left:9px'])]
    #[TestWith([
        'padding-left:10%; width:10px; box-sizing:border-box',
        'margin-left:10%; width:10px; box-sizing:border-box',
    ])]
    public function testEmptyChildrenKeepDistinctSpacingConstraints(string $invalid, string $valid): void
    {
        $html = '<style>@page {size:50px 40px; margin:0} @page :first {size:100px 20px}</style>'
            .'A<div style="break-before:page"><p style="'.$invalid.'"></p><p style="'.$valid.'"></p>B</div>';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('wide enough for at least one character');
        Pdf::html($html);
    }

    #[TestWith(['padding:0 min(10px, 0.5%)'])]
    #[TestWith(['padding-inline:min(10px, 2px)max(1px, 3px)'])]
    #[TestWith(['padding-inline:min(max(4px, 1em), 5px) 4px 0'])]
    #[TestWith(['margin:0 min(1em, 5px) auto 0 0'])]
    #[TestWith(['margin:max(2px, 1em/**/+ 2px) auto'])]
    #[TestWith(['padding:max(4px, 1em)) 2px'])]
    #[TestWith(['margin:0 min(2px, max(1em, 4px) 1px'])]
    #[TestWith(['padding:min(5px, 1em) 1px, 3px'])]
    #[TestWith(['margin:calc(1px/**/+ 2px)'])]
    #[TestWith(['margin-inline-end:calc(1px +/**/2px)'])]
    #[TestWith(['margin:auto calc(2px + 0.5%)'])]
    #[TestWith(['padding:calc(1px/**/+ 2px)'])]
    #[TestWith(['padding:calc(1px +/**/2px)'])]
    #[TestWith(['padding-inline:calc(2px + 1px) 3px 4px'])]
    #[TestWith(['padding-inline-end:calc(20px + 0.5%)'])]
    #[TestWith(['width:100%; margin:0 auto; padding-left:1%'])]
    #[TestWith(['margin:0 5% 0 auto; min-width:96%'])]
    #[TestWith(['padding-right:0.5%'])]
    #[TestWith(['padding:0 0 0 auto'])]
    #[TestWith(['margin:0 0 0 0 0'])]
    #[TestWith(['padding:0 0 0 0 0'])]
    #[TestWith(['margin-left:-10%'])]
    #[TestWith(['margin:auto; margin-bottom:-1px'])]
    public function testRejectsUnsupportedOrUnusableSpacing(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="'.$css.'">X</p>', new Paper(100, 80, 0));
    }

    public function testPageMarginsRejectNegativeLengthsAlongsideAuto(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@page {margin:-1px auto}</style>X');
    }
}
