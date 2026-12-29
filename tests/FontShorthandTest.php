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

    #[TestWith(['16px serif', Font::TimesRoman, 20])]
    #[TestWith(['700.0.5em serif', Font::TimesBold, 10, 8])]
    #[TestWith(['7e2.5em serif', Font::TimesBold, 10, 8])]
    #[TestWith(['+7E+2.5em/150%"Times"', Font::TimesBold, 12, 8])]
    #[TestWith(['500.00000000000000001.5em/2 serif', Font::TimesBold, 16, 8])]
    #[TestWith(['1.5em serif', Font::TimesRoman, 30, 24])]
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
    public function testRootFont(string $value, Font $face, int $height, int $size = 16): void
    {
        $html = '<style>html {font:'.$value.'}</style>X';
        $flow = Flow::read($html, new Paper(), Font::CourierBoldOblique);
        self::assertSame($face, $flow->font);
        self::assertSame($size, $flow->fontSizePx);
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
    #[TestWith(['normal normal normal normal normal 12px serif'])]
    #[TestWith(['oblique 14deg 12px serif'])]
    #[TestWith(['small-caps 12px serif'])]
    #[TestWith(['condensed 12px serif'])]
    #[TestWith(['1001 12px serif'])]
    #[TestWith(['700..5em serif'])]
    #[TestWith(['7e.5em serif'])]
    #[TestWith(['700.0.5emTimes, serif'])]
    #[TestWith(['12px/2-times, serif'])]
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

    #[TestWith(['<span style="font:16px Helvetica">X</span>'])]
    #[TestWith(['<style>@page {font:12px/0 Times}</style>X'])]
    #[TestWith(['<style>@page {@top-left {font:italic 12px}}</style>X'])]
    #[TestWith(['<p style="font:15px/1.5 serif">X</p>'])]
    public function testInvalidContextOrMetricsFail(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }
}
