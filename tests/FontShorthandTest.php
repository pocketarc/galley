<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class FontShorthandTest extends PaginationTestCase
{
    public function testPageFontsSetTheSheetDimensionsAndHeaderSize(): void
    {
        $path = __DIR__.'/../proof/fixtures/font-comparisons-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $flow = Flow::read($html, new Paper());
        self::assertSame([20, 24], [$flow->fontSizePx, $flow->lineHeightPx]);
        foreach ([[192, 120, 12, 16], [240, 140, 16, 20]] as $index => [$width, $height, $size, $leading]) {
            $paper = $flow->paperFor('', $index);
            self::assertSame([$width, $height], [$paper->widthPx, $paper->heightPx]);
            $label = $flow->marginsFor('', $index)['boxes']['top-left'];
            self::assertSame([$size, $leading], [$label['font-size'], $label['line-height']]);
        }
        $lines = [['Paper and ink', 16, 42], ['pads', 16, 62]];
        self::assertSame([$lines, $lines], $this->lines(iterator_to_array(TextLayout::pages($flow))));
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['clamp(12px, 80%, 18px)/max(1em + 4px, 18px)', 16, 20])]
    #[TestWith(['min(120%, max(12px, 2ch)) / max(1lh, 125%)', 24, 30])]
    #[TestWith(['MAX(1rem, min(1em / 2, 16px))/calc(3 / 2)', 16, 24])]
    #[TestWith(['min(1lh, 18px)/clamp(20px, calc(1em + 4px), 1lh)', 18, 22])]
    public function testFontComparisonsUseTheParentSizeAndTheNewLineHeightBasis(string $value, int $size, int $height): void
    {
        $css = 'body {font:20px/28px Courier} p {font:italic bold '.$value.' "Times Roman"}';
        [[$a, $b]] = $this->pages('<p>A<br>B</p>', $css, '@page {margin:0}');
        self::assertSame(Font::TimesBoldItalic, $a->font);
        self::assertSame($size, $a->fontSizePx);
        self::assertSame($height, $b->baselinePx - $a->baselinePx);
    }

    public function testUpstreamLengthComparisonsAsFontSizes(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-values/clamp-length-computed.html');
        self::assertIsString($html);
        preg_match_all("/^test_length_equals\\('(clamp\\([^']+)', '([0-9]+px)'/m", $html, $cases, PREG_SET_ORDER);
        $matched = 0;
        foreach ($cases as [, $value, $expected]) {
            if (str_contains($value, '/ 1rem')) {
                continue;
            }
            $doc = static fn (string $size) => '<p style="font-size:'.$size.'">A</p>';
            self::assertSame(Pdf::html($doc($expected))->output(), Pdf::html($doc($value))->output(), $value);
            ++$matched;
        }
        self::assertSame(13, $matched);
    }

    public function testInheritedFontComparisonsUseTheDeclaringElementsMetrics(): void
    {
        $css = 'body {font:20px/30px Courier} div {font-size:min(80%, 18px);line-height:max(125%, 18px)}'
            .'p {font-size:50%;line-height:inherit}';
        [[$a, $b]] = $this->pages('<div><p>A<br>B</p></div>', $css, '@page {margin:0}');
        self::assertSame(8, $a->fontSizePx);
        self::assertSame(20, $b->baselinePx - $a->baselinePx);
    }

    public function testCalculatedTypeMatchesExplicitSizesAndPageBreaks(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/calculated-fonts-print.html');
        self::assertIsString($html);
        $flow = Flow::read($html, new Paper());
        self::assertSame([20, 30], [$flow->fontSizePx, $flow->lineHeightPx]);
        $pages = iterator_to_array(TextLayout::pages($flow));
        self::assertSame([
            [['Paper and ink pads', 20, 38], ['Cards', 20, 54], ['Envelopes', 20, 70], ['Labels', 20, 86]],
            [['Stamps', 20, 38], ['Order 17', 20, 58]],
        ], $this->lines($pages));
        self::assertSame([12, 12, 12, 12, 12, 16], array_column(array_merge(...$pages), 'fontSizePx'));
        foreach ([0, 1] as $page) {
            $labels = $flow->marginsFor('', $page)['boxes'];
            self::assertSame([16, 12], array_column($labels, 'font-size'));
            self::assertSame([20, 16], array_column($labels, 'line-height'));
        }
        $explicit = str_replace(['calc(100% + 4px)/calc(3 / 2)', 'calc(50% + 6px)/calc(1em + 4px)',
            'calc(1em - 4px)/calc(4 / 3)', 'calc(50% + 2px)/calc(100% + 4px)', 'calc(1rem - 4px)'],
            ['20px/1.5', '16px/20px', '12px/16px', '12px/16px', '16px'], $html);
        self::assertSame(Pdf::html($explicit)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['calc(3 / 2)', 15])]
    #[TestWith(['calc(1/3 + 2/3 + .5)', 15])]
    #[TestWith(['calc(100% + 10px)', 30])]
    #[TestWith(['calc(1em + 50%)', 30])]
    #[TestWith(['calc(1lh + 10px)', 30])]
    public function testAChildInheritsTheMultiplierOrTheComputedHeight(string $height, int $expected): void
    {
        $css = 'html {font:20px/'.$height.' Courier} p {font-size:calc(50%)}';
        [[$a, $b]] = $this->pages('<p>A<br>B</p>', $css, '@page {margin:0}');
        self::assertSame(10, $a->fontSizePx);
        self::assertSame($expected, $b->baselinePx - $a->baselinePx);
    }

    public function testTheRootUsesTheInitialFontAndLineHeight(): void
    {
        $html = '<html style="font:calc(2ch + .2rlh)/calc(1lh + 1ch) Courier">A';
        $flow = Flow::read($html, new Paper(), Font::TimesRoman);
        self::assertSame([20, 32], [$flow->fontSizePx, $flow->lineHeightPx]);
    }

    public function testFontSizeUsesTheParentAndLineHeightUsesTheNewSize(): void
    {
        $css = 'body {font:20px/30px Courier} p {font:italic calc(1ch + 8px)/calc(1lh - 1ch) Times}';
        [[$a, $b]] = $this->pages('<p>A<br>B</p>', $css, '@page {margin:0}');
        self::assertSame(Font::TimesItalic, $a->font);
        self::assertSame(20, $a->fontSizePx);
        self::assertSame(20, $b->baselinePx - $a->baselinePx);
    }

    public function testCalculatedPageAndLabelFontsUseTheirOwnParents(): void
    {
        $css = '<style>html {font:20px/30px Courier} @page {size:12em 8lh; margin:1lh;'
            .'font-size:calc(50% + 6px);line-height:calc(1lh - 10px);'
            .'@top-left {content:"A"; font-size:calc(50% + 2px);line-height:calc(1lh - 2px)}}'
            .'@page :first {font-size:calc(1rem + 4px);line-height:calc(1em + 4px)}</style>';
        $flow = Flow::read($css.'A', new Paper());
        foreach ([[288, 224, 14, 26], [192, 160, 10, 18]] as $index => [$width, $height, $size, $leading]) {
            $paper = $flow->paperFor('', $index);
            self::assertSame([$width, $height], [$paper->widthPx, $paper->heightPx]);
            $label = $flow->marginsFor('', $index)['boxes']['top-left'];
            self::assertSame([$size, $leading], [$label['font-size'], $label['line-height']]);
        }
    }

    public function testTheShorthandResetsAnEarlierLineHeight(): void
    {
        $css = 'p {line-height:40px;font:calc(1em + 4px) Courier}';
        [[$a, $b]] = $this->pages('<p>A<br>B</p>', $css, '@page {margin:0}');
        self::assertSame(25, $b->baselinePx - $a->baselinePx);
    }

    public function testTheSameCalculationUsesEachBlocksFont(): void
    {
        $html = '<style>body {font:20px/30px Courier} section {font:10px/20px Times}'
            .'span {font-size:calc(1ch + 4px);line-height:calc(1lh - 2px)}</style>'
            .'<p>A<span>B</span></p><section>C<span>D</span></section>';
        $fixed = str_replace('span {font-size:calc(1ch + 4px);line-height:calc(1lh - 2px)}',
            'p span {font-size:16px;line-height:28px} section span {font-size:9px;line-height:18px}', $html);
        self::assertSame(Pdf::html($fixed)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['font-size:min(1, 16px)'])]
    #[TestWith(['font-size:max(1vw, 10px)'])]
    #[TestWith(['line-height:clamp(12px, 1.5, 20px)'])]
    #[TestWith(['line-height:max(1vh, 1lh)'])]
    #[TestWith(['font:clamp(10px, min(1em, 12px), 16px/20px Courier'])]
    #[TestWith(['font:min(1em, 16px)/max(1lh, 20px Courier'])]
    #[TestWith(['font:min(1em, 16px)/max(1lh, 20px)'])]
    #[TestWith(['font-size:calc(4 * 3)'])]
    #[TestWith(['font-size:calc(1vh + 2px)'])]
    #[TestWith(['line-height:calc(1.5 + 0px)'])]
    #[TestWith(['line-height:calc(2vw / 2)'])]
    #[TestWith(['font:calc(1em/**/+ 2px)/1.5 Courier'])]
    #[TestWith(['font:16px/calc(1 +/**/.5) Courier'])]
    #[TestWith(['font:16px/calc(3 / 0) Courier'])]
    #[TestWith(['font:calc(16px / 2) / calc(100% + 4px)'])]
    public function testInvalidCalculationsInFontDeclarations(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">p {'.$css.'}</style>X');
    }

    public function testAnUnselectedFractionCanLeaveAWholeLength(): void
    {
        $html = '<p style="font-size:max(10%, 16px);line-height:min(16px, 110%)">A<br>B</p>';
        $fixed = '<p style="font-size:16px;line-height:16px">A<br>B</p>';
        self::assertSame(Pdf::html($fixed)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['font-size:min(0px, 16px)'])]
    #[TestWith(['font-size:min(10%, 16px)'])]
    #[TestWith(['line-height:clamp(-4px, -1em, 2px)'])]
    #[TestWith(['line-height:max(16px, 110%)'])]
    #[TestWith(['font-size:calc(1em - 16px)'])]
    #[TestWith(['font-size:calc(10% + 1px)'])]
    #[TestWith(['font-size:calc(1px - 2px)'])]
    #[TestWith(['font-size:calc(19200px + 1px)'])]
    #[TestWith(['line-height:calc(1.5 - 1.5)'])]
    #[TestWith(['line-height:calc(1 - 2)'])]
    #[TestWith(['line-height:calc(1em - 20px)'])]
    #[TestWith(['line-height:calc(4 / 3)'])]
    #[TestWith(['line-height:calc(19200px + 1px)'])]
    public function testTheFontSizeAndLineHeightMustResolveToPositiveWholePixels(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="'.$css.'">A</p>');
    }

    public function testPageAndBlockFontsResetOmittedPropertiesIndependently(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/font-shorthand-print.html');
        self::assertIsString($html);
        $flow = Flow::read($html, new Paper());
        self::assertEquals(new Paper(240, 140, 24), $flow->paper);
        $boxes = $flow->marginsFor('', 0)['boxes'];
        self::assertSame([Font::HelveticaBold, Font::Courier], array_column($boxes, 'font'));
        self::assertSame([16, 12], array_column($boxes, 'font-size'));
        self::assertSame([24, 15], array_column($boxes, 'line-height'));

        $pages = iterator_to_array(TextLayout::pages($flow));
        self::assertSame([[['Stock code', 24, 48], ['01234', 24, 78], ['56789', 24, 103]]], $this->lines($pages));
        self::assertSame([Font::TimesBoldItalic, Font::Courier, Font::Courier], array_column($pages[0], 'font'));
        self::assertSame([24, 20, 20], array_column($pages[0], 'fontSizePx'));
    }

    #[TestWith(['oblique 14deg 16px serif', Font::TimesItalic, 20])]
    #[TestWith(['OBLIQUE/**/+1e1DEG/**/16px Times', Font::TimesItalic, 20])]
    #[TestWith(['oblique calc(30deg * 2) 700 16px/1.5 monospace', Font::CourierBoldOblique, 24])]
    #[TestWith(['700 oblique -.1turn 16px serif', Font::TimesBold, 20])]
    #[TestWith(['oblique 0deg bold 16px/2 Helvetica', Font::HelveticaBold, 32])]
    #[TestWith(['oblique calc(400 + 300) 16px serif', Font::TimesBoldItalic, 20])]
    #[TestWith(['oblique calc(1deg * sign(1ms - 1s)) 16px serif', Font::TimesRoman, 20])]
    #[TestWith(['oblique calc(400 + 300 * sign(1KHZ)) 16px serif', Font::TimesBoldItalic, 20])]
    #[TestWith(['calc(16px * sign(2x - 96dpi))/calc(1 + sign(-1turn) / -2) serif', Font::TimesRoman, 24])]
    #[TestWith(['oblique calc(8px + 8px)/1.5 serif', Font::TimesItalic, 24])]
    #[TestWith(['oblique 10deg calc(400 + 300) calc(8px + 8px) serif', Font::TimesBoldItalic, 20])]
    #[TestWith(['16px serif', Font::TimesRoman, 20])]
    #[TestWith(['calc(2em / 2)/calc(5 / 4) serif', Font::TimesRoman, 20])]
    #[TestWith(['16px/calc(1 +/**/ .25) serif', Font::TimesRoman, 20])]
    #[TestWith(['BoLd/**/CALC(50% + 8px) / CALC(100% + 4px) Helvetica', Font::HelveticaBold, 20])]
    #[TestWith(['100%serif', Font::TimesRoman, 20])]
    #[TestWith(['12pt"Times Roman"', Font::TimesRoman, 20])]
    #[TestWith(['ITalic bOld 1em/1.5 "A/B, C", sans-serif', Font::HelveticaBoldOblique, 24])]
    #[TestWith(['+7e2 oblique 16px / 150% Times Roman', Font::TimesBoldItalic, 24])]
    #[TestWith(['normal normal normal normal 16px/normal monospace', Font::Courier, 20])]
    #[TestWith(['normal bold normal italic 16px/ 1.5em Helvetica', Font::HelveticaBoldOblique, 24])]
    #[TestWith(['bold/**/italic/**/16px/**/ / /**/2/**/serif', Font::TimesBoldItalic, 32])]
    #[TestWith(['500.00000000000000001 16px /1"Courier"', Font::CourierBold, 16])]
    #[TestWith(['16px/125%monospace', Font::Courier, 20])]
    #[TestWith(['16px "serif", "Hel\76 etica"', Font::Helvetica, 20])]
    public function testRootFont(string $value, Font $face, int $height): void
    {
        $html = '<style>html {font:'.$value.'}</style>X';
        $flow = Flow::read($html, new Paper(), Font::CourierBoldOblique);
        self::assertSame($face, $flow->font);
        self::assertSame(16, $flow->fontSizePx);
        self::assertSame($height, $flow->lineHeightPx);
    }

    public function testEachLonghandCompetesSeparatelyInTheCascade(): void
    {
        $css = 'body {font:italic 900 20px/2 serif} #a {font-style:italic; font-size:18px!important}'
            .'p {font:lighter 1.5em/1.5 Courier; font-family:Helvetica} '
            .'#b {font:bold 16px/2 Times!important; font-style:oblique!important}';
        $body = '<p id="a" style="font-size:30px">A<br>B</p><p id="b" style="font:10px Courier">C<br>D</p>';
        $pages = $this->pages($body, $css, '@page {size:200px 150px;margin:0}');
        self::assertCount(1, $pages);
        [$a, $b, $c, $d] = $pages[0];
        self::assertSame(Font::HelveticaBoldOblique, $a->font);
        self::assertSame(18, $a->fontSizePx);
        self::assertSame(27, $b->baselinePx - $a->baselinePx);
        self::assertSame(Font::TimesBoldItalic, $c->font);
        self::assertSame(16, $c->fontSizePx);
        self::assertSame(32, $d->baselinePx - $c->baselinePx);
    }

    public function testMarginBoxShorthandRespectsImportanceAndKeepsContentAndSpacing(): void
    {
        $html = '<style>@page {font:italic bold 20px/2 Times; @top-left {content:"A B"; letter-spacing:1px;'
            .'font-weight:bold!important; font:60%/1.5 Courier; font-style:italic}}'
            .'@page :first {@top-left {font:10px sans-serif; line-height:14px}}</style>X';
        $box = Flow::read($html, new Paper())->marginsFor('', 0)['boxes']['top-left'];
        self::assertSame(Font::HelveticaBold, $box['font']);
        self::assertSame(10, $box['font-size']);
        self::assertSame(14, $box['line-height']);
        self::assertSame(1, $box['letter-spacing']);
        self::assertStringContainsString("0.750000 Tc <4120> Tj\n0 Tc\n<42> Tj", Pdf::html($html)->output());
    }

    #[TestWith(['caption'])]
    #[TestWith(['italic bold serif'])]
    #[TestWith(['12px'])]
    #[TestWith(['12px/1.5'])]
    #[TestWith(['12px/ serif'])]
    #[TestWith(['12px//2 serif'])]
    #[TestWith(['12px/2/3 serif'])]
    #[TestWith(['12px serif/1'])]
    #[TestWith(['12px/0 serif'])]
    #[TestWith(['0px serif'])]
    #[TestWith(['12 serif'])]
    #[TestWith(['12vw serif'])]
    #[TestWith(['12px/1vw serif'])]
    #[TestWith(['italic oblique 12px serif'])]
    #[TestWith(['bold lighter 12px serif'])]
    #[TestWith(['medium\54 imes'])]
    #[TestWith(['16px\54 imes'])]
    #[TestWith(['16px/normal\54 imes'])]
    #[TestWith(['\31 6px Times'])]
    #[TestWith(['normal normal normal normal normal 12px serif'])]
    #[TestWith(['oblique 91deg 12px serif'])]
    #[TestWith(['oblique bold 10deg 12px serif'])]
    #[TestWith(['oblique 10deg 20deg 12px serif'])]
    #[TestWith(['oblique calc(3deg/**/+ 1deg) 16px Courier'])]
    #[TestWith(['oblique calc(3deg + 1px) 16px Courier'])]
    #[TestWith(['oblique calc(1ms) 16px Courier'])]
    #[TestWith(['oblique abs(-1kHz) 16px Courier'])]
    #[TestWith(['small-caps 12px serif'])]
    #[TestWith(['condensed 12px serif'])]
    #[TestWith(['1001 12px serif'])]
    #[TestWith(['12px Unknown'])]
    #[TestWith(['12px "serif"'])]
    #[TestWith(['12px Courier,'])]
    #[TestWith(['12px serif, inherit'])]
    #[TestWith(['12px "Times" "Courier"'])]
    #[TestWith(['12pxTimes, serif'])]
    #[TestWith(['12px/2Times, serif'])]
    public function testMalformedOrUnsupportedShorthandFailsEvenInInactiveRules(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {p {font:'.$value.';font:16px Times}}</style>X');
    }

    #[TestWith(['<style>@page {font:12px/0 Times}</style>X'])]
    #[TestWith(['<style>@page {@top-left {font:italic 12px}}</style>X'])]
    #[TestWith(['<p style="font:15px/1.5 serif">X</p>'])]
    public function testInvalidContextOrMetricsFail(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }
}
