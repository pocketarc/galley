<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Css\ColorMix;
use PocketArc\Galley\Css\SrgbGamut;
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

    #[TestWith(['hsl', 'ff00ff', '00ff00'])]
    #[TestWith(['hwb', 'ff00ff', '00ff00'])]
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

    #[TestWith(['in hsl, hsl(350 100 50), hsl(10 100 50)', 'ff0000'])]
    #[TestWith(['in hsl, red, lime, blue', '00ff00'])]
    #[TestWith(['in hsl, hsl(20 -10 50), hsl(100 100 50)', 'bfbf40'])]
    #[TestWith(['in hsl longer hue, red, red', '00ffff'])]
    #[TestWith(['in hwb, lime, blue 25%', '00ff80'])]
    #[TestWith(['in hwb, hwb(120 20 30), hwb(240 40 10)', '4dcccc'])]
    #[TestWith(['in hsl, hsl(120, 100%, 50%), blue', '00ffff'])]
    #[TestWith(['in hwb, hsl(240 0 50), red', 'bf4040'])]
    #[TestWith(['in hsl, hwb(240 50 50), red', 'bf4040'])]
    #[TestWith(['in hsl, black, white', '808080'])]
    #[TestWith(['in hwb, black, white', '808080'])]
    public function testPolarMixes(string $items, string $hex): void
    {
        self::assertSame($hex, Color::parse('color-mix('.$items.')'));
    }

    #[TestWith(['hsl(270 50 40%)'])]
    #[TestWith(['hsla(-90deg, 50%, 40%, 100%)'])]
    #[TestWith(['hwb(270 20% 40%)'])]
    #[TestWith(['lab(50% 20 -10)'])]
    #[TestWith(['lch(50 20 300)'])]
    #[TestWith(['oklab(50% 0.1 -0.1)'])]
    #[TestWith(['oklch(.5 .05 300)'])]
    #[TestWith(['hsl(120 140% 50%)'])]
    #[TestWith(['hsl(240 5e18 99.999999999999999)'])]
    #[TestWith(['hwb(120 -20% -20%)'])]
    public function testMixesUseFunctionalColorInputs(string $color): void
    {
        $expected = Color::parse($color);
        self::assertNotNull($expected);
        self::assertSame($expected, Color::parse('color-mix(in srgb, '.$color.', white 0%)'));
    }

    #[TestWith(['hsl', 'hsl(240 0% 50%), red', 'hsl(300 50% 50%)'])]
    #[TestWith(['hwb', 'hwb(240 50% 50%), red', 'hwb(300 25% 25%)'])]
    #[TestWith(['lch', 'lch(50 0 240), lch(50 40 0)', 'lch(50 20 300)'])]
    #[TestWith(['oklch', 'oklch(50% 0 240), oklch(50% .1 0)', 'oklch(.5 .05 300)'])]
    public function testAnExplicitHueSurvivesMixingInTheSameSpace(string $space, string $items, string $expected): void
    {
        self::assertSame(Color::parse($expected), Color::parse('color-mix(in '.$space.', '.$items.')'));
    }

    public function testNestedMixesKeepTheAuthoredHue(): void
    {
        $grays = 'hsl(180 0 50), hsl(300 0 50)';
        self::assertSame('bf40bf', Color::parse('color-mix(in hsl, color-mix(in hsl, '.$grays.'), red)'));
        self::assertSame('bf4040', Color::parse('color-mix(in hsl, color-mix(in srgb, '.$grays.'), red)'));
    }

    #[TestWith(['in hsl, red, hsl(200grad 100% 50%)', '80ff00'])]
    #[TestWith(['in hwb, red, hwb(0.5turn 0% 0%)', '80ff00'])]
    #[TestWith(['in hsl, hsl(240 0% 50%), currentColor', 'bf40bf'])]
    #[TestWith(['in hsl, rgb(50% 50% 50%), currentColor', 'bf4040'])]
    #[TestWith(['in hwb longer hue, red, blue', '00ff00'])]
    public function testPrintedHuePaths(string $items, string $hex): void
    {
        $mix = 'color-mix('.$items.')';
        $html = '<p style="color:red;background:'.$mix.'">X</p>';
        self::assertSame(Pdf::html(str_replace($mix, '#'.$hex, $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['hsl'])]
    #[TestWith(['hwb'])]
    public function testNeutralColorsTakeTheirHueFromTheOtherInput(string $space): void
    {
        $start = 'color-mix(in '.$space;
        foreach (['rgb(50% 50% 50%)', 'color(srgb .5 .50000001 .5)'] as $gray) {
            self::assertSame('bf4040', Color::parse($start.', '.$gray.', red)'));
            self::assertSame('bf4040', Color::parse($start.', red, '.$gray.')'));
            self::assertSame('40bfbf', Color::parse($start.' longer hue, '.$gray.', red)'));
        }
    }

    #[TestWith(['hsl'])]
    #[TestWith(['hwb'])]
    public function testHslAndHwbRoundTrips(string $space): void
    {
        foreach ([[17, 34, 51], [255, 0, 128], [0, 128, 64], [10, 10, 10], [-100, 0, 50], [400, 200, 300]] as $rgb) {
            $values = SrgbGamut::mixCoordinates($space, $rgb);
            self::assertEqualsWithDelta($rgb, SrgbGamut::mixChannels($space, $values), 1e-10);
        }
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
    #[TestWith(['hsl'])]
    #[TestWith(['hwb'])]
    public function testGrayLevelsSurviveConversion(string $space): void
    {
        $start = 'color-mix(in '.$space.', ';
        self::assertSame('808080', Color::parse($start.'rgb(50% 50% 50%), white 0%)'));
        self::assertSame('808080', Color::parse($start.'rgb(50% 50% 50%), red 0%)'));
        self::assertSame('808080', Color::parse($start.'blue 0%, rgb(50% 50% 50%))'));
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

    #[TestWith(['in srgb, rgb(none 0 0), white', 'ff8080'])]
    #[TestWith(['in srgb, red, rgb(0 none 0)', '800000'])]
    #[TestWith(['in srgb, rgb(none 0 0), rgb(none 120 0)', '003c00'])]
    #[TestWith(['in srgb, rgb(0 50% none), blue', '0040ff'])]
    #[TestWith(['in hsl, hsl(none 100 50), blue', '0000ff'])]
    #[TestWith(['in hsl, hsl(240 none 50%), red', 'ff00ff'])]
    #[TestWith(['in hsl, hsl(240 none none), hsl(60 100 50)', '00ff80'])]
    #[TestWith(['in hwb, hwb(240 none 0), hwb(120 40 0)', '66ffff'])]
    #[TestWith(['in display-p3, color(display-p3 1 0 none), green', 'a83714'])]
    #[TestWith(['in oklch, oklch(50% none 60), oklch(50% .1 300)', '904961'])]
    public function testMissingChannelsTakeValuesFromTheOtherColor(string $items, string $hex): void
    {
        self::assertSame($hex, Color::parse('color-mix('.$items.')'));
    }

    #[TestWith(['in srgb, color(xyz none 0 0), white', '#ff8080'])]
    #[TestWith(['in srgb, color(xyz-d50 0 none 0), white', '#80ff80'])]
    #[TestWith(['in srgb, color(srgb-linear 0 0 none), white', '#8080ff'])]
    #[TestWith(['in srgb, oklab(none none none), red', 'red'])]
    #[TestWith(['in srgb, hsl(none 100 50), blue', '#800080'])]
    #[TestWith(['in hsl, rgb(none none none), blue', 'blue'])]
    #[TestWith(['in lch, lab(50 none none), lch(50 40 20)', 'lch(50 40 20)'])]
    #[TestWith(['in lab, lch(50 none none), lab(50 20 -10)', 'lab(50 20 -10)'])]
    #[TestWith(['in oklch, oklab(.6 none none), oklch(.6 .1 30)', 'oklch(.6 .1 30)'])]
    #[TestWith(['in oklch, hsl(none none 0), oklch(.6 .1 30)', 'oklch(.3 .1 30)'])]
    public function testConversionsCarryMissingChannelsAcrossSpaces(string $items, string $expected): void
    {
        self::assertNotNull(Color::parse($expected));
        self::assertSame(Color::parse($expected), Color::parse('color-mix('.$items.')'));
    }

    public function testNestedMixesRetainMissingComponents(): void
    {
        $rgb = 'color-mix(in srgb, rgb(none 0 0), rgb(none 0 0))';
        self::assertSame('000000', Color::parse($rgb));
        self::assertSame('ff8080', Color::parse('color-mix(in srgb, '.$rgb.', white)'));
        $alpha = 'color-mix(in srgb, rgb(255 0 0 / none), rgb(0 0 255 / none))';
        self::assertSame(Color::TRANSPARENT, Color::parsePaint($alpha));
        self::assertSame('bf80bf', Color::parse('color-mix(in srgb, '.$alpha.', white)'));
        $xyz = 'color-mix(in xyz, color(xyz none 0 0), color(xyz-d65 none 0 0))';
        self::assertSame('ff8080', Color::parse('color-mix(in srgb, '.$xyz.', white)'));
    }

    public function testMissingAlphaTakesTheOtherOpacity(): void
    {
        $green = 'rgb(0 255 0 / none)';
        self::assertSame('808000', Color::parse('color-mix(in srgb, '.$green.', red)'));
        self::assertSame('808000', Color::parse('color-mix(in srgb, red, '.$green.')'));
        self::assertSame(Color::TRANSPARENT, Color::parsePaint('color-mix(in srgb, '.$green.', transparent)'));
        self::assertNull(Color::parsePaint('color-mix(in srgb, rgb(0 255 0 / 0), red)'));
    }

    public function testMissingComponentsFromWebPlatformTests(): void
    {
        $source = file_get_contents(__DIR__.'/../proof/wpt/css/css-color/color-mix-missing-components.html');
        self::assertIsString($source);
        $pattern = '/fuzzy_test_computed_color\(`([^`]+)`, `([^`]+)`\)/';
        self::assertSame(3, preg_match_all($pattern, $source, $rows, PREG_SET_ORDER));
        self::assertSame('808080', Color::parse($rows[0][2]));
        self::assertSame(Color::parse($rows[0][2]), Color::parse($rows[0][1]));
        foreach (array_slice($rows, 1) as [, $mix, $reference]) {
            self::assertSame('00ff0080', Color::parsePaint($reference, partial: true));
            self::assertSame('00ff0080', Color::parsePaint($mix, partial: true));
        }
    }

    public function testLiteralColorMixesFromWebPlatformTests(): void
    {
        $file = __DIR__.'/../proof/wpt/css/css-color/parsing/color-computed-color-mix-function.html';
        $source = file_get_contents($file);
        self::assertIsString($source);
        $pattern = '~^\s*fuzzy_test_computed_color\(`([^`$]+)`,\s*[`\']([^`\'$]+)[`\'](?:,\s*[.\d]+)?\)~m';
        preg_match_all($pattern, $source, $rows, PREG_SET_ORDER);
        $examples = array_filter($rows, static fn (array $row) => !str_contains($row[0], 'calc('));
        self::assertCount(435, $examples);
        foreach ($examples as [, $mix, $reference]) {
            if ($mix === 'color-mix(in oklch, white, blue)') {
                // The mix retains chroma beyond the upstream reference's three decimal places and changes the
                // red channel by one.
                self::assertSame('73a3ff', Color::parse($reference));
                self::assertSame('74a3ff', Color::parse($mix));
                continue;
            }
            $expected = Color::parsePaint($reference, partial: true);
            self::assertNotNull($expected, $reference);
            self::assertSame($expected, Color::parsePaint($mix, partial: true), $mix);
        }
    }

    public function testComputedMixesAcrossColorSpaces(): void
    {
        $file = __DIR__.'/../proof/wpt/css/css-color/parsing/color-computed-color-mix-function.html';
        $source = file_get_contents($file);
        self::assertIsString($source);
        $loop = '~for \(const colorSpace of (\[[^]]+\])\) \{(.*?)^    }~ms';
        self::assertSame(2, preg_match_all($loop, $source, $loops, PREG_SET_ORDER));
        $pattern = '~^\s*fuzzy_test_computed_color\(`([^`]+)`,\s*[`\']([^`\']+)[`\'](?:,\s*[.\d]+)?\)~m';
        foreach ($loops as $index => [, $list, $body]) {
            $spaces = json_decode($list, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($index === 0 ? ['', 'in oklab, '] : Color::PREDEFINED, $spaces);
            self::assertSame($index === 0 ? 42 : 45, preg_match_all($pattern, $body, $rows, PREG_SET_ORDER));
            foreach ($spaces as $space) {
                $variables = [
                    '${colorSpace}' => $space,
                    '${resultColorSpace}' => $space === 'xyz' ? 'xyz-d65' : $space,
                ];
                foreach ($rows as [, $input, $reference]) {
                    $mix = strtr($input, $variables);
                    $expected = Color::parsePaint(strtr($reference, $variables), partial: true);
                    self::assertNotNull($expected, $reference);
                    $actual = Color::parsePaint($mix, partial: true);
                    if ($reference === 'oklab(0.507 -0.029 -0.28)') {
                        // The upstream test uses a literal rounded Oklab reference color, so converting
                        // full-precision values to sRGB produces red and green channels that are each one
                        // lower.
                        self::assertSame('0642ff', $expected);
                        self::assertSame('0541ff', $actual, $mix);
                    } else {
                        self::assertSame($expected, $actual, $mix);
                    }
                }
            }
        }
    }

    #[TestWith([''])]
    #[TestWith(['in oklab, '])]
    public function testTheDefaultAndExplicitOklabMixesRetainTheSamePrecision(string $prefix): void
    {
        $offset = 0;
        $value = $prefix.'white 10%, blue';
        $mix = ColorMix::read($value, $offset);
        self::assertNotNull($mix);
        $offset += strlen('white ');
        self::assertTrue($mix->readPercentage($value, $offset));
        self::assertTrue($mix->add('ffffff'));
        self::assertTrue($mix->add('0000ff'));
        $result = $mix->result(partial: false);
        self::assertNotNull($result);
        self::assertEqualsWithDelta([0.507, -0.029, -0.28], $result->values, 0.0005);
        self::assertSame('0541ff', SrgbGamut::mixPaint($result->rgb));
        self::assertSame(SrgbGamut::mixPaint($result->rgb), Color::parse('color-mix('.$value.')'));
    }

    #[TestWith(['lab(100 0 0)'])]
    #[TestWith(['lch(100% 0 180)'])]
    #[TestWith(['oklab(1 0 0)'])]
    #[TestWith(['oklch(100% 0 90)'])]
    #[TestWith(['color(srgb-linear 1 1 1)'])]
    #[TestWith(['color(display-p3 1 1 1)'])]
    #[TestWith(['color(display-p3-linear 1 1 1)'])]
    #[TestWith(['color(a98-rgb 1 1 1)'])]
    #[TestWith(['color(prophoto-rgb 1 1 1)'])]
    #[TestWith(['color(rec2020 1 1 1)'])]
    public function testConvertedWhiteTakesTheOtherColorHue(string $white): void
    {
        self::assertSame('9f9fdf', Color::parse('color-mix(in hsl, '.$white.', blue)'));
        self::assertSame('8080ff', Color::parse('color-mix(in hwb, blue, '.$white.')'));
        self::assertSame('808080', Color::parse('color-mix(in srgb, '.$white.', black)'));
        $mix = 'color-mix(in hsl, '.$white.', rgb(0 0 255 / .5))';
        self::assertSame(Color::parsePaint(str_replace($white, 'white', $mix), partial: true),
            Color::parsePaint($mix, partial: true));
    }

    public function testConvertedGraysHaveEqualChannels(): void
    {
        foreach (['lab', 'lch', 'oklab', 'oklch', 'a98-rgb', 'prophoto-rgb', 'rec2020'] as $space) {
            $values = match ($space) {
                'lab', 'lch' => [50, 0, 0],
                'oklab', 'oklch' => [0.5, 0, 0],
                default => [0.5, 0.5, 0.5],
            };
            $rgb = SrgbGamut::mixChannels($space, $values);
            self::assertNotNull($rgb);
            self::assertSame([$rgb[0], $rgb[0], $rgb[0]], $rgb, $space);
            self::assertNull(SrgbGamut::mixCoordinates('hsl', $rgb)[2], $space);
        }
    }

    #[TestWith(['xyz', 'ccb7b4'])]
    #[TestWith(['xyz-d50', 'beb9cf'])]
    #[TestWith(['xyz-d65', 'ccb7b4'])]
    public function testEqualXyzValuesCanStillProduceAColor(string $space, string $hex): void
    {
        self::assertSame($hex, Color::parse('color-mix(in srgb, color('.$space.' .5 .5 .5))'));
    }

    public function testWhiteKeepsItsExplicitHueInTheSameColorSpace(): void
    {
        self::assertSame('ff80ff', Color::parse('color-mix(in hsl, hsl(0 100% 100%), blue)'));
        self::assertSame('ff80ff', Color::parse('color-mix(in hwb, hwb(0 100% 0%), blue)'));
    }

    public function testAnOklchMixKeepsMorePrecisionThanTheRoundedReference(): void
    {
        $offset = 0;
        $mix = ColorMix::read('in oklch, white, blue', $offset);
        self::assertNotNull($mix);
        self::assertTrue($mix->add('ffffff'));
        self::assertTrue($mix->add('0000ff'));
        $result = $mix->result(partial: false);
        self::assertNotNull($result);
        self::assertEqualsWithDelta([0.726, 0.157, 264.052], $result->values, 0.0005);
        self::assertSame('74a3ff', SrgbGamut::mixPaint($result->rgb));
        self::assertSame(Color::parse('color-mix(in oklab, white, blue)'),
            Color::parse('color-mix(in oklch, white, blue)'));
    }

    #[TestWith(['in srgb, red, transparent .000000000000001%', 'ff0000'])]
    #[TestWith(['in srgb, red 49.999999999999999%, blue 50%', '800080'])]
    #[TestWith(['in srgb, red 20%, blue 30%', '66009980'])]
    #[TestWith(['in srgb, red, transparent', 'ff000080'])]
    #[TestWith(['in srgb, red, #fff8', 'ff5959c4'])]
    #[TestWith(['in a98-rgb, color(xyz 0 1 0 / .5), blue', '00666dbf'])]
    #[TestWith(['in hsl, hsl(120 100 50 / .5), blue', '00ffffbf'])]
    #[TestWith(['in srgb, rgb(255 0 0 / .7) 25%, rgb(0 255 0 / .2)', '89760053'])]
    #[TestWith(['in srgb, rgb(255 0 0 / 70%) 20%, rgb(0 255 0 / 20%) 60%', '89760042'])]
    #[TestWith(['in srgb, #ff000080, #0000ff40', 'aa005560'])]
    #[TestWith(['in srgb, red, transparent, blue', '800080aa'])]
    #[TestWith(['in srgb, #f008, #f00c', 'ff0000aa'])]
    #[TestWith(['in srgb, rgba(255,0,0,5e-1), rgb(0 0 255 / none)', '80008080'])]
    #[TestWith(['in srgb, light-dark(#fff8,red), contrast-color(white)', '595959c4'])]
    #[TestWith(['in srgb, contrast-color(black), light-dark(#f008,red)', 'ffa6a6c4'])]
    #[TestWith(['in srgb, rgb(255 0 0 / .9999), transparent 0%', 'ff0000'])]
    public function testMixingPreservesFractionalAlphaUntilTheFinalColor(string $items, string $expected): void
    {
        $mix = 'color-mix('.$items.')';
        self::assertSame($expected, Color::parsePaint($mix, partial: true));
        self::assertNull(Color::parse($mix));
    }

    #[TestWith(['background'])]
    #[TestWith(['border-color'])]
    #[TestWith(['outline-color'])]
    #[TestWith(['text-decoration-color'])]
    public function testPartialOpacityAppliesOnlyToPaint(string $property): void
    {
        $mix = 'color-mix(in srgb, currentColor 40%, transparent)';
        $html = '<p style="color:red;border:2px solid;outline:1px solid;text-decoration:underline;'
            .$property.':'.$mix.'">X</p>';
        $bytes = Pdf::html($html)->output();
        self::assertStringContainsString('/A66 gs', $bytes);
        self::assertSame(Pdf::html(str_replace($mix, '#ff000066', $html))->output(), $bytes);
    }

    public function testCurrentColorUsesTheChildTextColorInAnInheritedMix(): void
    {
        $mix = 'color-mix(in srgb, currentColor, transparent)';
        $html = '<div style="color:blue;background:'.$mix.'"><p style="color:red;background:inherit">X</p></div>';
        $reference = str_replace([$mix, 'inherit'], ['#0000ff80', '#ff000080'], $html);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['#fffe'])]
    #[TestWith(['rgb(255 255 255 / .99999)'])]
    #[TestWith(['color-mix(in srgb, white 99.999999999999999%)'])]
    #[TestWith(['color-mix(in srgb, white, transparent 1e-15%)'])]
    #[TestWith(['color-mix(in srgb, red, transparent)'])]
    #[TestWith(['light-dark(#fff8, blue)'])]
    public function testContrastRequiresAnOpaqueArgument(string $background): void
    {
        $value = 'contrast-color('.$background.')';
        self::assertNull(Color::parsePaint($value, partial: true));
        self::assertNull(Color::parsePaint('color-mix(in srgb, '.$value.', white)', partial: true));
    }

    public function testFeatureQueriesDistinguishTranslucentPaintFromText(): void
    {
        $mix = 'color-mix(in srgb, red, transparent)';
        $css = '@supports (background:'.$mix.') {p {background:'.$mix.'}}'
            .'@supports (color:'.$mix.') {p {display:none}}';
        $expected = Pdf::html('<p style="background:#ff000080">X</p>')->output();
        self::assertSame($expected, Pdf::html('<style>'.$css.'</style><p>X</p>')->output());
    }

    public function testNestedMixesKeepTheUnroundedAlpha(): void
    {
        $inner = 'color-mix(in srgb, red, transparent)';
        self::assertSame('ff0000bf', Color::parsePaint('color-mix(in srgb, '.$inner.', red)', partial: true));
        self::assertSame('5500aabf', Color::parsePaint('color-mix(in srgb, '.$inner.', blue)', partial: true));
    }

    public function testTheHueFollowsTheOriginalPercentages(): void
    {
        $mix = 'color-mix(in hsl, hsl(0 100 50 / .2), hsl(120 100 50 / .8))';
        self::assertSame('ffff0080', Color::parsePaint($mix, partial: true));
    }

    public function testTinyAlphaValuesDoNotCauseDivisionByZero(): void
    {
        $mix = 'color-mix(in srgb, rgb(255 0 0 / 5e-324) 0.01%, transparent)';
        self::assertSame(Color::TRANSPARENT, Color::parsePaint($mix, partial: true));
    }

    public function testMissingChannelsInPrintedColors(): void
    {
        $mix = 'color-mix(in srgb, rgb(none 0 0 / none), currentColor)';
        $html = '<p style="color:white;background:'.$mix.'">X</p>';
        self::assertSame(Pdf::html(str_replace($mix, '#ff8080', $html))->output(), Pdf::html($html)->output());
    }

    public function testZeroWeightColorsCanSupplyAMissingComponent(): void
    {
        foreach (['red', '#f000', '#ff000000', 'rgb(255 0 0 / 0)'] as $red) {
            self::assertSame('ff0000', Color::parse('color-mix(in srgb, rgb(none 0 0) 100%, '.$red.')'));
            self::assertSame('ff0000', Color::parse('color-mix(in srgb, '.$red.' 0%, rgb(none 0 0))'));
        }
    }

    public function testMissingChannelsFollowTheOrderOfTheColors(): void
    {
        self::assertSame('aa0000', Color::parse('color-mix(in srgb, rgb(none 0 0), red, black)'));
        self::assertSame('800000', Color::parse('color-mix(in srgb, red, black, rgb(none 0 0))'));
    }

    public function testMissingComponentsInLinearSpaces(): void
    {
        foreach (['xyz', 'xyz-d65', 'xyz-d50', 'display-p3-linear', 'srgb-linear'] as $space) {
            $items = 'color('.$space.' none .25 .1), color('.$space.' .2 .5 .5)';
            $expected = Color::parse('color('.$space.' .2 .375 .3)');
            self::assertNotNull($expected);
            self::assertSame($expected, Color::parse('color-mix(in '.$space.', '.$items.')'), $space);
        }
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
    #[TestWith(['in srgb, 50% red 50%, blue'])]
    #[TestWith(['in srgb, red 50% 50%, blue'])]
    #[TestWith(['in srgb, red 100%, bogus 0%'])]
    #[TestWith(['in srgb, red, rgb(1, 0%, 0)'])]
    #[TestWith(['in srgb, red, rgb(0, none, 0)'])]
    #[TestWith(['in srgb, red, color(srgb 0 0 1e999)'])]
    #[TestWith(['in xyz, red, color(display-p3 1 0)'])]
    #[TestWith(['in xyz shorter hue, red, blue'])]
    #[TestWith(['in display-p3, red, color(unknown 0 0 1)'])]
    #[TestWith(['in display-p3, color(display-p3 1 0 nothing), green'])]
    #[TestWith(['in hsl, hsl(none, 50%, 50%), blue'])]
    #[TestWith(['in srgb, rgba(0, 255, 0, none), white'])]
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
    #[TestWith(['in hsl longer, red, blue'])]
    #[TestWith(['in hwb, hwb(10, 0%, 0%), red'])]
    #[TestWith(['in hsl, hsl(0, 50, 50), blue'])]
    #[TestWith(['in hsl, hsl(10% 20% 30%), red'])]
    #[TestWith(['in hsl, hsl(120 100 50), lab(1 2)'])]
    #[TestWith(['in lch, lch(10 20 30%), red'])]
    #[TestWith(['in oklch, oklch(50% 1e999 30), red'])]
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
