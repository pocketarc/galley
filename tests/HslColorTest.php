<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Pdf;

final class HslColorTest extends TestCase
{
    #[TestWith(['hsl(270 50% 40%)', '663399'])]
    #[TestWith(['HSLA(-90DEG,50%,40%,100%)', '663399'])]
    #[TestWith(['hsl(-.25turn 50 40%/1)', '663399'])]
    #[TestWith(['hsl(700grad 50% 40)', '663399'])]
    #[TestWith(['hsla(4.71238898038469rad 50 40 / 200%)', '663399'])]
    #[TestWith(["hsl(\f+2.7e2deg\t5E1% 4e1\r\n/10e-1)", '663399'])]
    #[TestWith(['hsl(-540 100 50)', '00ffff'])]
    #[TestWith(['hsl(720, 100%, 50%)', 'ff0000'])]
    #[TestWith(['hsl(1e16rad 100 50)', '00ff25'])]
    #[TestWith(['hsl(-1e16rad 100 50)', '0025ff'])]
    #[TestWith(['hsla(1e20rad, 100%, 50%, 1)', 'ff00ab'])]
    #[TestWith(['hsl(90 50 50)', '80bf40'])]
    #[TestWith(['hsl(0 75 40)', 'b31a1a'])]
    #[TestWith(['hsl(4 100 25)', '800900'])]
    #[TestWith(['hsl(.7turn 100% 25%)', '1a0080'])]
    #[TestWith(['hsl(-.3turn 100% 25%)', '1a0080'])]
    #[TestWith(['hsl(107e-1turn 100% 25%)', '1a0080'])]
    #[TestWith(['hsl(999999.7turn 100% 25%)', '1a0080'])]
    #[TestWith(['hsl(0.69999999999turn 100% 25%)', '190080'])]
    #[TestWith(['hsl(10000000000000000280grad 100% 25%)', '1a0080'])]
    #[TestWith(['hsl(0 100 95)', 'ffe6e6'])]
    #[TestWith(['hsl(0 1e-999 50)', '807f7f'])]
    #[TestWith(['hsl(0 -1e-999 50)', '808080'])]
    #[TestWith(['hsl(330.00000000000000000000000000000000000000000001deg 100 50)', 'ff007f'])]
    #[TestWith(['hsl(0 100% 2.4999999999999999999e1%)', '7f0000'])]
    #[TestWith(['hsla(NONE 100 50/1)', 'ff0000'])]
    #[TestWith(['hsl(240, -50%, 60%)', '999999'])]
    #[TestWith(['hsl(0 0 49.999999999999999999%)', '7f7f7f'])]
    #[TestWith(['hsla(120 none 49.999999999999999999)', '7f7f7f'])]
    #[TestWith(['hsl(60 5701% 100.96%)', '8fa5ff'])]
    #[TestWith(['hsl(240 7176% -0.85%)', '889700'])]
    #[TestWith(['hsl(120 140% 50%)', 'e8ffe4'])]
    #[TestWith(['hsl(0 1e140 50)', '000000'])]
    #[TestWith(['hsl(120 1e140 50)', 'ffffff'])]
    #[TestWith(['hsl(0 1e308 50)', '000000'])]
    #[TestWith(['hsl(120 1e308 50)', 'ffffff'])]
    #[TestWith(['hsl(180 100 -1e308)', '000000'])]
    #[TestWith(['hsl(240 10 1e308)', 'ffffff'])]
    #[TestWith(['color(srgb 1e200 0 0)', 'ffffff'])]
    #[TestWith(['color(srgb -1e308 .04 .5)', '000000'])]
    #[TestWith(['COLOR(SRGB 4e-1 20% .6 / 1)', '663399'])]
    #[TestWith(['color(srgb none 50% none)', '008000'])]
    #[TestWith(['color(srgb 0.499999999999999999 49.999999999999999999% .5)', '7f7f80'])]
    #[TestWith(['color(srgb 1.1 .4 .2)', 'ff754d'])]
    #[TestWith(['color(srgb .5 1.00001 .2)', '80ff33'])]
    #[TestWith(['color(srgb 0 0 1.2)', '0443ff'])]
    #[TestWith(['color(srgb 1.2 .25 .75)', 'ff7ebc'])]
    public function testOpaqueColorsResolveToSrgbBytes(string $input, string $hex): void
    {
        self::assertSame($hex, Color::parse($input));
    }

    #[TestWith(['hsl(0 100% 24.999999999999999999%)', '.49999999999999999998 0 0', '7f0000'])]
    #[TestWith(['hsl(120 100% 25%)', '0 .5 0', '008000'])]
    #[TestWith(['hsl(240 100% 25.000000000000000001%)', '0 0 .50000000000000000002', '000080'])]
    #[TestWith(['hsl(0 100% 74.999999999999999999%)', '1 .49999999999999999998 .49999999999999999998', 'ff7f7f'])]
    #[TestWith(['hsl(0 99.999999999999999999% 25%)', '.4999999999999999999975 0 0', '7f0000'])]
    #[TestWith(['hsl(29.999999999999999999 100% 50%)', '1 .49999999999999999998 0', 'ff7f00'])]
    #[TestWith(['hsl(30 100% 50%)', '1 .5 0', 'ff8000'])]
    public function testHslAndSrgbRoundAtTheSameBoundary(string $hsl, string $srgb, string $hex): void
    {
        self::assertSame($hex, Color::parse('color(srgb '.$srgb.')'));
        self::assertSame($hex, Color::parse($hsl));
    }

    #[TestWith(['hsl(240 5e18 99.999999999999999)', '.49999999999999999 .49999999999999999 1.49999999999999999', '94a6ff'])]
    #[TestWith(['hsla(60deg, 1.5e19%, 100.000000000000001%, 1)', '-.49999999999999999 -.49999999999999999 2.50000000000000001', '97caff'])]
    #[TestWith(['hsl(0 5e18% 99999999999999999e-15%)', '1.49999999999999999 .49999999999999999 .49999999999999999', 'ffd8d3'])]
    #[TestWith(['hsl(240 5e18 100)', '1 1 1', 'ffffff'])]
    public function testHighSaturationPreservesSmallLightnessDifferences(string $hsl, string $srgb, string $hex): void
    {
        $reference = 'color(srgb '.$srgb.')';
        self::assertSame($hex, Color::parse($reference));
        self::assertSame($hex, Color::parse($hsl));
        $render = static fn (string $color) => Pdf::html('<p style="background:'.$color.'">Order 17</p>')->output();
        self::assertSame($render($reference), $render($hsl));
    }

    public function testSaturationCanMagnifyDigitsBeyondTheRoundingPrecision(): void
    {
        foreach ([36, 37, 60, 300] as $places) {
            $saturation = '5e'.($places + 3);
            $lightness = '99.'.str_repeat('9', $places);
            self::assertSame('94a6ff', Color::parse("hsl(240 $saturation $lightness)"), $lightness);
        }
    }

    #[TestWith(['.499999999999999999 1.00001 .2', '7fff33'])]
    #[TestWith(['-0.00001 49.999999999999999999% .5', '007f80'])]
    #[TestWith(['1.00001 none 499999999999999999e-18', 'ff007f'])]
    public function testClippingPreservesThePrecisionOfOtherChannels(string $channels, string $hex): void
    {
        self::assertSame($hex, Color::parse('color(srgb '.$channels.')'));
    }

    public function testExponentsCanCancelThousandsOfZerosBeforeGamutMapping(): void
    {
        $zeros = str_repeat('0', 20000);
        self::assertSame('ff8000', Color::parse("hsl(.{$zeros}3e20002 100 50)"));
        self::assertSame('008000', Color::parse("hsl(120 .{$zeros}1e20003 25)"));
        self::assertSame('ff7ebc', Color::parse("color(srgb .{$zeros}12e20001 .25 .75)"));
        self::assertSame('ff7ebc', Color::parse("color(srgb 12{$zeros}e-20001 .25 .75)"));
    }

    public function testAnExtremeNegativeExponentKeepsTheHueNearZero(): void
    {
        $exponent = str_repeat('9', 1000);
        self::assertSame('800000', Color::parse("hsl(180e-$exponent 100 25)"));
        self::assertSame('800000', Color::parse("hsl(180e-{$exponent}grad 100 25)"));
    }

    public function testPrecisionSurvivesConversionToPdf(): void
    {
        $render = static fn (string $a, string $b, string $c) => Pdf::html(
            '<style>p {color:'.$a.'; background:'.$b.'; border:1px solid '.$c.'}</style><p>Order 17</p>'
        )->output();
        self::assertSame(
            $render('#00ff25', '#7f0000', '#7fff33'),
            $render(
                'hsl(1e16rad 100 50)',
                'hsl(0 100% 24.999999999999999999%)',
                'color(srgb .499999999999999999 1.00001 .2)',
            ),
        );
    }

    public function testHslAndSrgbMatchHexInTextBoxesAndPageLabels(): void
    {
        $html = '<style>@page {color:hsl(270 50% 40%); @top-center {content:"A"}'
            .' @bottom-center {content:"B"; color:color(srgb .2 .4 .6)}}'
            .'html {color:hsla(-90deg,50%,40%,1)} body {background:hsl(none 0 100)}'
            .'div {border:1px solid currentColor}</style>'
            .'<div><p style="background:color(srgb 1 1 0);border:hsl(120/**/100% 25%)solid 2px">X</p></div>';
        $hex = '<style>@page {color:#639; @top-center {content:"A"} @bottom-center {content:"B";color:#369}}'
            .'html {color:#639} body {background:white} div {border:1px solid #639}</style>'
            .'<div><p style="background:#ff0;border:2px solid #008000">X</p></div>';
        self::assertSame(Pdf::html($hex)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['hsl(0 0% 0% / .999999999999999999)'])]
    #[TestWith(['hsla(1, 0%, 0%, 99.999999999999999999%)'])]
    #[TestWith(['hsl(0 0 0 / none)'])]
    #[TestWith(['hsla(0 0 0 / 1 / 1)'])]
    #[TestWith(['hsl(120deg, 100%, 25% / 1)'])]
    #[TestWith(['hsl(1 turn 0 0)'])]
    #[TestWith(['hsl(100% 0 0)'])]
    #[TestWith(['hsl(0 10deg 0)'])]
    #[TestWith(['hsl(0 1. 0)'])]
    #[TestWith(['hsl(0 1 50%%)'])]
    #[TestWith(['hsl(0 1 50e+)'])]
    #[TestWith(['hsl(1e999deg 0 0)'])]
    #[TestWith(['hsl(0 1e300 1e300)'])]
    #[TestWith(['color(srgb 0 0 0 / 0.5)'])]
    #[TestWith(['color(srgb 1e999 0 0)'])]
    #[TestWith(['color(srgb 1 50 0deg)'])]
    #[TestWith(['color(srgb 1, 1, 1)'])]
    #[TestWith(['color(srgb1 0 0)'])]
    #[TestWith(['color(srgb-linear 1 0 0deg)'])]
    #[TestWith(['color(display-p3 0 0 0deg)'])]
    public function testUnsupportedColorsFailInInactiveStyles(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">p {color:'.$input.'}</style>X');
    }
}
