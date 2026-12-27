<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Pdf;

final class DisplayP3Test extends TestCase
{
    #[TestWith(['1 0 0', 'ff0b0c', 'ff0b0c'])]
    #[TestWith(['0 1 0', '00fb29', '00fb29'])]
    #[TestWith(['0 0 1', '0000ff', '0000ff'])]
    #[TestWith(['.4 6e-1 80% / 1', '559bd1', 'a1cdea'])]
    #[TestWith(['none 30% 10% / 100%', '004d14', '009459'])]
    #[TestWith(['1.1 .2 .1', 'ff624d', 'ff8366'])]
    #[TestWith(['-.1 .6 .4', '009767', '00c3a7'])]
    public function testDisplayP3Colors(string $channels, string $encoded, string $linear): void
    {
        self::assertSame($encoded, Color::parse("COLOR(Display-P3 $channels)"));
        self::assertSame($linear, Color::parse("color(display-p3-linear $channels)"));
    }

    public function testNeutralGrays(): void
    {
        foreach (['', '-linear'] as $suffix) {
            foreach (['.5', '10%', '.499999999999999999', '.21404114048223244', '.21404114048223245'] as $value) {
                $channels = "$value $value $value";
                self::assertSame(Color::parse("color(srgb$suffix $channels)"),
                    Color::parse("color(display-p3$suffix $channels)"));
            }
        }
    }

    #[TestWith(['display-p3'])]
    #[TestWith(['display-p3-linear'])]
    public function testLargeCoordinates(string $space): void
    {
        self::assertSame('ffffff', Color::parse("color($space 1.79e308 0 0)"));
        self::assertSame('000000', Color::parse("color($space -1.79e308 0 0)"));
        self::assertSame('000000', Color::parse("color($space 1.7e308 -1.7e308 0)"));
        self::assertSame('ffffff', Color::parse("color($space -1.7e308 1.7e308 0)"));
        self::assertNull(Color::parsePaint("color($space 1e999 0 0 / none)"));
    }

    #[TestWith(['color(display-p3 1, 0, 0)'])]
    #[TestWith(['color(display-p3-linear 1 0 0 / .5)'])]
    #[TestWith(['color(display-p3-linear 1 0 0 / 1 / 0)'])]
    #[TestWith(['color(display-p30 0 0)'])]
    #[TestWith(['display-p3(1 0 0)'])]
    #[TestWith(['color(display-p3-linear 0 0 0deg / 0)'])]
    public function testInvalidValues(string $input): void
    {
        self::assertNull(Color::parsePaint($input));
    }

    public function testPrintedLabel(): void
    {
        $input = '<style>@page {margin:48px; @top-center {content:"Order 17"; color:color(display-p3 0 1 0)}}'
            .'p {color:color(display-p3-linear .4 .6 .8); border:2px solid color(display-p3 .4 .6 .8)}</style><p>Paid</p>';
        $reference = '<style>@page {margin:48px; @top-center {content:"Order 17"; color:#00fb29}}'
            .'p {color:#a1cdea; border:2px solid #559bd1}</style><p>Paid</p>';
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($input)->output());
    }

    public function testFeatureQueries(): void
    {
        $css = '@supports (color:color(display-p3 0 1 0)) and (background:color(display-p3-linear .4 .6 .8)) {'
            .'p {color:contrast-color(color(display-p3 0 1 0));background:light-dark(color(display-p3-linear .4 .6 .8),red)}}'
            .'@supports (color:color(display-p3 1,0,0)) {p {display:none}}';
        self::assertSame(Pdf::html('<p style="background:#a1cdea;color:black">X</p>')->output(),
            Pdf::html('<style>'.$css.'</style><p>X</p>')->output());
    }
}
