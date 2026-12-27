<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Pdf;

final class RgbColorTest extends TestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/css-color/parsing/';

    public function testLiteralColorsMatchUpstreamRgbValues(): void
    {
        $html = file_get_contents(self::WPT.'color-valid-rgb.html');
        self::assertIsString($html);
        preg_match_all('/^\s*\["(rgba?\([^()]*\))", "rgb\((\d+), (\d+), (\d+)\)"\]/m', $html, $cases, PREG_SET_ORDER);
        self::assertCount(12, $cases);
        foreach ($cases as [, $value, $red, $green, $blue]) {
            self::assertSame(sprintf('%02x%02x%02x', $red, $green, $blue), Color::parse($value), $value);
        }
    }

    public function testInvalidUpstreamColorsAreRejected(): void
    {
        $html = file_get_contents(self::WPT.'color-invalid-rgb.html');
        self::assertIsString($html);
        preg_match_all('/^\s*\["([^"]+)"/m', $html, $cases);
        self::assertCount(30, $cases[1]);
        foreach ($cases[1] as $value) {
            self::assertNull(Color::parse($value), $value);
        }
    }

    public function testOnlyCssWhitespaceSeparatesChannels(): void
    {
        self::assertSame('010203', Color::parse("rgb(\f1\t2\r\n3\f/\f100% )"));
        self::assertSame('010203', Color::parse("rgba(\f1,\t2, 3\r,\n1\f)"));
        self::assertNull(Color::parse("rgb(1\v2 3)"));
        self::assertNull(Color::parse("rgba(1, 2, 3, 1\0)"));
    }

    public function testAnExtremeExponentCannotWrapBackToZero(): void
    {
        $power = str_repeat('9', 1000);
        $zeros = str_repeat('0', 1000);
        self::assertSame('ff000a', Color::parse("rgb(1e$power 255e-$power 1e+{$zeros}1)"));
        self::assertSame('00ff01', Color::parse("rgba(99e-$power%, 1e+$power%, .2%, .1e$power)"));
        self::assertNull(Color::parse("rgb(0 0 0 / 1e-$power)"));
        self::assertNull(Color::parse("rgba(0,0,0,100e-$power%)"));
    }

    #[DataProvider('opaqueColors')]
    public function testChannelsRoundAndClampToBytes(string $value, string $hex): void
    {
        self::assertSame($hex, Color::parse($value));
    }

    public static function opaqueColors(): iterable
    {
        yield ['rgb(102 51 153)', '663399'];
        yield ['rgba(40%, 20%, 60%, 100%)', '663399'];
        yield ['RgBa(102,51,153)', '663399'];
        yield ['RGB(40%,20%,60%,1)', '663399'];
        yield ['rgb(0 50% 0/1)', '008000'];
        yield ['rgb(none NONE none)', '000000'];
        yield ['rgba(20% none 128 / 120%)', '330080'];
        yield ['rgb(-30, +127.5, 300, 1.5)', '0080ff'];
        yield ['rgb(0.49 .5 254.50)', '0001ff'];
        yield ['rgb(10% 30% 90%)', '1a4de6'];
        yield ['rgb(.19607% .19608% 50.2%)', '000180'];
        yield ['rgb(.499999999999999999 49.999999999999999999% 127.499999999999999999)', '007f7f'];
        yield ['rgba(000.001E+5 +1.275e2 1000e-1% / 10E-1)', '6480ff'];
        yield ['rgb(1e2%, 50e0%, .1e3%, +.01e4%)', 'ff80ff'];
        yield ['rgb(1e99999999999999999999 2e-99999999999999999999 -3e1000 / 1e1000)', 'ff0000'];
        yield ['rgb(0e1000 0.0e1000 1000000000000000000000e-21)', '000001'];
    }

    public function testRgbAndHexRenderIdenticalTextBoxesAndPageMargins(): void
    {
        $expected = '<style>@page { color: #008000; @top-left { content: "A" }'
            .' @bottom-left { content: "B"; color: #663399 } }</style>'
            .'<body style="background: #fff"><div style="color: #369; border: 1px solid #369">'
            .'<p style="background: #ddd; border: 2px solid #f00">Text</p></div></body>';
        $pdf = Pdf::html($expected)->output();
        foreach (['2px solid rgb(255 0 0)', 'solid rgba(100%, 0%, 0%, 1) 2px', 'RGB(255 0 0/100%)solid 2px'] as $border) {
            $html = '<style>@page { color: rgb(0 50% 0); @top-left { content: "A" }'
                .' @bottom-left { content: "B"; color: rgba(40%, 20%, 60%, 100%) } }'
                ."html { color: RGB(51\t102\n153) } body { background: rgb(100% 100% 100%) }</style>"
                .'<div style="border: 1px solid currentColor">'
                .'<p style="background-color: rgb(221/**/221 221); border: '.$border.'">Text</p></div>';
            self::assertSame($pdf, Pdf::html($html)->output(), $border);
        }
    }

    #[DataProvider('invalidRules')]
    public function testUnsupportedColorsFailEvenInInactiveRules(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen { '.$rule.' }</style>Text');
    }

    public static function invalidRules(): iterable
    {
        foreach ([
            'rgb(0 0 0 / 0)', 'rgb(0 0 0 / none)', 'rgba(0,0,0,-1)', 'rgba(0,0,0,99.999999999999999999%)',
            'rgb(0 0 0 / .999999999999999999)', 'rgba(0 0 0 / 0e100)', 'rgb(1 2 3 / 10e-2)',
            'rgb(1 2 3 1)', 'rgb(1 2 3 /)', 'rgb(1 2 3/1/1)', 'rgb(1, 2, 3 / 1)', 'rgb(1 2 3, 1)',
            'rgb(1. 2 3)', 'rgb(. 2 3)', 'rgb(% 2 3)', 'rgb(e2 2 3)', 'rgb(+ 2 3)', 'rgb(1e+ 2 3)',
            'rgb(1 2 3 %)', 'rgb(1 2 3) red', 'rgb (1 2 3)', 'rgb(1 2 3', 'rgb(calc(1px) 2 3)', 'hwba(0 0% 0%)',
        ] as $value) {
            yield ['p { color: '.$value.' }'];
        }
        yield ['@page { color: rgb(1 2 3 / 50%) }'];
        yield ['@page { @top-left { color: rgba(1, 2, 3, .5) } }'];
        yield ['body { background: rgb(0 0 0 / .5%) red }'];
        yield ['p { border: 1px solidrgb(0 0 0) }'];
        yield ['p { border: 1px solid rgb(0 0 0) red }'];
        yield ['p { border: rgb(0 0 0) solid rgb(0 0 0) 1px }'];
        yield ['p { border: solid rgba(255, 0%, 0, 1) 1px }'];
    }
}
