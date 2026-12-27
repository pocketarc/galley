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
    #[TestWith(['in srgb, red, color(srgb 0 0 2)'])]
    #[TestWith(['in srgb, red, white)junk('])]
    #[TestWith(['in srgb, color-mix(in srgb, red, bad), blue'])]
    #[TestWith(['in srgb, blue, light-dark(green, bad)'])]
    #[TestWith(['in srgb shorter hue, red, blue'])]
    #[TestWith(['red, blue'])]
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
        self::assertSame($name === '001' ? 2 : 1, preg_match_all($paint, $actual->output(), $colors));
        self::assertSame($control[0], $colors[0][array_key_last($colors[0])]);
        if ($name !== '001') {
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
