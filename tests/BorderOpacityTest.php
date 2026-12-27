<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\BorderGroup;
use PocketArc\Galley\Layout\Clip;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class BorderOpacityTest extends PaginationTestCase
{
    public function testBackgroundClippingChangesTheColorBeneathTheBorder(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/border-opacity-print.html');
        self::assertIsString($html);
        $bytes = Pdf::html($html)->output();
        self::assertSame(8, substr_count($bytes, '/A66 gs'));
        self::assertStringContainsString('0.00 36.00 108.00 36.00 re f', $bytes);
        self::assertStringContainsString('4.50 4.50 99.00 27.00 re f', $bytes);
        self::assertStringNotContainsString('/Subtype /Form', $bytes);
    }

    #[TestWith(['border: solid 2px #1231', '#11223311'])]
    #[TestWith(['border: solid 2px #123e', '#112233ee'])]
    #[TestWith(['border: solid 2px #123456fe', 'rgb(18 52 86 / 99.6%)'])]
    #[TestWith(['border:2px solid #aabbcc01', 'rgb(170 187 204 / 0.004)'])]
    #[TestWith(['border:2px solid #f00a', '#ff0000aa'])]
    #[TestWith(['border:2px solid; border-block-color:#0008; border-inline-color:#0008', '#00000088'])]
    public function testShorthandAndLonghandColorsProduceTheSameBorder(string $css, string $color): void
    {
        $expected = '<p style="border:solid 2px;border-color:'.$color.'">A</p>';
        self::assertSame(Pdf::html($expected)->output(), Pdf::html('<p style="'.$css.'">A</p>')->output());
    }

    public function testPageAndMarginBordersKeepTextOpaque(): void
    {
        $html = '<style>@page {size:144px 96px;margin:24px;border:3px solid #fff1;'
            .'@top-center {content:"A";border:2px solid #f00a}}</style>A';
        $bytes = Pdf::html($html)->output();
        self::assertSame(1, substr_count($bytes, '/A11 gs'));
        self::assertSame(4, substr_count($bytes, '/Aaa gs'));
        self::assertStringContainsString("Q\nEMC\nQ\n/P << /MCID 0 >> BDC", $bytes);
        self::assertStringContainsString("Q\nEMC\nQ\n/Artifact << /Type /Pagination >> BDC", $bytes);
        self::assertSame(2, substr_count($bytes, '<41> Tj'));
    }

    #[TestWith(['solid'])]
    #[TestWith(['double'])]
    #[TestWith(['dotted'])]
    #[TestWith(['dashed'])]
    #[TestWith(['ridge'])]
    #[TestWith(['groove'])]
    #[TestWith(['inset'])]
    #[TestWith(['outset'])]
    public function testAllBorderStylesKeepTheirAlphaChannel(string $style): void
    {
        foreach (['p', '@page', '@page { @top-center'] as $target) {
            $box = $target === '@page { @top-center';
            $html = '<style>@page {margin:48px}'.$target.' {border:4px '.$style.' rgba(0,0,0,.2);'
                .($box ? 'content:""}' : '').'}</style><p>A</p>';
            $bytes = Pdf::html($html)->output();
            self::assertSame(1, substr_count($bytes, '/A33 << /CA 0.200000 /ca 0.200000 >>'));
            self::assertStringContainsString('/A33 gs', $bytes);
            self::assertSame(Pdf::html(str_replace('rgba(0,0,0,.2)', '#0003', $html))->output(), $bytes);
        }
    }

    public function testMixedOpacitiesMeetAlongTheCornerDiagonal(): void
    {
        $html = '<style>@page {size:144px 96px;margin:0} p {height:32px;border:8px solid;'
            .'border-color:#0006 #000c}</style><p></p>';
        $bytes = Pdf::html($html)->output();
        self::assertStringContainsString('/S /Transparency /I true /K true', $bytes);
        self::assertSame(2, substr_count($bytes, '/A66 gs'));
        self::assertSame(2, substr_count($bytes, '/Acc gs'));
        self::assertStringContainsString('0.00 36.00 m 6.00 30.00 l 102.00 30.00 l', $bytes);
        self::assertStringContainsString('0.00 36.00 m 6.00 30.00 l 6.00 6.00 l', $bytes);
        $physical = 'border-color:blue rgba(0 0 0 / .5)';
        $logical = 'border-block-color:blue;border-inline-color:#00000080';
        $render = static fn (string $css) => Pdf::html(str_replace('border-color:#0006 #000c', $css, $html))->output();
        self::assertSame($render($physical), $render($logical));
    }

    public function testMatchingShadesShareOneOpacityAtTheCorners(): void
    {
        $bytes = Pdf::html('<p style="border:8px ridge #0006">A</p>')->output();
        self::assertSame(1, substr_count($bytes, '/A66 gs'));
        self::assertSame(1, substr_count($bytes, '/Border0 Do'));
        self::assertSame(4, substr_count($bytes, '0.250980 0.250980 0.250980 rg'));
        self::assertSame(4, substr_count($bytes, '0.000000 0.000000 0.000000 rg'));
        self::assertStringNotContainsString('/K true', $bytes);
    }

    public function testClippingKeepsTheDashPositions(): void
    {
        [$group] = iterator_to_array(BorderGroup::layers(array_fill(0, 4, '00008088'), [4, 4, 4, 4],
            8, 4, 84, 24, array_fill(0, 4, 'dashed')));
        self::assertInstanceOf(BorderGroup::class, $group);
        $clipped = $group->clipped(new Clip(15, 5, 57, 24));
        self::assertNotNull($clipped);
        [$edge] = iterator_to_array($clipped->shapes(100));
        self::assertEquals(new Rectangle('000080', 0, 81, 42, 3), $edge->bounds);
        self::assertEquals(new Rectangle('000080', -7, 80, 84, 4), $edge->pattern->bounds);
        self::assertNull($clipped->clipped(new Clip(0, 0, 5, 5)));
    }

    public function testTwoFragmentsKeepTheirSideBorders(): void
    {
        $html = '<style>@page {size:60px 26px;margin:0} p {border:6px solid #3698}</style><p>ABCDEFGHIJ</p>';
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(6, substr_count($bytes, '/A88 gs'));
        self::assertStringContainsString('4.50 4.50 Tm <4142434445> Tj', $bytes);
        self::assertStringContainsString('4.50 9.00 Tm <464748494a> Tj', $bytes);
    }

    public function testFeatureQueriesAcceptPartialBorderColors(): void
    {
        $query = '@supports (border:solid #fff1) and (border-top-color:rgba(0,0,0,.2))';
        $rule = 'p {border:solid #fff1; border-top-color:rgba(0,0,0,.2)}';
        $html = '<style>%s</style><p>A</p>';
        self::assertSame(Pdf::html(sprintf($html, $rule))->output(), Pdf::html(sprintf($html, $query.'{'.$rule.'}'))->output());
    }

    #[TestWith(['rgb(255 0 0 / 0.001)', 'transparent'])]
    #[TestWith(['#f00f', 'red'])]
    #[TestWith(['rgb(255 0 0 / 100%)', 'red'])]
    public function testOpaqueAndTransparentBordersNeedNoExtraResources(string $color, string $expected): void
    {
        $html = '<p style="border:4px solid; border-color:%s">A</p>';
        $bytes = Pdf::html(sprintf($html, $color))->output();
        self::assertStringNotContainsString('/ExtGState', $bytes);
        self::assertStringNotContainsString('/Subtype /Form', $bytes);
        self::assertSame(Pdf::html(sprintf($html, $expected))->output(), $bytes);
    }

    public function testComputedBorderColorsMatchTheUpstreamExamples(): void
    {
        $source = file_get_contents(__DIR__.'/../proof/wpt/css/css-borders/parsing/border-color-computed.html');
        self::assertIsString($source);
        self::assertSame(8, preg_match_all('/test_computed_value\("([^"]+)", "([^"]+)", ([^)]+)\)/', $source, $cases, PREG_SET_ORDER));
        $values = ['red' => 'ff0000', 'yellow' => 'ffff00', 'green' => '008000', 'blue' => '0000ff', 'currentColor' => '00ff00'];
        foreach ($cases as [, $name, $value, $expression]) {
            $html = '<style>@page {color:lime;border:solid;'.$name.':'.$value.'}</style>A';
            $colors = Flow::read($html, new Paper())->pageBorderColorsFor('', 0);
            $expected = array_map(static fn (string $key) => $values[$key], explode(' + " " + ', $expression));
            if ($name === 'border-color') {
                self::assertSame([$expected[0], $expected[1] ?? $expected[0], $expected[2] ?? $expected[0],
                    $expected[3] ?? $expected[1] ?? $expected[0]], $colors);
            } else {
                $sides = ['border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color'];
                self::assertSame($expected[0], array_combine($sides, $colors)[$name]);
            }
        }
    }

    public function testARepeatedBorderSharesItsShapeWithAnotherBlock(): void
    {
        $html = '<style>@page {size:144px 96px;margin:0}p {height:32px;border:8px ridge #0006}'
            .'p+p {border-color:#000c}</style><p></p><p></p>';
        $bytes = Pdf::html($html)->output();
        self::assertSame(1, substr_count($bytes, '/Subtype /Form'));
        self::assertSame(2, substr_count($bytes, '/Border0 Do'));
        self::assertSame(1, substr_count($bytes, '/A66 gs'));
        self::assertSame(1, substr_count($bytes, '/Acc gs'));
    }
}
