<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Pdf;

final class CalculatedHueAlphaTest extends TestCase
{
    #[TestWith(['hsl'])]
    #[TestWith(['hwb'])]
    public function testNonfiniteHuesAndAlphaFromWebPlatformTests(string $model): void
    {
        $source = file_get_contents(__DIR__.'/../proof/wpt/css/css-color/parsing/color-valid-'.$model.'.html');
        self::assertIsString($source);
        $pattern = '/^\s*\["([^"]*calc\([^"]+)", "(rgba?\([^"]+\))"\]/m';
        self::assertSame(7, preg_match_all($pattern, $source, $rows, PREG_SET_ORDER));
        foreach ($rows as [, $value, $reference]) {
            $expected = Color::parsePaint($reference, partial: true);
            self::assertNotNull($expected, $reference);
            self::assertSame($expected, Color::parsePaint($value, partial: true), $value);
            self::assertSame(Color::parse($reference), Color::parse($value), $value);
        }
    }

    #[TestWith(['calc(1turn / 3)', '120'])]
    #[TestWith(['calc(200grad + 90deg)', '270'])]
    #[TestWith(['calc(200grad - 1turn)', '180'])]
    #[TestWith(['calc(-540)', '180'])]
    #[TestWith(['calc(1rad / 2)', '0.5rad'])]
    #[TestWith(['min(0.25turn, 180deg)', '90'])]
    #[TestWith(['clamp(120deg, 140deg, 150deg)', '140'])]
    #[TestWith(['calc(9223372036854775807)', '7'])]
    #[TestWith(['calc(-9223372036854775807deg)', '353'])]
    #[TestWith(['calc(-1 / 9223372036854775807)', '0'])]
    #[TestWith(['calc(1 / 0)', '0'])]
    #[TestWith(['calc(-infinity)', '0'])]
    #[TestWith(['calc(NaN)', '0'])]
    public function testCalculatedHuesMatchTheEquivalentAngles(string $calculated, string $literal): void
    {
        foreach (['hsl(@ 100% 50%)', 'hsla(@, 100%, 50%, 1)', 'hwb(@ 30% 40%)', 'lch(60% 30 @)', 'oklch(.5 .1 @)'] as $color) {
            $input = str_replace('@', $calculated, $color);
            $reference = str_replace('@', $literal, $color);
            $expected = Color::parse($reference);
            self::assertNotNull($expected);
            self::assertSame($expected, Color::parse($input), $input);
            self::assertSame(Color::parse('color-mix(in srgb, '.$reference.', white)'),
                Color::parse('color-mix(in srgb, '.$input.', white)'), $input);
        }
    }

    #[TestWith(['calc(.117647058823529411)', 'ff0000'])]
    #[TestWith(['calc(2deg / 17)', 'ff0100'])]
    #[TestWith(['calc(6122deg / 17)', 'ff0100'])]
    #[TestWith(['calc(.117647058823529412)', 'ff0100'])]
    #[TestWith(['calc(-.117647058823529411)', 'ff0000'])]
    #[TestWith(['calc(-2deg / 17)', 'ff0001'])]
    #[TestWith(['calc(-.117647058823529412)', 'ff0001'])]
    public function testFractionalHuesAtByteBoundaries(string $hue, string $expected): void
    {
        self::assertSame($expected, Color::parse('hsl('.$hue.' 100% 50%)'));
        self::assertSame($expected, Color::parse('hwb('.$hue.' 0% 0%)'));
    }

    public function testAllColorFunctionsAcceptCalculatedAlpha(): void
    {
        $functions = [
            'hsl(90 50% 50%', 'hwb(90 20% 10%', 'lab(60 20 10', 'oklab(.5 .1 .1', 'lch(60 30 90', 'oklch(.5 .1 90',
        ];
        foreach (Color::PREDEFINED as $space) {
            $functions[] = 'color('.$space.' .2 .3 .4';
        }
        foreach ($functions as $function) {
            $opaque = Color::parse($function.')');
            self::assertNotNull($opaque);
            self::assertSame($opaque, Color::parse($function.' / calc(1 + .5))'));
            self::assertNull(Color::parse($function.' / calc(1 - 1e-18))'));
            self::assertSame($opaque.'40', Color::parsePaint($function.' / calc(1 / 4))', partial: true));
            self::assertSame($opaque.'7f', Color::parsePaint($function.' / calc(50% - 1e-15%))', partial: true));
            self::assertSame('transparent', Color::parsePaint($function.' / calc(-1))', partial: true));
            self::assertNull(Color::parsePaint('contrast-color('.$function.' / calc(.5)))', partial: true));
        }
        self::assertSame('00ff0066', Color::parsePaint('hsla(calc(1turn / 3), 100%, 50%, min(60%, 40%))', partial: true));
    }

    public function testCalculatedAlphaStaysFractionalInColorMixes(): void
    {
        $mix = 'color-mix(in srgb, hsl(calc(360deg / 3) 100% 50% / calc(.5)), white)';
        self::assertSame('aaffaabf', Color::parsePaint($mix, partial: true));
        self::assertNull(Color::parse($mix));
        self::assertSame('ff8080', Color::parse('color-mix(in srgb, hwb(calc(0) 0 0 / none), white)'));
    }

    #[TestWith(['hsl(calc(60deg /**/+/**/ 60deg) 100% 50%)'])]
    #[TestWith(['hwb(120 0% 0% / calc(.5 /**/+/**/ .5))'])]
    #[TestWith(['color(srgb/**/0 1 0 / calc(90% /**/+/**/ 10%))'])]
    #[TestWith(['color-mix(in srgb, hsl(120 100% 50% / calc(.5 /**/+/**/ .5)), lime)'])]
    public function testCalculatedHueAndAlphaRespectCommentBoundaries(string $color): void
    {
        $html = '<p style="border:solid '.$color.'">X</p>';
        self::assertSame(Pdf::html(str_replace($color, 'lime', $html))->output(), Pdf::html($html)->output());
        $this->expectException(InvalidArgumentException::class);
        Pdf::html(str_replace(' /**/+/**/ ', '/**/+/**/', $html));
    }

    public function testCalculatedColorsInFeatureQueriesAndPageStyles(): void
    {
        $css = '@supports (color:hsl(calc(1turn / 3) 100% 50%)) { p { color:lime } }'
            .'@supports (color:hsl(calc(10%) 100% 50%)) { p { display:none } }'
            .'@page {background:color(srgb 0 0 0 / calc(2 / 5));@top-left {content:"X";color:hwb(calc(120deg) 0 0)}}';
        $reference = '@page {background:#0006;@top-left {content:"X";color:lime}} p {color:lime}';
        $pdf = static fn (string $rules) => Pdf::html('<style>'.$rules.'</style><p>X</p>')->output();
        self::assertSame($pdf($reference), $pdf($css));
    }

    #[TestWith(['hsl(calc(0%) 100% 50%)'])]
    #[TestWith(['hwb(calc(0px) 0 0)'])]
    #[TestWith(['hsl(calc(90 + 10deg) 100% 50%)'])]
    #[TestWith(['hsl(calc(90deg), 100, 50)'])]
    #[TestWith(['hsl(calc(90deg), 100%, 50%, none)'])]
    #[TestWith(['hwb(calc(90deg), 0%, 0%)'])]
    #[TestWith(['lch(50 30 calc(1% / 0))'])]
    #[TestWith(['oklch(.5 .1 calc(0s))'])]
    #[TestWith(['oklab(.5 .1 .1 / calc(1turn))'])]
    #[TestWith(['lab(0 0 0 / calc(1% + 1))'])]
    #[TestWith(['color(srgb 1, 0, 0, calc(1))'])]
    #[TestWith(['color(srgb 1 0 0 / calc(0) / .2)'])]
    #[TestWith(['hwb(0 0 0 / calc(.5)garbage)'])]
    public function testInvalidChannelTypesAndSeparators(string $color): void
    {
        self::assertNull(Color::parsePaint($color, partial: true));
        self::assertNull(Color::parsePaint('color-mix(in srgb, '.$color.', white)', partial: true));
    }
}
