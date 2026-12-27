<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Pdf;

final class CalculatedHslHwbTest extends TestCase
{
    #[TestWith(['hsl(0 calc(50% * 2) calc(100% / 4))', '#800000'])]
    #[TestWith(['hsla(270, calc(100% / 2), max(20%, 40%), .5)', '#66339980'])]
    #[TestWith(['hsl(calc(1turn / 3) min(100, 140) clamp(0%, 25%, 100%))', 'green'])]
    #[TestWith(['hsl(0 calc(-20) calc(60))', '#999'])]
    #[TestWith(['hsl(0 calc(NaN) calc(50%))', '#808080'])]
    #[TestWith(['hsl(none calc(0 / 0) calc(50))', '#808080'])]
    #[TestWith(['hsl(120 calc(100 + 40) 50%)', '#e8ffe4'])]
    #[TestWith(['hsl(240 calc(5e18) calc(99.999999999999999))', '#94a6ff'])]
    #[TestWith(['hsl(240 calc(5e18) 99.999999999999999)', '#94a6ff'])]
    #[TestWith(['hsl(0 1e308 calc(150.000000000000001))', 'hsl(0 1e308 150.000000000000001)'])]
    #[TestWith(['hwb(240 calc(20 * 2) calc(40 * 2))', '#555'])]
    #[TestWith(['hwb(120 calc(-20%) calc(-20))', '#e8ffe4'])]
    #[TestWith(['hwb(120 calc(0% / 0) none)', 'lime'])]
    #[TestWith(['hwb(270 min(30%, 20%) calc(10 * 4) / calc(2 / 5))', '#66339966'])]
    public function testCalculatedHslAndHwbChannelsMatchLiteralColors(string $input, string $reference): void
    {
        $expected = Color::parsePaint($reference, partial: true);
        self::assertNotNull($expected);
        self::assertSame($expected, Color::parsePaint($input, partial: true), $input);
    }

    #[TestWith(['0 calc(100% - 1e-15%) calc(25%)', '7f0000'])]
    #[TestWith(['0 calc(100) calc(75 - 1e-15)', 'ff7f7f'])]
    #[TestWith(['0 calc(100) calc(75)', 'ff8080'])]
    #[TestWith(['0 calc(0) calc(50 - 1e-15)', '7f7f7f'])]
    #[TestWith(['0 calc(-1%) calc(50%)', '808080'])]
    #[TestWith(['0, calc(100% / 3), calc(75% / 2)', '804040'])]
    #[TestWith(['0 calc(100 / 3) calc(75 / 2 - 1e-15)', '7f4040'])]
    #[TestWith(['calc(2deg / 17) calc(100%) calc(50%)', 'ff0100'])]
    #[TestWith(['0 calc(1 / 9223372036854775807) 50%', '807f7f'])]
    public function testHslFractionsAtByteBoundaries(string $arguments, string $expected): void
    {
        self::assertSame($expected, Color::parse('hsl('.$arguments.')'));
    }

    #[TestWith(['0 calc(50% / 3) calc(100% / 3)', 'aa2b2b'])]
    #[TestWith(['0 calc(50% / 3 - 1e-15%) calc(100% / 3)', 'aa2a2a'])]
    #[TestWith(['0 calc(100% - 1e-15%) calc(100%)', '7f7f7f'])]
    #[TestWith(['0 calc(100 / 3) calc(500 / 3)', '2b2b2b'])]
    #[TestWith(['0 calc(100 / 3 - 1e-15) calc(500 / 3)', '2a2a2a'])]
    #[TestWith(['30 calc(20 / 3) calc(20 / 3 + 1e-15)', 'ee7f11'])]
    #[TestWith(['calc(2deg / 17) calc(0) calc(0)', 'ff0100'])]
    #[TestWith(['30 calc(0) 1e-500', 'ff7f00'])]
    #[TestWith(['30 calc(1 / 9223372036854775807) calc(1 / 9223372036854775806)', 'ff7f00'])]
    public function testHwbFractionsAtByteBoundaries(string $arguments, string $expected): void
    {
        self::assertSame($expected, Color::parse('hwb('.$arguments.')'));
    }

    public function testCalculatedChannelsInColorMixes(): void
    {
        self::assertSame('bf40bf', Color::parse('color-mix(in hsl, hsl(240 calc(0) calc(50%)), red)'));
        self::assertSame('66b366', Color::parse('color-mix(in hwb, hwb(120 none calc(20%)), hwb(120 40 40))'));
        $mix = 'color-mix(in srgb, hwb(0 calc(20) calc(40) / calc(.5)), white)';
        self::assertSame('ddbbbbbf', Color::parsePaint($mix, partial: true));
    }

    public function testCalculatedChannelsInPageStylesAndFeatureQueries(): void
    {
        $css = '@page {background:hwb(240 calc(40) calc(80));@top-left {content:"A";color:hsl(0 calc(100%) calc(25%))}}'
            .'@supports (color:hwb(270 calc(20) calc(40%))) {p {color:hsl(270, calc(50%), calc(40%))}}'
            .'@supports (color:hsl(270, calc(50), 40%)) {p {display:none}}';
        $reference = '@page {background:#555;@top-left {content:"A";color:#800000}} p {color:#639}';
        $pdf = static fn (string $rules) => Pdf::html('<style>'.$rules.'</style><p>X</p>')->output();
        self::assertSame($pdf($reference), $pdf($css));
    }

    #[TestWith(['hsl(270, calc(50), 40%)'])]
    #[TestWith(['hsla(270, 50%, calc(40), 1)'])]
    #[TestWith(['hsl(0, calc(0), 0%)'])]
    #[TestWith(['hsl(0 calc(10% + 1) 50%)'])]
    #[TestWith(['hsl(0 calc(20deg) 40%)'])]
    #[TestWith(['hsl(0 0 calc(1px))'])]
    #[TestWith(['hsl(0 calc(infinity) 50%)'])]
    #[TestWith(['hsl(0 50% calc(-1% / 0))'])]
    #[TestWith(['hwb(0 calc(1%) 10%, .5)'])]
    #[TestWith(['hwb(0 calc(1px) 0)'])]
    #[TestWith(['hwb(0 0 calc(1% * 2%))'])]
    #[TestWith(['hwb(0 0 calc(-infinity))'])]
    #[TestWith(['hwb(0 calc(1 / 0) 0)'])]
    public function testInvalidHslAndHwbCalculations(string $input): void
    {
        self::assertNull(Color::parsePaint($input, partial: true));
        self::assertNull(Color::parsePaint('color-mix(in srgb, '.$input.', white)', partial: true));
    }
}
