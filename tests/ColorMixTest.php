<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class ColorMixTest extends TestCase
{
    #[TestWith(['red, blue', '800080'])]
    #[TestWith(['red 25%, blue', '4000bf'])]
    #[TestWith(['25% red, blue 75%', '4000bf'])]
    #[TestWith(['red, 7.5e1%blue', '4000bf'])]
    #[TestWith(['red 80%, blue 80%', '800080'])]
    #[TestWith(['red 100%, blue 50%, lime', 'aa0055'])]
    #[TestWith(['red, lime, blue', '555555'])]
    #[TestWith(['red 50%, lime, blue', '804040'])]
    #[TestWith(['red, #00f 0%', 'ff0000'])]
    #[TestWith(['#fff, #000f', '808080'])]
    #[TestWith(['#abcdef', 'abcdef'])]
    #[TestWith(['Canvas, CanvasText', '808080'])]
    #[TestWith(['rgb(0, 0, 255), rgba(255 0 0 / 100%)', '800080'])]
    #[TestWith(['rgb(100%,0%,0%)25%, color(srgb 0 0 1)', '4000bf'])]
    #[TestWith(['light-dark(white, red), contrast-color(white)', '808080'])]
    #[TestWith(['+50%black, +50%white', '808080'])]
    #[TestWith(['white -0%, red', 'ff0000'])]
    public function testSrgbMixes(string $items, string $hex): void
    {
        self::assertSame($hex, Color::parse('COLOR-MIX( IN SrGb , '.$items.' )'));
    }

    #[TestWith(['black, white', '636363'])]
    #[TestWith(['in oklab, black, white', '636363'])]
    #[TestWith(['in srgb-linear, black, white', 'bcbcbc'])]
    #[TestWith(['in lab, black, white', '777777'])]
    #[TestWith(['in lch, black, white', '777777'])]
    #[TestWith(['in oklch, black, white', '636363'])]
    #[TestWith(['in lch, purple 80%, plum 80%', 'af5cae'])]
    #[TestWith(['in srgb-linear, red, blue', 'bc00bc'])]
    #[TestWith(['red, blue', '8c53a2'])]
    #[TestWith(['in oklab, red, lime, blue', '869290'])]
    public function testMixesInDifferentColorSpaces(string $items, string $hex): void
    {
        self::assertSame($hex, Color::parse('color-mix('.$items.')'));
    }

    #[TestWith(['lch', 'lab'])]
    #[TestWith(['oklch', 'oklab'])]
    public function testNeutralColorsTakeTheOtherHue(string $polar, string $rectangular): void
    {
        foreach (['white', 'gray', 'black'] as $neutral) {
            $expected = Color::parse('color-mix(in '.$rectangular.', '.$neutral.', red)');
            self::assertNotNull($expected);
            self::assertSame($expected, Color::parse('color-mix(in '.$polar.', '.$neutral.', red)'));
            self::assertSame($expected, Color::parse('color-mix(in '.$polar.', red, '.$neutral.')'));
        }
    }

    #[TestWith(['lch', 'cd007e', '006e50'])]
    #[TestWith(['oklch', 'b700be', '008a0e'])]
    public function testHuePathsAcrossZeroDegrees(string $space, string $short, string $long): void
    {
        $start = 'color-mix(in '.$space;
        self::assertSame($short, Color::parse($start.', red, blue)'));
        self::assertSame($short, Color::parse($start.' shorter hue, red, blue)'));
        self::assertSame($short, Color::parse($start.' decreasing hue, red, blue)'));
        self::assertSame($short, Color::parse($start.' increasing hue, blue, red)'));
        self::assertSame($long, Color::parse($start.' longer hue, red, blue)'));
        self::assertSame($long, Color::parse($start.' increasing hue, red, blue)'));
        self::assertSame($long, Color::parse($start.' decreasing hue, blue, red)'));
    }

    #[TestWith(['srgb', '804000', '808080'])]
    #[TestWith(['srgb-linear', 'bc5c00', 'bcbcbc'])]
    #[TestWith(['display-p3', '9a550f', '808080'])]
    #[TestWith(['display-p3-linear', 'bc5c00', 'bcbcbc'])]
    #[TestWith(['a98-rgb', 'a73d00', '818181'])]
    #[TestWith(['prophoto-rgb', 'ab5f02', '929292'])]
    #[TestWith(['rec2020', 'a45c08', '787878'])]
    #[TestWith(['xyz', 'bc5c00', 'bcbcbc'])]
    #[TestWith(['xyz-d65', 'bc5c00', 'bcbcbc'])]
    #[TestWith(['xyz-d50', 'bc5c00', 'bcbcbc'])]
    public function testPredefinedMixingSpaces(string $space, string $pair, string $gray): void
    {
        self::assertSame($pair, Color::parse('color-mix(in '.$space.', red, green)'));
        self::assertSame($gray, Color::parse('color-mix(in '.$space.', black, white)'));
    }

    public function testMixesAcceptPredefinedCoordinates(): void
    {
        foreach (Color::PREDEFINED as $space) {
            $color = 'color('.$space.' .25 .5 .75)';
            $expected = Color::parse($color);
            self::assertNotNull($expected);
            self::assertSame($expected, Color::parse('color-mix(in srgb, '.$color.')'), $space);
            $start = 'color-mix(in '.$space.', color('.$space;
            self::assertSame($expected, Color::parse($start.' 0 25% 50%), color('.$space.' .5 .75 1))'), $space);
        }
    }

    public function testTheUpstreamRedAndGreenMixes(): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-color/color-mix/color-mix-non-srgb-001';
        $test = file_get_contents($path.'.html');
        $reference = file_get_contents($path.'-ref.html');
        self::assertIsString($test);
        self::assertIsString($reference);
        $rows = '/\["([^"]+)", "([^"]+)", "([^"]+)", "(rgb\([^)]+\))"\]/';
        self::assertSame(9, preg_match_all($rows, $test, $cases, PREG_SET_ORDER));
        self::assertSame(9, preg_match_all($rows, $reference, $control, PREG_SET_ORDER));
        self::assertSame($control, $cases);
        foreach ($cases as [, $from, $to, $space, $rgb]) {
            $value = 'color-mix(in '.$space.', '.$from.', '.$to.')';
            if ($value === 'color-mix(in lch, red, green)') {
                // The WPT reference is hardcoded and matches clipping of the negative blue channel. Galley
                // reduces chroma before printing the result in sRGB.
                self::assertSame('917400', Color::parse($rgb));
                self::assertSame('8f7500', Color::parse($value));
            } else {
                self::assertSame(Color::parse($rgb), Color::parse($value), $value);
            }
        }
    }

    public function testLinearMixesAgreeAcrossWhitePoints(): void
    {
        $items = 'color(xyz-d50 .2 .4 .5), color(display-p3 0 1 0) 30%, #def';
        $linear = Color::parse('color-mix(in srgb-linear, '.$items.')');
        self::assertNotNull($linear);
        foreach (['xyz', 'xyz-d50', 'xyz-d65', 'display-p3-linear'] as $space) {
            self::assertSame($linear, Color::parse('color-mix(in '.$space.', '.$items.')'));
        }
    }

    public function testWideGamutInputsStayUnclippedUntilTheFinalMix(): void
    {
        self::assertSame('ffb8ba', Color::parse('color-mix(in xyz, color(display-p3 1 0 0), white)'));
        self::assertSame('bf0000', Color::parse('color-mix(in srgb, color(srgb 1.5 0 0), black)'));
        self::assertSame('00ffbc', Color::parse('color-mix(in xyz-d50, color(srgb-linear -1 1 0), white)'));
        self::assertSame('999999', Color::parse('color-mix(in srgb, color(srgb-linear .5 .5 .5), #777)'));
    }

    #[TestWith(['display-p3'])]
    #[TestWith(['display-p3-linear'])]
    #[TestWith(['a98-rgb'])]
    #[TestWith(['prophoto-rgb'])]
    #[TestWith(['rec2020'])]
    #[TestWith(['xyz-d50'])]
    #[TestWith(['xyz-d65'])]
    #[TestWith(['srgb-linear'])]
    #[TestWith(['lch'])]
    #[TestWith(['oklch'])]
    #[TestWith(['lab'])]
    #[TestWith(['oklab'])]
    public function testGrayLevelsSurviveConversion(string $space): void
    {
        $start = 'color-mix(in '.$space.', ';
        self::assertSame('808080', Color::parse($start.'rgb(50% 50% 50%), white 0%)'));
        for ($byte = 0; $byte <= 255; ++$byte) {
            $gray = str_repeat(sprintf('%02x', $byte), 3);
            $delta = $byte === 255 ? -0.01 : 0.01;
            $close = 'rgb('.implode(' ', array_fill(0, 3, $byte + $delta)).')';
            self::assertSame($gray, Color::parse($start.'#'.$gray.', '.$close.')'), $gray);
        }
    }

    public function testUpstreamLchPercentagesProduceOnePurpleSquare(): void
    {
        $file = file_get_contents(__DIR__.'/../proof/wpt/css/css-color/color-mix-percents-01.html');
        self::assertIsString($file);
        self::assertSame(7, preg_match_all('/\.t\d \{ background-color: ([^;]+);/', $file, $cases));
        foreach ($cases[1] as $color) {
            self::assertSame('af5cae', Color::parse($color), $color);
        }
    }

    public function testNestedMixesPreserveOutOfGamutChannels(): void
    {
        self::assertSame('fa4dc3', Color::parse('color-mix(in srgb, color-mix(in lch, red, blue), white)'));
        self::assertSame('dd69e0', Color::parse('color-mix(in srgb, color-mix(in oklch, red, blue), white)'));
    }

    #[TestWith(['in srgb,'])]
    #[TestWith(['in srgb, red,'])]
    #[TestWith(['in srgb, , red'])]
    #[TestWith(['in srgb red, blue'])]
    #[TestWith(['in srgb, red 50, blue'])]
    #[TestWith(['in srgb, red 0, blue'])]
    #[TestWith(['in srgb, red50%, blue'])]
    #[TestWith(['in srgb, red -1%, blue'])]
    #[TestWith(['in srgb, red 101%, blue'])]
    #[TestWith(['in srgb, red 100.000000000000001%, blue'])]
    #[TestWith(['in srgb, red 49.999999999999999%, blue 50%'])]
    #[TestWith(['in srgb, red 20%, blue 30%'])]
    #[TestWith(['in srgb, 50% red 50%, blue'])]
    #[TestWith(['in srgb, red 50% 50%, blue'])]
    #[TestWith(['in srgb, red, transparent'])]
    #[TestWith(['in srgb, red, #fff8'])]
    #[TestWith(['in srgb, red 100%, bogus 0%'])]
    #[TestWith(['in srgb, red, rgb(1, 0%, 0)'])]
    #[TestWith(['in srgb, red, rgb(0 none 0)'])]
    #[TestWith(['in srgb, red, color(srgb 0 0 1e999)'])]
    #[TestWith(['in xyz, red, color(display-p3 1 0)'])]
    #[TestWith(['in xyz shorter hue, red, blue'])]
    #[TestWith(['in display-p3, red, color(unknown 0 0 1)'])]
    #[TestWith(['in display-p3, color(display-p3 1 0 none), green'])]
    #[TestWith(['in a98-rgb, color(xyz 0 1 0 / .5), blue'])]
    #[TestWith(['in srgb, red, white)junk('])]
    #[TestWith(['in srgb, color-mix(in srgb, red, bad), blue'])]
    #[TestWith(['in srgb, blue, light-dark(green, bad)'])]
    #[TestWith(['in srgb shorter hue, red, blue'])]
    #[TestWith(['in unknown, red, blue'])]
    #[TestWith(['in oklab longer hue, red, blue'])]
    #[TestWith(['in lch longer, red, blue'])]
    #[TestWith(['in oklch hue, red, blue'])]
    #[TestWith(['in lch backwards hue, red, blue'])]
    #[TestWith(['in lab, red, blue,'])]
    public function testInvalidOrUnsupportedMixes(string $items): void
    {
        $value = 'color-mix('.$items.')';
        self::assertNull(Color::parsePaint($value));
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="background:'.$value.'">X</p>');
    }

    public function testNestedMixesKeepFractionalChannels(): void
    {
        foreach (['color-mix(in srgb, black, white)', 'rgb(50% 50% 50%)', 'color(srgb .5 .5 .5)'] as $half) {
            self::assertSame('bfbfbf', Color::parse('color-mix(in srgb, '.$half.', white)'));
        }
        self::assertSame('ffffff', Color::parse('contrast-color(color-mix(in srgb, black, navy))'));
        self::assertSame('800080', Color::parse('light-dark(color-mix(in srgb, red, blue), green)'));
    }

    #[TestWith(['color', 'bfbfdf'])]
    #[TestWith(['background', 'ffbfbf'])]
    #[TestWith(['border-color', 'ffbfbf'])]
    #[TestWith(['outline-color', 'ffbfbf'])]
    #[TestWith(['text-decoration-color', 'ffbfbf'])]
    public function testCurrentColorUsesTheFinalTextColor(string $property, string $hex): void
    {
        $mix = 'color-mix(in srgb, currentColor 25%, white)';
        $html = '<style>body {color:navy} p {border:1px solid;outline:1px solid;text-decoration:underline;'
            .'color:red;'.$property.':'.$mix.'}</style><p>X</p>';
        self::assertSame(Pdf::html(str_replace($mix, '#'.$hex, $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['001'])]
    #[TestWith(['002'])]
    #[TestWith(['003'])]
    #[TestWith(['nested-for-color-property'])]
    public function testUpstreamMixesMatchTheirReferences(string $name): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-color/color-mix-currentcolor-'.$name;
        $input = file_get_contents($path.'.html');
        $reference = file_get_contents($path.'-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        $paper = new Paper(480, 384, 48);
        $actual = Pdf::html($input, $paper, Font::TimesRoman);
        $expected = Pdf::html($reference, $paper, Font::TimesRoman);
        self::assertCount(1, $actual->papers);
        $paint = '/^[0-9.]+ [0-9.]+ [0-9.]+ rg$/m';
        self::assertSame(1, preg_match($paint, $expected->output(), $control));
        $background = $name === '001' || $name === '002';
        self::assertSame($background ? 2 : 1, preg_match_all($paint, $actual->output(), $colors));
        self::assertSame($control[0], $colors[0][array_key_last($colors[0])]);
        if (!$background) {
            self::assertSame(1, preg_match('/^stream\n(.*?)endstream/ms', $expected->output(), $referenceStream));
            self::assertSame(1, preg_match('/^stream\n(.*?)endstream/ms', $actual->output(), $actualStream));
            self::assertSame($referenceStream[1], $actualStream[1]);
        }
    }

    public function testDeeplyNestedMixes(): void
    {
        $input = str_repeat('color-mix(in srgb, ', 10000).'currentColor'.str_repeat(', red 0%)', 10000);
        $color = Color::parse($input);
        self::assertNotNull($color);
        self::assertSame('123456', Color::resolve($color, '123456'));
        self::assertNull(Color::parse(substr($input, 0, -1)));
    }

    public function testMixesInFeatureQueries(): void
    {
        $css = '@supports (color:color-mix(in srgb, black, white)) {p {color:green}}'
            .'@supports (color:color-mix(in srgb, red, transparent)) {p {display:none}}';
        self::assertSame(Pdf::html('<p style="color:green">X</p>')->output(), Pdf::html('<style>'.$css.'</style><p>X</p>')->output());
    }

    public function testZeroWeightAndTransparentColors(): void
    {
        foreach (['red 0%, blue 0%', 'red 0%, transparent', 'transparent, #abc0'] as $items) {
            $value = 'color-mix(in srgb, '.$items.')';
            self::assertSame(Color::TRANSPARENT, Color::parsePaint($value));
            self::assertNull(Color::parse($value));
        }
        self::assertSame('ff0000', Color::parse('color-mix(in srgb, red, transparent 0%)'));
    }
}
