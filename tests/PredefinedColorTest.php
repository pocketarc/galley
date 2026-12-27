<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Pdf;

final class PredefinedColorTest extends TestCase
{
    #[TestWith(['a98-rgb .5 .5 .5', '818181'])]
    #[TestWith(['prophoto-rgb .5 .5 .5', '929292'])]
    #[TestWith(['rec2020 .5 .5 .5', '787878'])]
    #[TestWith(['prophoto-rgb .01 .01 .01', '020202'])]
    #[TestWith(['prophoto-rgb .02 .03125 .04', '01070b'])]
    #[TestWith(['a98-rgb -.1 .6 .4', '00906a'])]
    #[TestWith(['prophoto-rgb -.1 .6 .4', '009f7d'])]
    #[TestWith(['rec2020 -.1 .6 .4', '008c65'])]
    #[TestWith(['REC2020 none 12.5% 5e-1 / 100%', '002650'])]
    #[TestWith(['xyz 21.6595% .1459994 .594365', '7654cd'])]
    #[TestWith(['XYZ-D65 .216595 .1459994 .594365', '7654cd'])]
    #[TestWith(['xyz-d50 .2004941 .140872 .4470838 / 1', '7654cd'])]
    #[TestWith(['xyz-d50 .216595 .1459994 .594365', '6c54e9'])]
    public function testPredefinedColors(string $arguments, string $expected): void
    {
        self::assertSame($expected, Color::parse("color($arguments)"));
    }

    public function testWhitePoints(): void
    {
        self::assertSame('74ffbc', Color::parse('color(xyz-d50 0 1 0)'));
        self::assertSame('73ffbc', Color::parse('color(xyz-d65 0 1 0)'));
        self::assertSame(Color::parse('color(srgb -1.23401555815 1.3283793108 -.51581960224)'),
            Color::parse('color(xyz-d50 0 1 0)'));
        self::assertSame(Color::parse('color(xyz-d65 0 1 0)'), Color::parse('color(xyz 0 1 0)'));
    }

    public function testLargeCoordinates(): void
    {
        foreach (['a98-rgb', 'prophoto-rgb', 'rec2020', 'xyz', 'xyz-d50', 'xyz-d65'] as $space) {
            self::assertSame('ffffff', Color::parse("color($space 1.79e308 0 0)"));
            self::assertSame('000000', Color::parse("color($space -1.79e308 0 0)"));
            self::assertNull(Color::parsePaint("color($space 1e999 0 0 / none)"));
        }
    }

    #[TestWith(['color(a98rgb 1 1 1)'])]
    #[TestWith(['color(prophoto 0 1 0)'])]
    #[TestWith(['color(rec-2020 0 1 0)'])]
    #[TestWith(['color(rec2020 1 0 0 / .5)'])]
    #[TestWith(['color(xyz-d60 1 0 0)'])]
    #[TestWith(['color(xyz-d50 0, 1, 0)'])]
    #[TestWith(['color(xyz-d65 0 1deg 0 / 0)'])]
    #[TestWith(['color(lab 50 0 0)'])]
    public function testInvalidValues(string $input): void
    {
        self::assertNull(Color::parsePaint($input));
    }

    public function testPrintedLabels(): void
    {
        $path = __DIR__.'/../proof/fixtures/xyz-white-points-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    public function testFeatureQueries(): void
    {
        $css = '@supports (color:color(rec2020 1 0 0)) and (background:color(xyz-d50 0 1 0)) {'
            .'p {color:contrast-color(color(prophoto-rgb 0 0 0)); background:light-dark(color(a98-rgb .4 .6 .8),red)}}'
            .'@supports (color:color(xyz-d60 1 0 0)) {p {display:none}}';
        self::assertSame(Pdf::html('<p style="background:#439acf; color:white">X</p>')->output(),
            Pdf::html('<style>'.$css.'</style><p>X</p>')->output());
    }
}
