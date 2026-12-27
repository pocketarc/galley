<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Pdf;

final class LabColorTest extends TestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/css-color/parsing/';

    #[TestWith(['lab(50 none none)', '777777'])]
    #[TestWith(['oklab(.5 none none)', '636363'])]
    #[TestWith(['lab(46.2775% -47.5621 48.5837)', '008000'])]
    #[TestWith(['oklab(51.975% -0.1403 0.10768)', '008000'])]
    #[TestWith(['LAB(5e1% +40% 0 / 1)', 'c14e79'])]
    #[TestWith(['lab(70 -45 0)', '1bc1a9'])]
    #[TestWith(['lab(70 0 70)', 'c3a90e'])]
    #[TestWith(['lab(55 0 -60)', '2187ed'])]
    #[TestWith(['OKLAB(50% 12.5% 0 / 100%)', '7c5762'])]
    #[TestWith(['oklab(.7 -.1 0)', '4bb3a1'])]
    #[TestWith(['oklab(70% none .125)', 'bd9a32'])]
    #[TestWith(['oklab(.55 0 -50%)', '4761e4'])]
    #[TestWith(['lab(50 -160 160)', '008611'])]
    #[TestWith(['oklab(.5 -1.6 1.6)', '307600'])]
    public function testLabAndOklabColors(string $input, string $expected): void
    {
        self::assertSame($expected, Color::parse($input));
    }

    #[TestWith(['lab', 35, 19, 7])]
    #[TestWith(['oklab', 35, 19, 7])]
    #[TestWith(['lch', 44, 27, 8])]
    #[TestWith(['oklch', 44, 27, 8])]
    public function testUpstreamValues(string $model, int $count, int $opaqueCount, int $partialCount): void
    {
        $valid = file_get_contents(self::WPT.'color-valid-lab.html');
        self::assertIsString($valid);
        $pattern = '/^\s*\["('.$model.'\([^"]+\))", "([^"]+)"\]/m';
        self::assertSame($count, preg_match_all($pattern, $valid, $cases, PREG_SET_ORDER));
        $opaque = $partial = $transparent = 0;
        foreach ($cases as [, $input, $expected]) {
            $actual = Color::parsePaint($input, partial: true);
            if (str_contains($input, 'sign(1em - 10px)') || preg_match('/\(\S+ calc\(-?infinity\) /', $input)) {
                self::assertNull($actual, $input);
                continue;
            }

            $literal = str_replace(['calc(NaN)', 'calc(-infinity)'], '0', $expected);
            $literal = str_replace('calc(infinity)', str_starts_with($literal, $model.'(calc(') ? '100%' : '0', $literal);
            $literal = preg_replace('/calc\(([-.\d]+(?:deg|%)?)\)/', '$1', $literal);
            self::assertNotNull($actual, $input);
            self::assertSame(Color::parsePaint($literal, partial: true), $actual, $input);
            if ($actual === Color::TRANSPARENT) {
                ++$transparent;
                self::assertNull(Color::parse($input), $input);
            } elseif (Color::hasTransparency($actual)) {
                ++$partial;
                self::assertNull(Color::parse($input), $input);
            } else {
                ++$opaque;
                self::assertSame($actual, Color::parse($input), $input);
            }
        }
        self::assertSame($opaqueCount, $opaque);
        self::assertSame($partialCount, $partial);
        self::assertSame(5, $transparent);
    }

    #[TestWith(['lab', 6])]
    #[TestWith(['oklab', 6])]
    #[TestWith(['lch', 3])]
    #[TestWith(['oklch', 3])]
    public function testInvalidUpstreamValues(string $model, int $count): void
    {
        $source = file_get_contents(self::WPT.'color-invalid-lab.html');
        self::assertIsString($source);
        $blocks = explode('for (const colorSpace of [ "lch"', $source);
        self::assertCount(2, $blocks);
        $templates = $blocks[str_ends_with($model, 'lch') ? 1 : 0];
        self::assertSame($count, preg_match_all('/test_invalid_value\("color", `([^`]+)`/', $templates, $cases));
        foreach ($cases[1] as $template) {
            $value = str_replace('${colorSpace}', $model, $template);
            self::assertNull(Color::parsePaint($value), $value);
        }
    }

    #[TestWith(['lab(none 75 -90)', '000000'])]
    #[TestWith(['lab(150 150 20)', 'ffffff'])]
    #[TestWith(['lab(100% 150 20)', 'ffffff'])]
    #[TestWith(['oklab(0 .2 -.3)', '000000'])]
    #[TestWith(['oklab(-25% 0 .1)', '000000'])]
    #[TestWith(['oklab(1 .4 -.2)', 'ffffff'])]
    #[TestWith(['oklab(150% -.4 .2)', 'ffffff'])]
    public function testLightnessLimits(string $input, string $expected): void
    {
        self::assertSame($expected, Color::parse($input));
    }

    #[TestWith(['lab(50, 20, 10)'])]
    #[TestWith(['lab(50deg 20 10)'])]
    #[TestWith(['lab(50 none 20 / .75)'])]
    #[TestWith(['oklab(50% .1 .2 / .99999999999999999999)'])]
    #[TestWith(['oklab(1 0)'])]
    #[TestWith(['oklab(0 0 1turn / 0)'])]
    #[TestWith(['lab(0 0 1e999)'])]
    public function testUnsupportedSyntax(string $value): void
    {
        self::assertNull(Color::parsePaint($value));
    }

    public function testExtremeCoordinates(): void
    {
        self::assertNull(Color::parsePaint('lab(50 1e308 0)'));
        self::assertNull(Color::parsePaint('oklab(.5 1e308 0)'));
        self::assertSame('ffffff', Color::parse('lab(50 1e100 0)'));
        self::assertSame(Color::parse('oklab(.5 1e10 0)'), Color::parse('oklab(.5 1e100 0)'));
    }

    public function testPrintedLabel(): void
    {
        $base = __DIR__.'/../proof/fixtures/lab-colors-';
        $input = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($input)->output());
    }

    public function testFeatureQueries(): void
    {
        $css = '@supports (color:lab(50 0 0)) and (background:oklab(.5 0 0)) {'
            .'p {background:light-dark(lab(50 0 0), white); color:contrast-color(oklab(.5 0 0))}}'
            .'@supports (color:lab(0 0 0 / .5)) {p {display:none}}';
        self::assertSame(Pdf::html('<p style="color:white; background:#777">X</p>')->output(),
            Pdf::html('<style>'.$css.'</style><p>X</p>')->output());
    }
}
