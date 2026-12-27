<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Pdf;

final class LchColorTest extends TestCase
{
    #[TestWith(['270'])]
    #[TestWith(['-90deg'])]
    #[TestWith(['300grad'])]
    #[TestWith(['-.25turn'])]
    #[TestWith(['4.71238898038469rad'])]
    #[TestWith(['630deg'])]
    #[TestWith(['10000000000000000000.75turn'])]
    public function testEquivalentAngles(string $angle): void
    {
        self::assertSame('4761e4', Color::parse("oklch(55% 50% $angle)"));
        self::assertSame('2187ed', Color::parse("lch(55 40% $angle)"));
    }

    #[TestWith(['lch(50 50 none)', 'c14e79'])]
    #[TestWith(['LCH(5e1% 50% 20 / 100%)', 'e02451'])]
    #[TestWith(['lch(50 -10 90)', '777777'])]
    #[TestWith(['lch(150 110 60)', 'ffffff'])]
    #[TestWith(['lch(none 110 60)', '000000'])]
    #[TestWith(['oklch(50% .2 0)', 'b4065f'])]
    #[TestWith(['OKLCH(.5 .2 270 / 1)', '3b51d3'])]
    #[TestWith(['oklch(.8 .15 160)', '52db9c'])]
    #[TestWith(['oklch(.55 .15 345)', 'ac4785'])]
    #[TestWith(['oklch(50% -50% 90)', '636363'])]
    #[TestWith(['oklch(.5 none 0)', '636363'])]
    #[TestWith(['oklch(-.5 .5 30)', '000000'])]
    #[TestWith(['oklch(1 .5 30)', 'ffffff'])]
    public function testChromaAndLightness(string $input, string $expected): void
    {
        self::assertSame($expected, Color::parse($input));
    }

    #[TestWith(['lch(50, 30, 0)'])]
    #[TestWith(['lch(50deg 30 0)'])]
    #[TestWith(['lch(0 0 30% / 0)'])]
    #[TestWith(['lch(50 0 30%)'])]
    #[TestWith(['lch(100 0 1e999turn)'])]
    #[TestWith(['oklch(.5 30deg 0)'])]
    #[TestWith(['oklch(1 .2 0%)'])]
    #[TestWith(['oklch(.5 .2 0 / .5)'])]
    #[TestWith(['oklch(.5 .2)'])]
    public function testInvalidPolarColors(string $input): void
    {
        self::assertNull(Color::parsePaint($input));
    }

    public function testExtremeChroma(): void
    {
        self::assertSame(Color::parse('lab(50 0 1e100)'), Color::parse('lch(50 1e100 90)'));
        self::assertSame(Color::parse('oklab(.55 0 1e100)'), Color::parse('oklch(.55 1e100 90)'));
        self::assertNull(Color::parsePaint('lch(50 1e308 0)'));
        self::assertNull(Color::parsePaint('oklch(.55 1e308 90)'));
    }

    public function testPrintedLabel(): void
    {
        $html = '<style>@page {margin:48px; @top-center {content:"Order 17"; color:lch(50% 50% 20)}}'
            .'p {color:oklch(.55 .15 345); background:red; background:lch(50 50 0 / none);'
            .'border:2px solid oklch(55% .2 270)}</style><p>Paid</p>';
        $reference = '<style>@page {margin:48px; @top-center {content:"Order 17"; color:#e02451}}'
            .'p {color:#ac4785; border:2px solid #4761e4}</style><p>Paid</p>';
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    public function testFeatureQueries(): void
    {
        $css = '@supports (color:lch(50 50 0)) and (background:oklch(.8 .15 160)) {'
            .'p {background:light-dark(oklch(.8 .15 160), white); color:contrast-color(lch(50 0 0))}}'
            .'@supports (color:oklch(.5 0 0%)) {p {display:none}}';
        self::assertSame(Pdf::html('<p style="color:black; background:#52db9c">X</p>')->output(),
            Pdf::html('<style>'.$css.'</style><p>X</p>')->output());
    }
}
