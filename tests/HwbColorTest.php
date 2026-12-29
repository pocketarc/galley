<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Pdf;

final class HwbColorTest extends TestCase
{
    #[TestWith(['hwb(270 20% 40%)', '663399'])]
    #[TestWith(['HWB(-90DEG 20 40%/1)', '663399'])]
    #[TestWith(['hwb(700grad 20% 40 / 100%)', '663399'])]
    #[TestWith(["hwb(\f-.25turn\t2E1 4e1%\r\n/ +10e-1)", '663399'])]
    #[TestWith(['hwb(4.71238898038469rad 20 40 / 200%)', '663399'])]
    #[TestWith(['hwb(1e16rad none 0)', '00ff25'])]
    #[TestWith(['hwb(-1e16rad 0 none)', '0025ff'])]
    #[TestWith(['hwb(150 20% 10%)', '33e68c'])]
    #[TestWith(['hwb(none 20 10 / 2)', 'e63333'])]
    #[TestWith(['hwb(120 -20% -20%)', 'e8ffe4'])]
    #[TestWith(['hwb(120 80 -5)', 'd9ffd9'])]
    #[TestWith(['hwb(120 -5 80)', '003300'])]
    #[TestWith(['hwb(30 100 1)', 'fcfcfc'])]
    #[TestWith(['hwb(30 1 100)', '030303'])]
    #[TestWith(['hwb(320deg 30% 40%)', '994d80'])]
    #[TestWith(['hwb(320.000000000000000001deg 30% 40%)', '994d7f'])]
    #[TestWith(['hwb(320 29.999999999999999999 40)', '994c7f'])]
    #[TestWith(['hwb(0 49.999999999999999999 50%)', '807f7f'])]
    #[TestWith(['hwb(0 50 50.000000000000000001%)', '7f7f7f'])]
    #[TestWith(['hwb(0 50.000000000000000001% 50)', '808080'])]
    #[TestWith(['hwb(240 40 80)', '555555'])]
    #[TestWith(['hwb(45 8e307 1.6e308)', '555555'])]
    #[TestWith(['hwb(180 1e308 1e308)', '808080'])]
    #[TestWith(['hwb(180 9.999999999999999999e307 1e308)', '7f7f7f'])]
    #[TestWith(['hwb(30 1e-500 1e-400)', 'ff7f00'])]
    #[TestWith(['hwb(30 1e-400 2e-500)', 'ff8000'])]
    #[TestWith(['hwb(30 10e-501 1e-500)', 'ff8000'])]
    #[TestWith(['hwb(30 1e-100000000% 1e-99999999%)', 'ff7f00'])]
    #[TestWith(['hwb(30 2e-100000000% 1e-100000001%)', 'ff8000'])]
    #[TestWith(['hwb(30 1e-0000000000000000000000000500 1e-400)', 'ff7f00'])]
    public function testHwbResolvesToSrgbBytes(string $value, string $expected): void
    {
        self::assertSame($expected, Color::parse($value));
    }

    #[TestWith(['hwb(0 -1e120 0)', '000000'])]
    #[TestWith(['hwb(0 0 -1e120)', 'ffffff'])]
    #[TestWith(['hwb(0 -1e140 0)', '000000'])]
    #[TestWith(['hwb(0 0 -1e140)', 'ffffff'])]
    #[TestWith(['hwb(180 -1e308% 0)', '000000'])]
    #[TestWith(['hwb(240 0 -1e308%)', 'ffffff'])]
    #[TestWith(['hwb(0 -1e308 -1e308)', '000000'])]
    #[TestWith(['hwb(120 -1e308 -1e308)', 'ffffff'])]
    public function testLargeNegativeAmountsMapToBlackOrWhite(string $color, string $hex): void
    {
        self::assertSame($hex, Color::parse($color));
        $render = static fn (string $value) => Pdf::html('<p style="color:'.$value.'">Order 17</p>')->output();
        self::assertSame($render('#'.$hex), $render($color));
    }

    public function testOppositeHwbComponentsClipEvenWhenTheirSumLosesPrecision(): void
    {
        $render = static fn (string $color) => Pdf::html('<p style="color:'.$color.'">Order 17</p>')->output();
        $negative = '-'.str_repeat('9', 138).'00';
        foreach ([$negative, '-1e140', '-1e308'] as $amount) {
            $white = "hwb(0 1e140 $amount)";
            $black = "hwb(240 $amount 1e140)";
            self::assertSame('ffffff', Color::parse($white));
            self::assertSame('000000', Color::parse($black));
            self::assertSame($render('#fff'), $render($white));
            self::assertSame($render('#000'), $render($black));
        }
    }

    public function testSmallDifferencesBetweenWhiteAndBlackSurviveRounding(): void
    {
        foreach ([36, 60, 300, 1000] as $places) {
            $zeros = str_repeat('0', $places);
            $white = '50.'.$zeros.'1';
            $black = '50.'.$zeros.'2';
            self::assertSame('7f7f7f', Color::parse("hwb(0 $white $black)"));
            self::assertSame('808080', Color::parse("hwb(0 $black $white)"));
            self::assertSame('cc7f33', Color::parse("hwb(30 20.{$zeros}1 20.{$zeros}2)"));
        }
    }

    public function testHueAndBlacknessCanChangeTheSameByteInOppositeDirections(): void
    {
        foreach ([39, 60, 300, 1000] as $places) {
            $zeros = str_repeat('0', $places);
            self::assertSame('cc7f33', Color::parse("hwb(30.{$zeros}1 20 20.{$zeros}9)"));
            self::assertSame('cc7f33', Color::parse("hwb(390.{$zeros}1deg 20 20.{$zeros}2)"));
            self::assertSame('cc8033', Color::parse("hwb(-330.{$zeros}1deg 20.{$zeros}9 20)"));
            self::assertSame('80cc33', Color::parse("hwb(100.{$zeros}1grad 20.{$zeros}9 20)"));
            self::assertSame('80cc33', Color::parse("hwb(.25{$zeros}1turn 20.{$zeros}9 20)"));
        }
    }

    public function testDenseDecimalsAtThePrecisionLimit(): void
    {
        $digits = str_repeat('0', 14).str_repeat('7', 1008);
        self::assertSame('cc8033', Color::parse("hwb(30.$digits 20.$digits 20)"));
        self::assertSame('7fcc33', Color::parse("hwb(90.{$digits}deg 20 20.$digits%)"));
        self::assertSame('cc8033', Color::parse("hwb(0030.{$digits}00deg 2.0{$digits}e1% 20)"));

        self::assertNull(Color::parse("hwb(30.{$digits}1 20.$digits 20)"));
        self::assertNull(Color::parse("hwb(30.$digits 20.{$digits}1% 20)"));
        self::assertNull(Color::parse("hwb(none 0 2.0{$digits}1e1)"));
        self::assertNull(Color::parse("hwb(30.{$digits}1 100 100)"));

        $dense = str_repeat('0', 14).str_repeat('7', 6000);
        self::assertNull(Color::parse("hwb(30.$dense 20.$dense 20)"));
    }

    public function testPaddingWithZerosDoesNotChangeHwbPrecision(): void
    {
        $zeros = str_repeat('0', 6000);
        self::assertSame('cc8033', Color::parse("hwb(30.{$zeros} 20.{$zeros} 20)"));
        self::assertSame('ff7f00', Color::parse("hwb(30 .{$zeros}1 .{$zeros}2)"));
    }

    public function testExponentsCanCancelThousandsOfZerosInAnyChannel(): void
    {
        $zeros = str_repeat('0', 20000);
        foreach ([".{$zeros}3e20002", "3{$zeros}E-19999"] as $thirty) {
            self::assertSame('ff8000', Color::parse("hwb($thirty 0 0)"));
            self::assertSame('ff0080', Color::parse("hwb(-{$thirty}deg 0 0)"));
            self::assertSame('a500ff', Color::parse("hwb({$thirty}rad 0 0)"));
            self::assertSame('ff4d4d', Color::parse("hwb(0 $thirty 0)"));
            self::assertSame('b30000', Color::parse("hwb(0 0 $thirty%)"));
            self::assertSame('4d4d4d', Color::parse("hwb(0 $thirty% 70)"));
        }
        self::assertSame('33ff00', Color::parse("hwb(3{$zeros}e-20001turn 0 0)"));
        self::assertSame('00ff00', Color::parse("hwb(.{$zeros}3e20308 0 0)"));
        self::assertNull(Color::parse("hwb(.{$zeros}3e20309 0 0)"));
        self::assertSame('ff0000', Color::parse("hwb(0e999999 0 0)"));
    }

    public function testNegativeExponentsAtTheIndexLimit(): void
    {
        $limit = intdiv(PHP_INT_MAX, 2);
        $outside = $limit + 1;
        $inside = $limit - 1;
        self::assertSame('ff7f00', Color::parse("hwb(30 1e-$limit 1e-$inside)"));
        self::assertSame('ff8000', Color::parse("hwb(30 10e-$limit 1e-$inside)"));
        self::assertNull(Color::parse("hwb(1e-$outside 20 40)"));
        self::assertNull(Color::parse("hwb(30 0 1e-$outside)"));
        $exponent = str_repeat('9', 1000);
        self::assertNull(Color::parse("hwb(30 1e-$exponent 1e-400)"));
    }

    public function testHwbMatchesHexOnThePageAndInTheBody(): void
    {
        $html = '<style>@page {color:hwb(270 20% 40%); @top-center {content:"A"}'
            .' background:hwb(0 100 0); border:1px solid currentColor; outline:2px solid hwb(120 0 50)}'
            .'body {color:hwb(0 50 50.000000000000000001%); background:hwb(120 70 60)}'
            .'p {border:hwb(320deg/**/30% 40%)solid 2px}</style><p style="background:hwb(120 20% 30%)">X</p>';
        $hex = '<style>@page {color:#639; @top-center {content:"A"}'
            .' background:#fff; border:1px solid #639; outline:2px solid #008000}'
            .'body {color:#7f7f7f; background:#898989}'
            .'p {border:2px solid #994d80}</style><p style="background:#33b333">X</p>';
        self::assertSame(Pdf::html($hex)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['hwba(120 30% 50% / 1)'])]
    #[TestWith(['hwb(120, 30%, 50%, 1)'])]
    #[TestWith(['hwb(120 30% 50% / none)'])]
    #[TestWith(['hwb(120 30% 50% / 99.999999999999999999%)'])]
    #[TestWith(['hwb(120 30% 50% / .999999999999999999)'])]
    #[TestWith(['hwb(120 30 50 / 1 / 1)'])]
    #[TestWith(['hwb(120% 30 50)'])]
    #[TestWith(['hwb(120 30deg 50)'])]
    #[TestWith(['hwb(120 30 50turn)'])]
    #[TestWith(['hwb(120 30 50 1)'])]
    #[TestWith(['hwb(120 30)'])]
    #[TestWith(['hwb(1e999 100% 100%)'])]
    #[TestWith(['hwb(from red h w b)'])]
    public function testUnsupportedHwbFailsEvenInInactiveStyles(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">p {color:'.$value.'}</style>X');
    }
}
