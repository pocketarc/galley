<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class BackgroundOpacityTest extends TestCase
{
    #[TestWith(['001'])]
    #[TestWith(['002'])]
    #[TestWith(['003'])]
    public function testEachRgbExamplePaintsTenBackgroundsOnOneSheet(string $number): void
    {
        $file = __DIR__.'/../proof/wpt/css/css-color/background-color-rgb-'.$number.'.html';
        $html = file_get_contents($file);
        self::assertIsString($html);
        $pdf = Pdf::html($html, new Paper(480, 384, 48), Font::TimesRoman);
        self::assertCount(1, $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(10, substr_count($bytes, ' re f'));
        preg_match_all('/\/A([0-9a-f]{2}) gs/', $bytes, $matches);
        self::assertSame(['33', '66', '99', 'cc'], $matches[1]);
    }

    public function testTheSameBlackBackgroundShowsEachColorBehindIt(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/background-opacity-print.html');
        self::assertIsString($html);
        $bytes = Pdf::html($html)->output();
        self::assertSame(2, substr_count($bytes, "/A66 gs\n/Artifact BMC\nq\n0.000000 0.000000 0.000000 rg"));
        self::assertSame(1, substr_count($bytes, '/A66 << /CA 0.400000 /ca 0.400000 >>'));
    }

    #[TestWith(['rgba(0,0,0,.5)', '#00000080'])]
    #[TestWith(['rgb(0 0 0 / .5)', '#00000080'])]
    #[TestWith(['hsl(0 100% 50% / 40%)', '#f006'])]
    #[TestWith(['color(srgb 1 0 0 / 40%)', '#f006'])]
    #[TestWith(['#1231', '#11223311'])]
    #[TestWith(['#123e', '#112233ee'])]
    #[TestWith(['#123456fe', 'rgb(18 52 86 / 99.6%)'])]
    public function testEquivalentBackgroundColorsProduceIdenticalPdfs(string $color, string $equivalent): void
    {
        $short = '<section style="background:'.$color.'">A</section>';
        $long = '<section style="background-color:'.$equivalent.'">A</section>';
        self::assertSame(Pdf::html($long)->output(), Pdf::html($short)->output());
    }

    public function testPageAndMarginBackgroundsRespectTheStackingOrder(): void
    {
        $html = '<style>@page {size:160px 120px;margin:20px;background:#ff08;'
            .'@top-center {content:"";z-index:-1;background-color:#6397}@bottom-center {content:"";background:#0002}}'
            .'body {background:#ff0a} p {background:#00f3}</style><p>A</p>';
        $bytes = Pdf::html($html)->output();
        preg_match_all('/\/A([0-9a-f]{2}) gs/', $bytes, $matches);
        self::assertSame(['88', '77', 'aa', '33', '22'], $matches[1]);
        self::assertStringContainsString("ET\nEMC\nq\n/A22 gs", $bytes);
    }

    public function testAnInheritedBackgroundPaintsAnotherLayer(): void
    {
        $html = '<style>span {background:#1234} b {background-color:inherit}</style><span>A<b>B</b>C</span>';
        $bytes = Pdf::html($html)->output();
        self::assertSame(2, substr_count($bytes, '/A44 gs'));
        self::assertStringContainsString('36.00 742.50 21.60 12.00 re f', $bytes);
        self::assertStringContainsString('43.20 742.50 7.20 12.00 re f', $bytes);
    }

    public function testContentBoxClippingKeepsPaddingClear(): void
    {
        $html = '<style>@page {size:100px 60px;margin:0} p {background:rgb(0 0 0 / .5) content-box;'
            .'padding:4px;border:2px solid red}</style><p>A</p>';
        $bytes = Pdf::html($html)->output();
        self::assertSame(1, substr_count($bytes, '/A80 gs'));
        self::assertStringContainsString('4.50 25.50 66.00 15.00 re f', $bytes);
        self::assertSame(4, substr_count($bytes, '1.000000 0.000000 0.000000 rg'));
    }

    public function testAnInlineHighlightEndsBeforeTheTextIsDrawn(): void
    {
        $bytes = Pdf::html('<mark style="background-color:#fff8">A</mark>B')->output();
        self::assertSame(1, substr_count($bytes, '/A88 gs'));
        self::assertStringContainsString("7.20 12.00 re f\nQ\nEMC\nQ\n/P << /MCID 0 >> BDC\nBT", $bytes);
        self::assertStringContainsString('<4142> Tj', $bytes);
    }

    public function testARepeatedBackgroundSharesOpacityWithTheUnderline(): void
    {
        $html = '<style>@page {margin:24px;@top-center {content:"";background-color:#6398}}'
            .'p+p {break-before:page} p {text-decoration:underline #0008}</style><p>A</p><p>B</p>';
        $bytes = Pdf::html($html)->output();
        self::assertSame(1, substr_count($bytes, '/A88 <<'));
        self::assertSame(4, substr_count($bytes, '/A88 gs'));
    }

    public function testFeatureQueriesAcceptTranslucentBackgrounds(): void
    {
        $query = '@supports (background:#1234 content-box) and (background-color:rgba(1,2,3,.2))';
        $rule = 'p {background-color:rgba(1,2,3,.2)}';
        $html = '<style>%s</style><p>A</p>';
        self::assertSame(Pdf::html(sprintf($html, $rule))->output(), Pdf::html(sprintf($html, $query.'{'.$rule.'}'))->output());
    }

    #[TestWith(['rgb(255 0 0 / 110%)', 'red'])]
    #[TestWith(['rgb(255 0 0 / .9999)', 'red'])]
    #[TestWith(['rgb(255 0 0 / .0001)', 'transparent'])]
    #[TestWith(['rgb(255 0 0 / none)', 'transparent'])]
    public function testOpaqueAndClearBackgroundsNeedNoOpacityResource(string $color, string $expected): void
    {
        $html = '<mark style="background:%s">A</mark>';
        $bytes = Pdf::html(sprintf($html, $color))->output();
        self::assertStringNotContainsString('/ExtGState', $bytes);
        self::assertSame(Pdf::html(sprintf($html, $expected))->output(), $bytes);
    }

    public function testAClippedBackgroundKeepsItsOpacityAcrossPages(): void
    {
        $html = '<style>@page {size:120px 40px;margin:0} p {font:16px/20px Courier;'
            .'background:#0008 content-box;padding:0 4px}</style><p>A<br>B<br>C</p>';
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(2, substr_count($bytes, '/A88 gs'));
        self::assertStringContainsString('3.00 0.00 84.00 30.00 re f', $bytes);
        self::assertStringContainsString('3.00 15.00 84.00 15.00 re f', $bytes);
    }
}
