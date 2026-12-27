<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class DecorationOpacityTest extends PaginationTestCase
{
    public function testEachBackdropShowsThroughTheSameUnderline(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/decoration-opacity-print.html');
        self::assertIsString($html);
        $bytes = Pdf::html($html)->output();
        self::assertSame(1, substr_count($bytes, '/A66 << /CA 0.400000 /ca 0.400000 >>'));
        self::assertSame(2, substr_count($bytes, '/A66 gs'));
    }

    #[TestWith(['rgba(255,0,0,.5)', '#ff000080'])]
    #[TestWith(['rgb(100% 0% 0% / 50%)', '#ff000080'])]
    #[TestWith(['hsl(0 100% 50% / .5)', '#ff000080'])]
    #[TestWith(['hsla(0,100%,50%,.5)', '#ff000080'])]
    #[TestWith(['hwb(0 0% 0% / 5e-1)', '#ff000080'])]
    #[TestWith(['color(srgb 1 0 0 / 50%)', '#ff000080'])]
    #[TestWith(['lab(0% 0 0 / 50%)', '#00000080'])]
    #[TestWith(['oklch(0% 0 0 / 50%)', '#00000080'])]
    #[TestWith(['#639E', '#663399ee'])]
    public function testEquivalentAlphaValuesProduceIdenticalPdfs(string $value, string $hex): void
    {
        $html = '<p style="text-decoration:underline %s">ABC</p>';
        self::assertSame(Pdf::html(sprintf($html, $hex))->output(), Pdf::html(sprintf($html, $value))->output());
    }

    #[TestWith(['solid', 1])]
    #[TestWith(['double', 2])]
    #[TestWith(['dotted', 1])]
    #[TestWith(['dashed', 1])]
    #[TestWith(['wavy', 1])]
    public function testEveryDecorationStyleUsesTheSameOpacity(string $style, int $copies): void
    {
        $rule = 'text-decoration:underline overline line-through '.$style.' #1234';
        $bytes = Pdf::html('<span style="'.$rule.'">A</span>')->output();
        self::assertSame(1, substr_count($bytes, '/A44 << /CA 0.266667 /ca 0.266667 >>'));
        self::assertSame(3 * $copies, substr_count($bytes, '/A44 gs'));
        self::assertSame(3 * $copies, substr_count($bytes, '0.066667 0.133333 0.200000 '));
    }

    public function testTheGraphicsStateEndsBeforeTheNextTextRun(): void
    {
        $html = '<p style="text-decoration:underline #f008">A</p><p style="text-decoration:line-through dotted #00f8">B</p>';
        $bytes = Pdf::html($html)->output();
        self::assertStringContainsString("Q\nEMC\nQ\n/P << /MCID 0 >> BDC", $bytes);
        self::assertStringContainsString("ET\nEMC\nq\n/A88 gs\n/Artifact BMC", $bytes);
        self::assertStringNotContainsString('/ExtGState', Pdf::html('<p>ABC</p>')->output());
    }

    public function testTheBodyAndMarginLabelsShareOpacitySettings(): void
    {
        $html = '<style>@page {margin:36px;@top-center {content:counter(page);text-decoration:overline #ff000066}}'
            .'p+p {break-before:page} i {text-decoration:line-through rgba(255,0,0,.4)}</style><p>A<i>B</i></p><p>C</p>';
        $bytes = Pdf::html($html)->output();
        self::assertSame(1, substr_count($bytes, '/A66 <<'));
        self::assertSame(3, substr_count($bytes, '/A66 gs'));
        self::assertSame(2, substr_count($bytes, '/Type /Pagination'));
    }

    public function testOverlappingWaveCopiesWouldDarkenTheJoin(): void
    {
        $html = '<style>@page {margin:0;size:240px 42px} p {font:20px/32px Courier;'
            .'text-decoration:underline wavy 2px #0008;text-underline-offset:6px}</style><p>'.str_repeat('A', 20).'</p>';
        $bytes = Pdf::html($html)->output();
        self::assertStringNotContainsString('/Wave Do', $bytes);
        self::assertSame(1, substr_count($bytes, ' c S'));
        self::assertStringContainsString('121 2.5 122 .5 123 .5 c S', $bytes);
        self::assertSame(2, substr_count(Pdf::html(str_replace('#0008', 'black', $html))->output(), '/Wave Do'));
    }

    public function testOneShortWaveCanStillReuseTheSharedShape(): void
    {
        $html = '<p style="text-decoration:underline wavy #1234">AB</p><p style="text-decoration:overline wavy">CD</p>';
        $bytes = Pdf::html($html)->output();
        self::assertSame(2, substr_count($bytes, '/Wave Do'));
        self::assertSame(1, substr_count($bytes, '/Subtype /Form'));
        self::assertSame(1, substr_count($bytes, '/A44 gs'));
    }

    #[TestWith(['#f00f', 'red'])]
    #[TestWith(['rgb(255 0 0 / 150%)', 'red'])]
    #[TestWith(['rgb(255 0 0 / .99999)', 'red'])]
    #[TestWith(['rgb(255 0 0 / .0001)', 'transparent'])]
    #[TestWith(['rgb(255 0 0 / -1)', 'transparent'])]
    #[TestWith(['rgb(255 0 0 / none)', 'transparent'])]
    public function testFullyOpaqueAndTransparentColorsNeedNoExtraResources(string $color, string $expected): void
    {
        $html = '<p style="text-decoration:underline %s">A</p>';
        $bytes = Pdf::html(sprintf($html, $color))->output();
        self::assertStringNotContainsString('/ExtGState', $bytes);
        self::assertSame(Pdf::html(sprintf($html, $expected))->output(), $bytes);
    }

    #[TestWith(['color:#1234'])]
    #[TestWith(['background-color:rgba(1,2,3,.2)'])]
    #[TestWith(['border:solid #aabbcc01'])]
    #[TestWith(['outline:solid rgb(255 0 0 / 0.4)'])]
    #[TestWith(['text-decoration:underline color-mix(in srgb,red,transparent)'])]
    public function testPartialAlphaStaysLimitedToDecorations(string $style): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="'.$style.'">A</p>');
    }

    #[TestWith(['spelling', '1.000000 0.000000 0.000000'])]
    #[TestWith(['grammar', '0.000000 0.501961 0.000000'])]
    public function testTheTwoUpstreamExamplesKeepTheOriginalErrorColor(string $kind, string $color): void
    {
        $file = __DIR__.'/../proof/wpt/css/css-text-decor/text-decoration-line-'.$kind.'-error-color-001.html';
        $html = file_get_contents($file);
        self::assertIsString($html);
        $bytes = Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman)->output();
        self::assertSame(2, substr_count($bytes, $color.' RG'));
        self::assertStringNotContainsString('/ExtGState', $bytes);
    }

    public function testAChildCanInheritOnlyTheDecorationColor(): void
    {
        $html = '<p style="text-decoration-color:rgba(1,2,3,.2)">A<u style="text-decoration-color:inherit">B</u>C</p>';
        self::assertSame(Pdf::html('<p>A<u style="text-decoration-color:#01020333">B</u>C</p>')->output(),
            Pdf::html($html)->output());
    }

    #[TestWith(['.49999999999999999999999999999', '7f'])]
    #[TestWith(['.5', '80'])]
    #[TestWith(['5e1%', '80'])]
    #[TestWith(['10%', '1a'])]
    #[TestWith(['0.4', '66'])]
    #[TestWith(['.003', '01'])]
    #[TestWith(['.997', 'fe'])]
    public function testAlphaIsRoundedOnceToTheNearestByte(string $alpha, string $hex): void
    {
        $color = 'rgb(0 0 0 / '.$alpha.')';
        self::assertSame('000000'.$hex, Color::parsePaint($color, partial: true));
        self::assertNull(Color::parsePaint($color));
    }

    public function testClippedDecorationsKeepTheirOpacity(): void
    {
        $html = '<style>@page {margin:0;size:100px 80px} p {font:20px/32px Courier;overflow:clip;'
            .'text-decoration:underline 8px #3698;text-underline-offset:6px}</style><p>ABCD</p>';
        $bytes = Pdf::html($html)->output();
        self::assertStringContainsString('/A88 gs', $bytes);
        self::assertStringContainsString('0.00 36.00 36.00 3.00 re f', $bytes);
    }

    public function testFeatureQueriesAcceptPartialDecorationColors(): void
    {
        $query = '@supports (text-decoration:underline #1234) and (text-decoration-color:rgba(1,2,3,.2))';
        $rule = 'p {text-decoration:overline #1234}';
        $html = '<style>%s</style><p>ABC</p>';
        self::assertSame(Pdf::html(sprintf($html, $rule))->output(), Pdf::html(sprintf($html, $query.'{'.$rule.'}'))->output());
    }
}
