<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Pdf;

final class CalculatedRgbTest extends TestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/css-color/parsing/';

    public function testComputedRgbExamplesFromWebPlatformTests(): void
    {
        $source = file_get_contents(self::WPT.'color-computed-rgb.html');
        self::assertIsString($source);
        self::assertSame(96, preg_match_all('/^\s*\[("[^"]+",\s*"[^"]+")/m', $source, $rows));
        $pdf = static fn (string $color) => Pdf::html('<style>p{background:'.$color.'}</style><p>X</p>')->output();
        $checked = 0;
        foreach ($rows[1] as $row) {
            [$value, $expected] = json_decode('['.$row.']', true, flags: JSON_THROW_ON_ERROR);
            if (str_contains($value, '\\') || str_contains($value, 'var(') || str_contains($value, 'sign(1em - 10px)')) {
                continue;
            }
            self::assertSame($pdf($expected), $pdf($value), $value);
            ++$checked;
        }
        self::assertSame(74, $checked);
    }

    #[TestWith(['rgb(calc(255 / 2) 0 0)', '800000'])]
    #[TestWith(['rgb(calc(50% - 1e-15%) 0 0)', '7f0000'])]
    #[TestWith(['rgb(0 calc(49.999999999999999%) 50%)', '007f80'])]
    #[TestWith(['rgb(calc(50% / 2) min(10, 20) clamp(1%, 10%, 20%))', '400a1a'])]
    #[TestWith(['RGB(CALC(100 * 4) 127 calc(20 - 35))', 'ff7f00'])]
    #[TestWith(['rgba(calc(10% * 3), max(0%, 20%), 50%, 1)', '4d3380'])]
    #[TestWith(["rgb(\fcalc(2)\f,\f3,\f4\f)", '020304'])]
    #[TestWith(['rgb(calc(50% / 25%) none calc(1in / 1px))', '020060'])]
    #[TestWith(['rgb(2.5, 3.4, 4.6)', '030305'])]
    public function testCalculatedChannelsRoundOnlyAtTheEnd(string $value, string $expected): void
    {
        self::assertSame($expected, Color::parse($value));
    }

    #[TestWith(['calc(100% / 4)', '80000040'])]
    #[TestWith(['calc(1 / 4)', '80000040'])]
    #[TestWith(['calc(2 / 5)', '80000066'])]
    #[TestWith(['calc(1 - 1e-18)', '800000'])]
    #[TestWith(['calc(50% - 1e-15%)', '8000007f'])]
    #[TestWith(['calc(-1)', 'transparent'])]
    public function testCalculatedAlphaUsesTheSameScaleAsLiteralAlpha(string $alpha, string $expected): void
    {
        foreach (['rgb(calc(255 / 2) 0 0 / '.$alpha.')', 'rgba(calc(255/2), 0, 0, '.$alpha.')'] as $color) {
            self::assertSame($expected, Color::parsePaint($color, partial: true));
            self::assertNull(Color::parse($color));
        }
    }

    public function testAColorMixKeepsFractionalChannelsAndOpacity(): void
    {
        $mix = 'color-mix(in srgb, rgb(calc(255/2) 0 0 / calc(.5)), white)';
        self::assertSame('d5aaaabf', Color::parsePaint($mix, partial: true));
        self::assertNull(Color::parse($mix));
        self::assertSame('3f0000', Color::parse('color-mix(in srgb, rgb(calc(126.6) 0 0), black)'));
        self::assertSame('ff8080', Color::parse('color-mix(in srgb, rgb(none calc(0) 0), white)'));
    }

    #[TestWith(['rgb(calc(1px) 2 3)'])]
    #[TestWith(['rgb(calc(0deg) 2 3)'])]
    #[TestWith(['rgb(calc(10% + 1) 2 3)'])]
    #[TestWith(['rgb(calc(20% + 30%), 0, 0)'])]
    #[TestWith(['rgb(10%, calc(50), 0%)'])]
    #[TestWith(['rgb(1, 2, calc(0%))'])]
    #[TestWith(['rgb(calc(1), 2, none)'])]
    #[TestWith(['rgb(1 2 3 / calc(10% + 0))'])]
    #[TestWith(['rgb(calc(10) 20 30 / 50% / .2)'])]
    #[TestWith(['rgb(calc(1) 2 3 /)'])]
    #[TestWith(['rgb(calc(1) 2 3, 1)'])]
    #[TestWith(['rgb(calc(1), 2, 3 / .5)'])]
    #[TestWith(['rgb(calc(1), 2, 3, 4, 5)'])]
    #[TestWith(['rgb(calc(1)2 3)'])]
    #[TestWith(['rgb(calc(1) 2 3))'])]
    #[TestWith(['rgb(calc(1) 2 3 / calc(1)garbage)'])]
    #[TestWith(['rgb(min(1, ) 2 3)'])]
    #[TestWith(["rgb(calc(1) 2 3\0)"])]
    public function testInvalidCalculationsAndMixedLegacyUnits(string $color): void
    {
        self::assertNull(Color::parsePaint($color, partial: true));
        self::assertNull(Color::parsePaint('color-mix(in srgb, '.$color.', white)', partial: true));
    }

    #[TestWith(['color:', false])]
    #[TestWith(['background:', false])]
    #[TestWith(['border:solid ', false])]
    #[TestWith(['outline:solid ', false])]
    #[TestWith(['text-decoration:underline ', false])]
    #[TestWith(['background:', true])]
    #[TestWith(['border:solid ', true])]
    public function testCommentsCannotReplaceSpacesAroundOperators(string $declaration, bool $mix): void
    {
        $rgb = 'rgb(calc(100 /**/+/**/ 28)/**/0 0)';
        $value = $mix ? 'color-mix(in srgb, '.$rgb.', black)' : $rgb;
        $html = '<p style="'.$declaration.$value.'">X</p>';
        $reference = str_replace($value, $mix ? '#400000' : '#800000', $html);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
        $this->expectException(InvalidArgumentException::class);
        Pdf::html(str_replace(' /**/+/**/ ', '/**/+/**/', $html));
    }

    public function testCalculatedChannelsInFeatureQueries(): void
    {
        $css = '@supports (color:rgb(calc(5 * 2) 0 0)) { p { color:green } }'
            .'@supports (color:rgb(calc(1px) 0 0)) { p { display:none } }'
            .'@supports (color:rgb(1 2 3 / calc(1 / 2))) { p { display:none } }';
        self::assertSame(Pdf::html('<p style="color:green">X</p>')->output(),
            Pdf::html('<style>'.$css.'</style><p>X</p>')->output());
    }

    public function testCalculationsWorkInShorthandsAndPageColors(): void
    {
        $rgb = 'rgb(min(128, 200) 0 0)';
        $paint = 'rgba(0, 0, 0, calc(2 / 5))';
        $html = '<style>@page {background:'.$paint.';color:'.$rgb.';@top-left {content:"A"}}'
            .'p {border:2px solid '.$rgb.';outline:1px solid '.$paint.';text-decoration:underline '.$rgb.'}</style><p>X</p>';
        $reference = str_replace([$rgb, $paint], ['#800000', '#0006'], $html);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    public function testNonFiniteValuesUseTheChannelLimits(): void
    {
        self::assertSame('ff0000', Color::parse('rgb(calc(1/0),calc(-1/0),calc(0/0))'));
        self::assertSame('ff0000', Color::parse('rgb(calc(1% / -0), 0%, 0%, calc(1 / 0))'));
        self::assertSame('0000ff', Color::parse('rgb(calc(NaN) calc(-infinity) calc(infinity))'));
        self::assertSame('transparent', Color::parsePaint('rgb(1 2 3 / calc(0 / 0))', partial: true));
    }

    public function testInvalidRgbExamplesStillFailWithPartialOpacity(): void
    {
        $source = file_get_contents(self::WPT.'color-invalid-rgb.html');
        self::assertIsString($source);
        self::assertSame(30, preg_match_all('/^\s*\["([^"]+)"/m', $source, $rows));
        foreach ($rows[1] as $value) {
            self::assertNull(Color::parsePaint($value, partial: true), $value);
        }
    }
}
