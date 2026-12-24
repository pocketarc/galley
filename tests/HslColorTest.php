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
    #[TestWith(['hsla(NONE 100 50/1)', 'ff0000'])]
    #[TestWith(['hsl(240, -50%, 60%)', '999999'])]
    #[TestWith(['hsl(0 0 49.999999999999999999%)', '7f7f7f'])]
    #[TestWith(['hsla(120 none 49.999999999999999999)', '7f7f7f'])]
    #[TestWith(['hsl(60 5701% 100.96%)', '8fa5ff'])]
    #[TestWith(['hsl(240 7176% -0.85%)', '889700'])]
    #[TestWith(['hsl(120 140% 50%)', 'e8ffe4'])]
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
    #[TestWith(['color(srgb 1e200 0 0)'])]
    #[TestWith(['color(srgb 1 50 0deg)'])]
    #[TestWith(['color(srgb 1, 1, 1)'])]
    #[TestWith(['color(srgb1 0 0)'])]
    #[TestWith(['color(srgb-linear 1 0 0)'])]
    #[TestWith(['color(display-p3 0 0 0)'])]
    public function testUnsupportedColorsFailInInactiveStyles(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">p {color:'.$input.'}</style>X');
    }
}
