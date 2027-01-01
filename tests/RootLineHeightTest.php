<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\HTMLDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class RootLineHeightTest extends PaginationTestCase
{
    #[TestWith(['valid', 8, 5])]
    #[TestWith(['invalid', 8, 0])]
    #[TestWith(['computed', 15, 7])]
    public function testUpstreamLineHeightExamples(string $kind, int $count, int $supported): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-inline/parsing/line-height-'.$kind.'.html');
        self::assertIsString($html);
        preg_match_all('~test_'.$kind.'_value\(["\']line-height["\'], ["\']([^"\']+)["\'](?:, ["\']([^"\']+)["\'])?\);~',
            $html, $cases, PREG_SET_ORDER);
        self::assertCount($count, $cases);
        $size = 16;
        if ($kind === 'computed') {
            self::assertSame(1, preg_match('/font-size: (\d+)px;/', $html, $matches));
            $size = intval($matches[1]);
        }

        $accepted = 0;
        foreach ($cases as $case) {
            $value = $case[1];
            $input = '<html style="font-size:'.$size.'px; line-height:'.$value.'">Text</html>';
            if ($kind === 'invalid' || in_array($value, ['0', '0px', '0%', '0.5%', 'calc(10px - 0.5em)'], true)
                || str_contains($value, 'sign(')) {
                try {
                    Flow::read($input, new Paper());
                    self::fail('Unexpected support for line-height: '.$value);
                } catch (InvalidArgumentException $error) {
                    self::assertNotEmpty($error->getMessage());
                }
                continue;
            }
            $expected = match ($value) {
                'normal' => $kind === 'computed' ? 50 : 20,
                '10px' => 10,
                'calc(200% + 10px)' => $kind === 'computed' ? 90 : 42,
                default => $kind === 'computed' ? intval($case[2]) : 32,
            };
            self::assertSame($expected, Flow::read($input, new Paper())->lineHeightPx, $value);
            ++$accepted;
        }
        self::assertSame($supported, $accepted);
    }

    public function testStockListHasFiveLinesOnPageOneAndOneOnPageTwo(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/root-line-height-print.html');
        self::assertIsString($html);
        $paper = new Paper(240, 192, 0, 36, 24, 36, 24);
        foreach (Font::cases() as $font) {
            $pdf = Pdf::html($html, font: $font);
            self::assertEquals([$paper, $paper], $pdf->papers);
            $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(), $font)));
            self::assertSame([
                [['Books', 24, 52], ['Paper', 24, 76], ['Ink', 24, 100], ['Pens', 24, 124], ['Stamps', 24, 148]],
                [['Envelopes', 24, 52]],
            ], $this->lines($pages));

            preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $streams);
            self::assertCount(2, $streams[1]);
            foreach ($streams[1] as $index => $stream) {
                preg_match_all('/([\d.]+) Tm <([0-9a-f]*)> Tj/', $stream, $matches);
                self::assertSame(['123.00', '15.00'], array_slice($matches[1], -2));
                self::assertSame($index === 0
                    ? ['Books ', 'Paper ', 'Ink ', 'Pens ', 'Stamps ', 'Stock', 'Page 1 of 2']
                    : ['Envelopes', 'Stock', 'Page 2 of 2'], array_map('hex2bin', $matches[2]));
            }
        }
    }

    #[TestWith(['1.5'])]
    #[TestWith(['150%'])]
    #[TestWith(['1.5em'])]
    #[TestWith(['1.5rem'])]
    #[TestWith(['1.5lh'])]
    #[TestWith(['1.5RLH'])]
    #[TestWith(['30px'])]
    #[TestWith(['22.5pt'])]
    public function testLineHeightFollowsTheWinningFontSizeAndControlsBlockLengths(string $value): void
    {
        $html = '<style>html {font-size:16px; line-height:'.$value.' !important}'
            .'p {width:2lh; padding-left:.5rlh; border:.1lh solid navy; background:yellow}'
            .':root {font-size:20px; line-height:normal}</style><p>A<br>B</p>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(200, 100, 0))));
        self::assertCount(1, $pages);
        self::assertEquals(new Rectangle('000080', 0, 0, 81, 3), $pages[0][0]);
        self::assertEquals(new Rectangle('ffff00', 3, 3, 75, 60), $pages[0][4]);
        self::assertSame([[['A', 18, 24], ['B', 18, 54]]], $this->lines($pages));
    }

    #[TestWith(['normal', 20])]
    #[TestWith(['1.05rlh', 21])]
    #[TestWith(['1.5lh', 30])]
    #[TestWith(['150%', 24])]
    public function testRootPropertiesReturnTheComputedHeightOnlyOnce(string $value, int $expected): void
    {
        $doc = HTMLDocument::createFromString('<!doctype html><html style="line-height:'.$value.'"></html>');
        $paper = new Paper();
        $styles = new Stylesheet($doc, $paper);
        self::assertSame($expected, $styles->lineHeightPx);
        self::assertSame($expected, $styles->properties($doc->documentElement, $paper)['line-height']);
    }

    public function testNormalRestoresTheDefaultEvenAfterAnInlineLength(): void
    {
        $html = '<html style="line-height:30px"><style>:root {line-height:NORMAL !important; font-size:17px}'
            .'@page {size:8lh 2rlh; margin:0}</style>A<br>B<br>C</html>';
        $doc = Pdf::html($html);
        self::assertEquals([new Paper(176, 44, 0), new Paper(176, 44, 0)], $doc->papers);
        $default = Pdf::html('<html style="font-size:17px">A<br>B<br>C</html>', new Paper(176, 44, 0));
        self::assertSame($default->output(), $doc->output());
    }

    public function testRootUsesInitialLineHeightWhilePagesAndBlocksUseTheCascadedValue(): void
    {
        $html = '<style>html {font-size:1.2rlh; line-height:1.5lh}'
            .'@media (width:12lh) and (height:6rlh) { @page {margin:.5lh} p {height:2rlh; background:green} }'
            .'</style><p>Ink</p>';
        $flow = Flow::read($html, new Paper(240, 120, 0));
        self::assertSame([24, 30], [$flow->fontSizePx, $flow->lineHeightPx]);
        self::assertEquals(new Paper(240, 120, 15), $flow->paper);
        $pages = iterator_to_array(TextLayout::pages($flow));
        self::assertEquals(new Rectangle('008000', 15, 15, 210, 60), $pages[0][0]);
    }

    public function testChangingTheLineHeightInvalidatesCachedLengths(): void
    {
        $length = Length::parse('2rlh');
        self::assertNotNull($length);
        self::assertSame(40, $length->resolve());
        self::assertSame(48, $length->resolve(lineHeightPx: 24));
        self::assertSame(40, $length->resolve());
    }

    public function testTighterLinesRewrapAfterANarrowCoverWithTheSameBaselineOffset(): void
    {
        $css = 'html {line-height: 17px} @page {size:60px 34px; margin:0} @page :first {size:30px 17px}';
        $pages = $this->pages('<p>ABCDEFGHIJKLMNO</p>', '', $css);
        self::assertSame([[['ABC', 0, 13]], [['DEFGHI', 0, 13], ['JKLMNO', 0, 30]]], $this->lines($pages));
    }

    public function testAvoidanceRetryKeepsBothMetrics(): void
    {
        $html = '<style>html {font-size:12px; line-height:2} p {break-inside:avoid}</style><p>A<br>B<br>C</p>';
        $flow = Flow::read($html, new Paper(100, 48, 0))->withoutAvoidance();
        self::assertNotNull($flow);
        $pages = iterator_to_array(TextLayout::pages($flow));
        self::assertSame([[['A', 0, 16], ['B', 0, 40]], [['C', 0, 16]]], $this->lines($pages));
    }

    #[TestWith(['@page {size:100px 23px; margin:0}'])]
    #[TestWith(['@page {size:100px; margin:23px 0; @bottom-center {content: counter(page)}}'])]
    public function testBodyTextAndPageLabelsNeedTheFullLineHeight(string $page): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>html {line-height:1.5}'.$page.'</style>Text');
    }

    #[TestWith(['body {line-height:0}'])]
    #[TestWith(['p {line-height:-24px}'])]
    #[TestWith(['@page {line-height:0}'])]
    #[TestWith(['@page {@top-left {line-height:-1}}'])]
    #[TestWith(['html {line-height:1vh}'])]
    #[TestWith(['html {line-height:1.2}'])]
    #[TestWith(['html {line-height:1.50000000000000001}'])]
    #[TestWith(['html {line-height:1200.0625}'])]
    #[TestWith(['html {line-height:999999999999999999999}'])]
    public function testUnsupportedDeclarationsFail(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p>Text</p>');
    }
}
