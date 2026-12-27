<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Pdf;

final class OutlineOpacityTest extends TestCase
{
    public function testTheTwoOutlinesShareOneOpacitySetting(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/outline-opacity-print.html');
        self::assertIsString($html);
        $bytes = Pdf::html($html)->output();
        self::assertSame(2, substr_count($bytes, '/A66 gs'));
        self::assertSame(1, substr_count($bytes, '/A66 << /CA 0.400000 /ca 0.400000 >>'));
        self::assertStringNotContainsString('/Subtype /Form', $bytes);
    }

    #[TestWith(['solid'])]
    #[TestWith(['auto'])]
    #[TestWith(['double'])]
    #[TestWith(['dotted'])]
    #[TestWith(['dashed'])]
    #[TestWith(['ridge'])]
    #[TestWith(['groove'])]
    #[TestWith(['inset'])]
    #[TestWith(['outset'])]
    public function testEveryOutlineStyleAcceptsAnAlphaChannel(string $style): void
    {
        $html = '<p style="outline:4px '.$style.' rgba(10, 20, 30, 0.4)">A</p>';
        $longhand = '<p style="outline:4px '.$style.';outline-color:#0a141e66">A</p>';
        $bytes = Pdf::html($html)->output();
        self::assertSame(Pdf::html($longhand)->output(), $bytes);
        self::assertSame(1, substr_count($bytes, '/A66 gs'));
        if ($style === 'dotted' || $style === 'dashed') {
            self::assertSame(4, substr_count($bytes, '0.039216 0.078431 0.117647 RG'));
        }
    }

    public function testThePageAndBothMarginLayersKeepTheirOwnOpacity(): void
    {
        $html = '<style>@page {margin:40px;outline:solid;outline-color:#0001;'
            .'@top-center {content:"";z-index:-1;outline:2px solid #0002;outline-offset:inset}'
            .'@bottom-center {content:"";outline:solid #0003;outline-offset:inset}}'
            .'p {outline:solid #0004}</style><p>X</p>';
        $bytes = Pdf::html($html)->output();
        preg_match_all('/\/A([0-9a-f]{2}) gs/', $bytes, $matches);
        self::assertSame(['22', '44', '11', '33'], $matches[1]);
        self::assertStringContainsString("ET\nEMC\nq\n/A44 gs", $bytes);
    }

    public function testAnOutlineRestoresOpacityBeforeTheNextOutline(): void
    {
        $html = '<style>p {outline:solid rgb(255 0 0 / 0.4)} p+p {outline:solid blue}</style><p>A</p><p>B</p>';
        $bytes = Pdf::html($html)->output();
        self::assertSame(1, substr_count($bytes, '/A66 gs'));
        self::assertStringContainsString("Q\nEMC\nQ\n/Artifact BMC\nq\n0.000000 0.000000 1.000000 rg", $bytes);
    }

    #[TestWith(['solid'])]
    #[TestWith(['ridge'])]
    #[TestWith(['dashed'])]
    public function testAClippedOutlineNeedsNoOpacityResourceWhenNothingIsVisible(string $style): void
    {
        $html = '<div style="overflow:clip"><p style="outline:%s">A</p></div>';
        self::assertSame(Pdf::html(sprintf($html, 'none'))->output(), Pdf::html(sprintf($html, $style.' #1234'))->output());
    }

    #[TestWith(['ridge'])]
    #[TestWith(['groove'])]
    #[TestWith(['inset'])]
    #[TestWith(['outset'])]
    public function testShadedCornersReceiveOpacityOnlyOnce(string $style): void
    {
        $html = '<style>@page {size:144px 96px;margin:0} p {height:48px;outline:8px '.$style.' #0006;'
            .'outline-offset:inset}</style><p></p>';
        $bytes = Pdf::html($html)->output();
        self::assertSame(1, substr_count($bytes, '/A66 gs'));
        self::assertStringContainsString('/BBox [0 0 108.00 36.00] /Group << /S /Transparency /I true /CS /DeviceRGB >>', $bytes);
        self::assertStringContainsString("1 0 0 1 0.00 36.00 cm\n/Outline0 Do\nEMC\nQ", $bytes);
        self::assertStringContainsString('0.250980 0.250980 0.250980 rg', $bytes);
        self::assertStringContainsString('0.000000 0.000000 0.000000 rg', $bytes);
    }

    public function testRepeatedOutlinesShareTheirShapeAcrossPages(): void
    {
        $html = '<style>@page {size:144px 96px;margin:0} p {height:48px;outline:8px ridge #0006;'
            .'outline-offset:inset} p+p {outline-color:#0008}</style><p></p><p></p><p></p>';
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(1, substr_count($bytes, '/Subtype /Form'));
        self::assertSame(3, substr_count($bytes, '/Outline0 Do'));
        self::assertSame(2, substr_count($bytes, '/A88 gs'));
        self::assertStringContainsString("1 0 0 1 0.00 0.00 cm\n/Outline0 Do", $bytes);
    }

    public function testTheWaveAndOutlineUseSeparateForms(): void
    {
        $html = '<p style="text-decoration:underline wavy;outline:4px groove #3698">AB</p>';
        $bytes = Pdf::html($html)->output();
        self::assertMatchesRegularExpression('/\/XObject << \/Wave \d+ 0 R \/Outline0 \d+ 0 R >>/', $bytes);
        self::assertSame(2, substr_count($bytes, '/Subtype /Form'));
        self::assertSame(1, substr_count($bytes, '/Wave Do'));
        self::assertSame(1, substr_count($bytes, '/Outline0 Do'));
    }

    #[TestWith(['rgb(0 0 0 / .0001)', 'transparent'])]
    #[TestWith(['rgb(0 0 0 / 100%)', 'black'])]
    #[TestWith(['#000f', 'black'])]
    public function testAnOpaqueOrTransparentOutlineNeedsNoExtraResources(string $color, string $expected): void
    {
        $html = '<p style="outline:ridge %s">A</p>';
        $bytes = Pdf::html(sprintf($html, $color))->output();
        self::assertStringNotContainsString('/ExtGState', $bytes);
        self::assertStringNotContainsString('/Subtype /Form', $bytes);
        self::assertSame(Pdf::html(sprintf($html, $expected))->output(), $bytes);
    }

    public function testFeatureQueriesRecognizeTranslucentOutlines(): void
    {
        $query = '@supports (outline-color:#0001) and (outline:3px ridge rgba(10, 20, 30, 0.4))';
        $rule = 'p {outline:solid #0004}';
        $html = '<style>%s</style><p>A</p>';
        self::assertSame(Pdf::html(sprintf($html, $rule))->output(), Pdf::html(sprintf($html, $query.'{'.$rule.'}'))->output());
    }

    public function testAnOutlineCanShareOpacityWithItsBackground(): void
    {
        $bytes = Pdf::html('<p style="background:#0001;outline:solid #eee1">A</p>')->output();
        self::assertSame(1, substr_count($bytes, '/A11 <<'));
        self::assertSame(2, substr_count($bytes, '/A11 gs'));
    }
}
