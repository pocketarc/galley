<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Pdf;

final class CalculatedColorMixTest extends TestCase
{
    public function testCalculatedColorSharesFromWebPlatformTests(): void
    {
        $file = __DIR__.'/../proof/wpt/css/css-color/parsing/color-computed-color-mix-function.html';
        $source = file_get_contents($file);
        self::assertIsString($source);
        $pattern = '~^\s*fuzzy_test_computed_color\(`([^`$]*calc\([^`$]+)`,\s*`([^`$]+)`\)~m';
        self::assertSame(14, preg_match_all($pattern, $source, $rows, PREG_SET_ORDER));
        foreach ($rows as [, $mix, $reference]) {
            $expected = Color::parsePaint($reference, partial: true);
            self::assertNotNull($expected, $reference);
            $actual = Color::parsePaint($mix, partial: true);
            // In the reference, five sixths is rounded to 0.833333. The resulting channel is just below the
            // 212.5 midpoint. The exact channel value is rounded up to 213.
            self::assertSame(match ($reference) {
                'color(srgb 0.166667 0 0.833333 / 0.6)' => '2b00d599',
                'color(srgb 0.833333 0 0.166667 / 0.6)' => 'd5002b99',
                default => $expected,
            }, $actual, $mix);
        }
    }

    #[TestWith(['calc(100% / 4)'])]
    #[TestWith(['CALC(10% + 15%)'])]
    #[TestWith(['min(30%, 25%)'])]
    #[TestWith(['max(25%, 15%)'])]
    #[TestWith(['clamp(10%, 40%, 25%)'])]
    #[TestWith(['abs(-25%)'])]
    #[TestWith(['round(24%, 5%)'])]
    #[TestWith(['mod(-5%, 30%)'])]
    #[TestWith(['rem(55%, 30%)'])]
    #[TestWith(['calc(50% * (1in / 192px))'])]
    #[TestWith(['calc(50% * (1em / 2em))'])]
    #[TestWith(['calc(50% * (20% / 40%))'])]
    public function testCalculatedSharesCanPrecedeOrFollowAColor(string $share): void
    {
        self::assertSame('4000bf', Color::parse('color-mix(in srgb, '.$share.' red, blue)'));
        self::assertSame('4000bf', Color::parse('color-mix(in srgb, red '.$share.', blue)'));
    }

    public function testCalculatedSharesAreClampedBeforeNormalization(): void
    {
        self::assertSame('800080', Color::parse('color-mix(in srgb, red calc(150%), blue 100%)'));
        self::assertSame('0000ff', Color::parse('color-mix(in srgb, red calc(20% - 25%), blue)'));
        self::assertSame('4000bf', Color::parse('color-mix(in srgb, red calc((10% - 40%) + 55%), blue)'));
        self::assertSame('ff000080', Color::parsePaint('color-mix(in srgb, red calc(50%))', partial: true));
        self::assertNull(Color::parsePaint('color-mix(in srgb, red 150%, blue)', partial: true));
    }

    #[TestWith(['calc(50)'])]
    #[TestWith(['calc(0)'])]
    #[TestWith(['calc(50% + 0)'])]
    #[TestWith(['calc(50% + 0px)'])]
    #[TestWith(['calc(50% +10%)'])]
    #[TestWith(['calc(50% / 0)'])]
    #[TestWith(['calc(10% * 20%)'])]
    #[TestWith(['calc(10% / 20%)'])]
    #[TestWith(['calc(50%) 25%'])]
    #[TestWith(['50% calc(25%)'])]
    #[TestWith(['calc(50%) calc(25%)'])]
    #[TestWith(['max(1em, 25%)'])]
    #[TestWith(['round(5%, 0%)'])]
    #[TestWith(['calc(50%'])]
    #[TestWith(['calc(50%))'])]
    #[TestWith(['calc(1% * sign(999999999999999999em - 1px))'])]
    public function testInvalidCalculatedShares(string $weight): void
    {
        $mix = 'color-mix(in srgb, red '.$weight.', blue)';
        self::assertNull(Color::parsePaint($mix, partial: true));
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="background:'.$mix.'">X</p>');
    }

    #[TestWith(['color:'])]
    #[TestWith(['background:'])]
    #[TestWith(['border:solid '])]
    #[TestWith(['outline:solid '])]
    #[TestWith(['text-decoration:underline '])]
    public function testCalculatedSharesRespectCommentBoundaries(string $declaration): void
    {
        $mix = 'color-mix(in/**/srgb, rgb(255/**/0/**/0)/**/calc(10% /**/+/**/ 15%), blue)';
        $html = '<p style="'.$declaration.$mix.'">X</p>';
        self::assertSame(Pdf::html(str_replace($mix, '#4000bf', $html))->output(), Pdf::html($html)->output());
        $this->expectException(InvalidArgumentException::class);
        Pdf::html(str_replace(' /**/+/**/ ', '/**/+/**/', $html));
    }

    #[TestWith(['100em - 1px', '990066'])]
    #[TestWith(['(2em - 1px) * 3', '990066'])]
    #[TestWith(['1px - 2em', '660099'])]
    #[TestWith(['1px - 2em + 2em - 1px', '800080'])]
    #[TestWith(['1em - 1px', null])]
    #[TestWith(['1em - 19200px', null])]
    #[TestWith(['1em - 16px', null])]
    #[TestWith(['1em - 1rem', null])]
    #[TestWith(['min(1em, 20px) - 2px', null])]
    public function testFontSizeIndependentSigns(string $expression, ?string $expected): void
    {
        $share = 'calc(50% + sign('.$expression.') * 10%)';
        self::assertSame($expected, Color::parse('color-mix(in srgb, red '.$share.', blue)'));
    }

    public function testAColorMixCanUseTheFinalTextColorAndACalculatedShare(): void
    {
        $mix = 'color-mix(in srgb, currentColor calc(100% / 4), blue)';
        $html = '<p style="background:'.$mix.';color:red">X</p>';
        self::assertSame(Pdf::html(str_replace($mix, '#4000bf', $html))->output(), Pdf::html($html)->output());
    }

    public function testFeatureQueriesValidateTheResultOfTheCalculation(): void
    {
        $css = '@supports (color:color-mix(in srgb, red calc(25%), blue)) { p { color:green } }'
            .'@supports (color:color-mix(in srgb, red calc(25))) { p { display:none } }';
        self::assertSame(Pdf::html('<p style="color:green">X</p>')->output(),
            Pdf::html('<style>'.$css.'</style><p>X</p>')->output());
    }

    public function testMathFunctionsRetainThePercentageUnit(): void
    {
        $share = 'calc(100% / 3)';
        $mix = 'color-mix(in srgb, red '.$share.', lime '.$share.', blue '.$share.')';
        self::assertSame('555555', Color::parse($mix));
        self::assertNull(Color::parse('color-mix(in srgb, red sign(25%), blue)'));
        self::assertNull(Color::parse('color-mix(in srgb, calc(25%) red 50%, blue)'));
    }

    public function testTheCalculationLimitsAlsoApplyToColorShares(): void
    {
        foreach ([32, 33] as $count) {
            $groups = str_repeat('calc(', $count).'25%'.str_repeat(')', $count);
            $terms = 'calc('.implode(' + ', array_fill(0, $count, '1%')).')';
            self::assertSame($count === 32 ? '4000bf' : null, Color::parse('color-mix(in srgb, red '.$groups.', blue)'));
            self::assertSame($count === 32 ? '5200ad' : null, Color::parse('color-mix(in srgb, red '.$terms.', blue)'));
        }
    }
}
