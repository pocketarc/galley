<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Pdf;

final class LinearSrgbTest extends TestCase
{
    #[TestWith(['0 0.21586 0', '008000'])]
    #[TestWith(['.5 50% 5e-1 / 1', 'bcbcbc'])]
    #[TestWith(['0.0031308 0.0031309 .002', '0a0a07'])]
    #[TestWith(['1% 5% .18', '193f76'])]
    #[TestWith(['10% none 80% / 100%', '5900e7'])]
    #[TestWith(['.5 1.00001 .2', 'bcff7c'])]
    #[TestWith(['1.1 .4 .2', 'ffaa7c'])]
    #[TestWith(['0 0 1.2', '001dff'])]
    #[TestWith(['1e308 0 0', 'ffffff'])]
    #[TestWith(['-1e308 0 0', '000000'])]
    public function testLinearSrgbColors(string $channels, string $expected): void
    {
        self::assertSame($expected, Color::parse('COLOR(SRGB-linear '.$channels.')'));
    }

    #[TestWith([0, '15176349177441874582', '6', '7', 24])]
    #[TestWith([9, '288350634371395617070', '3', '4', 24])]
    #[TestWith([10, '318830090443053089514', '6', '7', 24])]
    #[TestWith([127, '214041140482232442403080352477665413862866654138448638908285'
        .'7312888592109732297434063960808399949153626136740', '0', '1', 110])]
    #[TestWith([254, '99554524972107752637475', '8', '9', 24])]
    public function testConversionNearHalfByteBoundaries(
        int $lower, string $prefix, string $lastBelow, string $lastAbove, int $places,
    ): void
    {
        $below = $prefix.$lastBelow.'e-'.$places;
        $above = $prefix.$lastAbove.'e-'.$places;
        $percent = $prefix.$lastBelow.'e-'.($places - 2).'%';
        self::assertSame(sprintf('%02x%02x%02x', $lower, $lower + 1, $lower),
            Color::parse("color(srgb-linear $below $above $percent)"));
        self::assertSame(sprintf('%02x%02xff', $lower, $lower + 1),
            Color::parse("color(srgb-linear $below $above 1.00001)"));
    }

    public function testEveryGrayRoundTrips(): void
    {
        for ($byte = 0; $byte < 256; ++$byte) {
            $encoded = $byte / 255;
            $linear = $encoded <= 0.04045 ? $encoded / 12.92 : (($encoded + 0.055) / 1.055) ** 2.4;
            $channel = sprintf('%.17h', $linear);
            self::assertSame(str_repeat(sprintf('%02x', $byte), 3), Color::parse("color(srgb-linear $channel $channel $channel)"));
        }
    }

    public function testLongExponents(): void
    {
        $zeros = str_repeat('0', 20000);
        self::assertSame('bcbc00', Color::parse("color(srgb-linear .{$zeros}5e20000 5{$zeros}e-20001 none)"));
    }

    public function testSignificantDigitLimit(): void
    {
        $digits = str_repeat('5', 1024);
        self::assertSame('c50000', Color::parse("color(srgb-linear .{$digits}00 0 0)"));
        self::assertNull(Color::parsePaint("color(srgb-linear .{$digits}1 0 0)"));
    }

    #[TestWith(['color(srgb-linear 1, 1, 1)'])]
    #[TestWith(['color(srgb-linear 1 1 1 / .999999999999999999)'])]
    #[TestWith(['color(srgb-linear 1 1 1 / 1 / 1)'])]
    #[TestWith(['color(srgb-linear 1 1 1e999)'])]
    #[TestWith(['color(srgb-linear 1 1 1turn / 0)'])]
    #[TestWith(['color(srgb-linear1 1 1)'])]
    #[TestWith(['srgb-linear(1 1 1)'])]
    public function testUnsupportedValues(string $input): void
    {
        self::assertNull(Color::parsePaint($input));
    }

    public function testPrintedLabel(): void
    {
        $path = __DIR__.'/../proof/fixtures/linear-srgb-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    public function testFeatureQueries(): void
    {
        $css = '@supports (color:color(srgb-linear .5 .5 .5)) {'
            .'p {background:light-dark(color(srgb-linear .5 .5 .5), navy);color:contrast-color(color(srgb-linear .5 .5 .5))}}'
            .'@supports (background:color(srgb-linear 1,1,1)) {p {display:none}}';
        self::assertSame(Pdf::html('<p style="background:#bcbcbc; color:black">X</p>')->output(),
            Pdf::html('<style>'.$css.'</style><p>X</p>')->output());
    }
}
