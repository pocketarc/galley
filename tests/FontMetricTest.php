<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class FontMetricTest extends PaginationTestCase
{
    #[TestWith([Font::Courier, 426, 562])]
    #[TestWith([Font::CourierBold, 439, 562])]
    #[TestWith([Font::CourierOblique, 426, 562])]
    #[TestWith([Font::CourierBoldOblique, 439, 562])]
    #[TestWith([Font::TimesRoman, 450, 662])]
    #[TestWith([Font::TimesBold, 461, 676])]
    #[TestWith([Font::TimesItalic, 441, 653])]
    #[TestWith([Font::TimesBoldItalic, 462, 669])]
    #[TestWith([Font::Helvetica, 523, 718])]
    #[TestWith([Font::HelveticaBold, 532, 718])]
    #[TestWith([Font::HelveticaOblique, 523, 718])]
    #[TestWith([Font::HelveticaBoldOblique, 532, 718])]
    public function testUpstreamRootMeasurementsChangeWithTheFont(
        Font $font,
        int $xHeight,
        int $capHeight,
    ): void {
        // At a 100px root font size, 10rex and 10rcap match Adobe's x-height and cap height values in whole pixels.
        foreach (['rex' => $xHeight, 'rcap' => $capHeight] as $unit => $side) {
            $html = $this->upstream($unit);
            self::assertSame(1, preg_match('/height: 10'.$unit.';\s+width: 10'.$unit.';/', $html, $size));
            $input = '<style>html {font-size:100px} body {font-family:monospace}'
                .'div {'.$size[0].' background:green}</style><div></div>';
            $pages = iterator_to_array(TextLayout::pages(Flow::read($input, new Paper(), $font)));
            self::assertEquals([[new Rectangle('008000', 48, 48, $side, $side)]], $pages, $font->value.' 10'.$unit);
        }
    }

    public function testUpstreamIdeographicWidthTracksChangesToTheRootSize(): void
    {
        $html = $this->upstream('ric');
        self::assertSame(1, preg_match('/html\s*{[^}]*font-size: (\d+)px;/', $html, $initial));
        self::assertSame(1, preg_match('/style\.fontSize = "(\d+)px"/', $html, $updated));
        self::assertSame(1, preg_match('/width: 10ric;/', $html, $width));
        foreach ([[$initial[1], 400], [$updated[1], 410]] as [$size, $expected]) {
            $input = '<style>html {font-size:'.$size.'px} div {'.$width[0].' height:20px; background:green}</style><div></div>';
            foreach (Font::cases() as $font) {
                $pages = iterator_to_array(TextLayout::pages(Flow::read($input, new Paper(), $font)));
                self::assertEquals([[new Rectangle('008000', 48, 48, $expected, 20)]], $pages);
            }
        }
    }

    public function testPageAndBlockDimensionsUseTheWinningFontSize(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/font-metrics-print.html');
        self::assertIsString($html);
        self::assertEquals([new Paper(281, 213, 20)], Pdf::html($html)->papers);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(1, $pages);
        self::assertEquals(new Rectangle('eeeeff', 20, 20, 213, 100), $pages[0][0]);
        self::assertSame([[['Order 17', 137, 38], ['Paid', 20, 138]]], $this->lines($pages));
    }

    #[TestWith(['62.5ex', '62.5rcap', '25REX', '25Cap'])]
    #[TestWith(['62.5REX', '62.5CAP', '25ex', '25rcap'])]
    public function testMediaUsesInitialMetricsAndThePageUsesComputedMetrics(
        string $width,
        string $height,
        string $pageWidth,
        string $pageHeight,
    ): void {
        $html = '<html style="font-size:1.25ic"><style>@page {size:'.$pageWidth.' '.$pageHeight.'}</style>'
            .'<style media="(width:'.$width.')">@media (height:'.$height.') {'
            .'@page {margin:1ric 1ic} }</style><p>X</p>';
        self::assertEquals([new Paper(213, 281, 20)], Pdf::html($html, new Paper(426, 562, 0))->papers);
        self::assertEquals([new Paper(213, 281, 0)], Pdf::html($html, new Paper(425, 562, 0))->papers);
        self::assertEquals([new Paper(213, 281, 0)], Pdf::html($html, new Paper(426, 561, 0))->papers);
    }

    #[TestWith(['5ex', '5rex'])]
    #[TestWith(['5rex', '5ex'])]
    public function testFontSizeUsesTheInitialXHeightAndLineHeightUsesTheComputedXHeight(
        string $size,
        string $height,
    ): void {
        $html = '<style>html {line-height:'.$height.';font-size:'.$size.'}</style>X';
        $flow = Flow::read($html, new Paper(), Font::TimesRoman);
        self::assertSame(36, $flow->fontSizePx);
        self::assertSame(81, $flow->lineHeightPx);
    }

    public function testSpacingAndIndentationUseTheSelectedFont(): void
    {
        $css = '<style>html {font-size:20px} p {padding-top:1ex; letter-spacing:1rex;'
            .'word-spacing:-1ex; text-indent:2ex}</style><p>A B</p>';
        $pixels = '<style>html {font-size:20px} p {padding-top:9px; letter-spacing:9px;'
            .'word-spacing:-9px; text-indent:18px}</style><p>A B</p>';
        self::assertSame(
            Pdf::html($pixels, font: Font::TimesRoman)->output(),
            Pdf::html($css, font: Font::TimesRoman)->output(),
        );
    }

    #[TestWith(['25ex', 213, 225, 2615])]
    #[TestWith(['25rcap', 281, 331, 3590])]
    #[TestWith(['25ic', 500, 500, 5000])]
    public function testRepeatedResolutionTracksBothFontAndSize(
        string $value,
        int $courier,
        int $times,
        int $helvetica,
    ): void {
        $length = Length::parse($value);
        self::assertNotNull($length);
        self::assertSame($courier, $length->resolve(20));
        self::assertSame($times, $length->resolve(20, font: Font::TimesRoman));
        self::assertSame($helvetica, $length->resolve(200, font: Font::Helvetica));
        self::assertSame($courier, $length->resolve(20));
    }

    #[TestWith(['1ex', 16])]
    #[TestWith(['1cap', 16])]
    #[TestWith(['25.0000000000000000000001rex', 20])]
    #[TestWith(['.99ric', 20])]
    #[TestWith(['2000rcap', 20])]
    #[TestWith(['999999999999999999999999ex', 20])]
    #[TestWith(['0rex', PHP_INT_MAX])]
    public function testInvalidMeasurementsAreRejected(string $value, int $size): void
    {
        $length = Length::parse($value);
        self::assertNotNull($length);
        $this->expectException(InvalidArgumentException::class);
        $length->resolve($size);
    }

    private function upstream(string $unit): string
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-values/'.$unit.'-invalidation.html');
        self::assertIsString($html);

        return $html;
    }
}
