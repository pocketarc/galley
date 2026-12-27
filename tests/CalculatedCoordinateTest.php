<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Pdf;

final class CalculatedCoordinateTest extends TestCase
{
    public function testCalculatedCoordinatesInEveryPredefinedSpace(): void
    {
        $file = __DIR__.'/../proof/wpt/css/css-color/parsing/color-valid-color-function.html';
        $source = file_get_contents($file);
        self::assertIsString($source);
        $pattern = '/test_valid_value\("color", `color\(\$\{colorSpace\} ([^`]+)\)`, `color\(\$\{resultColorSpace\} ([^`]+)\)`/';
        self::assertSame(34, preg_match_all($pattern, $source, $rows, PREG_SET_ORDER));
        self::assertCount(10, Color::PREDEFINED);
        foreach (Color::PREDEFINED as $space) {
            $checked = 0;
            foreach ($rows as [, $arguments, $expected]) {
                $input = 'color('.$space.' '.$arguments.')';
                $actual = Color::parsePaint($input, partial: true);
                if (str_contains($arguments, 'infinity') || str_contains($arguments, 'sign(1em - 10px)')) {
                    self::assertNull($actual, $input);
                    continue;
                }
                $literal = preg_replace('/calc\(([-.\d%]+)\)/', '$1', str_replace('calc(NaN)', '0', $expected));
                $reference = 'color('.($space === 'xyz' ? 'xyz-d65' : $space).' '.$literal.')';
                self::assertNotNull($actual, $input);
                self::assertSame(Color::parsePaint($reference, partial: true), $actual, $input);
                ++$checked;
            }
            self::assertSame(30, $checked, $space);
        }
    }

    #[TestWith(['lab(calc(50%) calc(40%) calc(-10%))', 'lab(50 50 -12.5)'])]
    #[TestWith(['oklab(calc(50%) calc(40%) calc(-10%))', 'oklab(.5 .16 -.04)'])]
    #[TestWith(['lch(calc(50%) calc(50%) calc(10deg * 2))', 'lch(50 75 20)'])]
    #[TestWith(['oklch(calc(50%) calc(50%) calc(10deg * 2))', 'oklch(.5 .2 20)'])]
    #[TestWith(['lab(calc(1 / 0) 0 0)', 'white'])]
    #[TestWith(['oklch(calc(-infinity) 1 20)', 'black'])]
    #[TestWith(['color(display-p3 calc(50%) min(40%, 60%) calc(10%))', 'color(display-p3 .5 .4 .1)'])]
    #[TestWith(['color(xyz-d50 calc(1 / 5) calc(10% + 20%) .4)', 'color(xyz-d50 .2 .3 .4)'])]
    public function testTheColorSpaceDeterminesThePercentageScale(string $input, string $reference): void
    {
        $expected = Color::parse($reference);
        self::assertNotNull($expected);
        self::assertSame($expected, Color::parse($input));
    }

    public function testCalculatedChannelsOutsideTheGamutStayIntactInAMix(): void
    {
        $mix = 'color-mix(in srgb, color(srgb calc(150%) calc(-1 / 2) 0), color(srgb calc(-50%) 1 0))';
        self::assertSame('804000', Color::parse($mix));
        self::assertSame('ff8080', Color::parse('color-mix(in srgb, color(srgb none calc(0) 0), white)'));
    }

    #[TestWith(['srgb', 'calc(.5 - 1e-18) calc(50% - 1e-15%) .5', '7f7f80'])]
    #[TestWith(['display-p3', 'calc(50% - 1e-15%) calc(.5) calc(.5)', '7f8080'])]
    #[TestWith(['srgb-linear', 'calc(5 / 32946) calc(.000151763491774418) calc(.000151763491774419)', '010001'])]
    #[TestWith(['srgb-linear', 'calc(.214041140482232442) calc(.214041140482232443) calc(5 / 32946)', '7f8001'])]
    #[TestWith(['srgb-linear', 'calc(21.4041140482232442%) calc(21.4041140482232443%) calc(500% / 32946)', '7f8001'])]
    #[TestWith(['display-p3-linear', 'calc(.214041140482232442) calc(.214041140482232443) calc(.214041140482232442)', '7f807f'])]
    public function testFractionalCoordinatesAtByteBoundaries(string $space, string $channels, string $expected): void
    {
        self::assertSame($expected, Color::parse('color('.$space.' '.$channels.')'));
    }

    public function testCalculatedCoordinatesInPageStylesAndFeatureQueries(): void
    {
        $css = '@page {background:lab(calc(50%) 0 0);@top-left {content:"A";color:oklab(calc(.5) 0 0)}}'
            .'@supports (color:color(srgb calc(1 / 3) 0 0)) { p {color:color(srgb calc(1 / 3) 0 calc(100% / 5))} }'
            .'@supports (color:lch(50 calc(1px) 0)) { p {display:none} }';
        $reference = '@page {background:#777;@top-left {content:"A";color:#636363}} p {color:#550033}';
        $pdf = static fn (string $rules) => Pdf::html('<style>'.$rules.'</style><p>X</p>')->output();
        self::assertSame($pdf($reference), $pdf($css));
    }

    #[TestWith(['lab(calc(20% + 1) 0 0)'])]
    #[TestWith(['lch(20 calc(20deg) 0)'])]
    #[TestWith(['oklch(calc(20px) 0 0)'])]
    #[TestWith(['oklab(1 0 calc(2s))'])]
    #[TestWith(['color(srgb calc(10% + 1) 0 0)'])]
    #[TestWith(['color(srgb-linear calc(10% + 0px) 0 0)'])]
    #[TestWith(['color(display-p3 1 calc(1/0) 0)'])]
    #[TestWith(['color(xyz 1 0 calc(10% * 20%))'])]
    #[TestWith(['color(xyz-d50 calc(1) 0, 0)'])]
    public function testInvalidCoordinatesAndUnsupportedUnits(string $color): void
    {
        self::assertNull(Color::parsePaint($color, partial: true));
        self::assertNull(Color::parsePaint('color-mix(in srgb, '.$color.', white)', partial: true));
    }
}
