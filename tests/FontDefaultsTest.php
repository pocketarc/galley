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

final class FontDefaultsTest extends PaginationTestCase
{
    public function testThePageAndHeadingInheritDifferentFontsAndTheCodeAndFooterReset(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/font-defaults-print.html');
        self::assertIsString($html);
        $flow = Flow::read($html, new Paper());
        self::assertEquals(new Paper(260, 130, 30), $flow->paper);
        $boxes = $flow->marginsFor('', 0)['boxes'];
        self::assertSame([Font::TimesBoldItalic, Font::Courier], array_column($boxes, 'font'));
        self::assertSame([20, 16], array_column($boxes, 'font-size'));
        self::assertSame([30, 20], array_column($boxes, 'line-height'));

        $pages = iterator_to_array(TextLayout::pages($flow));
        self::assertSame([[['Stock code', 30, 51], ['0123456789', 30, 74], ['0123456789', 30, 94]]], $this->lines($pages));
        self::assertSame([Font::HelveticaBold, Font::Courier, Font::Courier], array_column($pages[0], 'font'));
        self::assertSame([20, 16, 16], array_column($pages[0], 'fontSizePx'));
        self::assertCount(1, Pdf::html($html)->papers);
    }

    #[TestWith(['\69 nitial'])]
    #[TestWith(['\49 nherit'])]
    #[TestWith(['un\73 et'])]
    #[TestWith(['initial'])]
    #[TestWith(['InHeRiT'])]
    #[TestWith(['UNSET'])]
    public function testExplicitRootDefaultsKeepOnlyTheCallersFamily(string $keyword): void
    {
        $html = '<html style="font:italic bold 32px/2 serif; font:'.$keyword.'">X</html>';
        foreach (Font::cases() as $initial) {
            $flow = Flow::read($html, new Paper(), $initial);
            self::assertSame($initial->withBold(false)->withSlant(false), $flow->font);
            self::assertSame('400', $flow->rootAlignment->font->weight);
            self::assertSame(16, $flow->fontSizePx);
            self::assertSame(20, $flow->lineHeightPx);
        }
    }

    #[TestWith(['font-family:\49 nitial', Font::HelveticaBoldOblique, 20, 40])]
    #[TestWith(['font-family:\69 nherit', Font::TimesBoldItalic, 20, 40])]
    #[TestWith(['font-family:un\73 et', Font::TimesBoldItalic, 20, 40])]
    #[TestWith(['font-family:initial', Font::HelveticaBoldOblique, 20, 40])]
    #[TestWith(['font-weight:initial', Font::TimesItalic, 20, 40])]
    #[TestWith(['font-style:initial', Font::TimesBold, 20, 40])]
    #[TestWith(['font-size:initial', Font::TimesBoldItalic, 16, 32])]
    #[TestWith(['line-height:initial', Font::TimesBoldItalic, 20, 25])]
    #[TestWith(['font:initial', Font::Helvetica, 16, 20])]
    #[TestWith(['font-family:"inherit", Courier', Font::CourierBoldOblique, 20, 40])]
    public function testLonghandsResetIndependentlyAfterARootOverride(string $css, Font $face, int $size, int $height): void
    {
        $html = '<style>html {font:italic 900 20px/2 Times} p {'.$css.'}</style><p>A<br>B</p>';
        $flow = Flow::read($html, new Paper(), Font::HelveticaBoldOblique);
        [[$a, $b]] = iterator_to_array(TextLayout::pages($flow));
        self::assertSame($face, $a->font);
        self::assertSame($size, $a->fontSizePx);
        self::assertSame($height, $b->baselinePx - $a->baselinePx);
    }

    #[TestWith(['inherit', '1.5', 24])]
    #[TestWith(['unset', '150%', 30])]
    #[TestWith(['inherit', '1.5em', 30])]
    public function testInheritancePreservesNumericWeightAndComputedLineHeight(string $keyword, string $height, int $step): void
    {
        $css = 'body {font:italic 900 20px/'.$height.' Times} section {font:12px Courier; font:'.$keyword.'}'
            .'p {font-size:initial; font-weight:lighter; line-height:'.$keyword.'}';
        [[$a, $b]] = $this->pages('<section><p>A<br>B</p></section>', $css, '');
        self::assertSame(Font::TimesBoldItalic, $a->font);
        self::assertSame(16, $a->fontSizePx);
        self::assertSame($step, $b->baselinePx - $a->baselinePx);
    }

    public function testImportantResetsParticipateInTheCascadePerLonghand(): void
    {
        $html = '<style>:root {font:italic 900 20px/2 Times} @page {font:initial; margin:2lh;'
            .'@top-left {content:"Page"; font-style:inherit!important; font-weight:bold!important}}'
            .'@page :first {@top-left {font:italic 12px serif; font-family:unset}}'
            .'#item {font-size:inherit!important} p {font:initial!important}</style>'
            .'<p id="item" style="font:bold 32px sans-serif">X</p>';
        $flow = Flow::read($html, new Paper());
        self::assertSame(40, $flow->paper->marginTopPx);
        $box = $flow->marginsFor('', 0)['boxes']['top-left'];
        self::assertSame(Font::CourierBold, $box['font']);
        self::assertSame(12, $box['font-size']);
        [[$line]] = iterator_to_array(TextLayout::pages($flow));
        self::assertSame(Font::Courier, $line->font);
        self::assertSame(20, $line->fontSizePx);
    }

    #[TestWith(['@media screen {p {font:inherit 16px serif}}'])]
    #[TestWith(['p {font:16px/initial serif}'])]
    #[TestWith(['p {font:16px unset}'])]
    #[TestWith(['p {font-family:initial, serif}'])]
    #[TestWith(['p {font-weight:inherit bold}'])]
    #[TestWith(['p {font-size:revert}'])]
    #[TestWith(['@page {font:revert-layer}'])]
    #[TestWith(['@page {@top-left {font:12px inherit}}'])]
    #[TestWith(['@page {@top-left {font-stretch:inherit}}'])]
    public function testInvalidCombinationsAndUnsupportedContextsFail(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p><span>X</span></p>');
    }
}
