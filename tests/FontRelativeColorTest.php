<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Pdf;

final class FontRelativeColorTest extends TestCase
{
    private const string RED = 'rgb(calc(50% + 10% * sign(1em - 10px)) 0 0)';
    private const string MIX = 'color-mix(in srgb, currentColor calc(50% + 10% * sign(1em - 10px)), blue)';

    #[TestWith([9, '#600', 'transparent'])]
    #[TestWith([10, '#800000', '#00000080'])]
    #[TestWith([11, '#900', '#000'])]
    public function testColorsAtDifferentFontSizes(int $size, string $expected, string $background): void
    {
        $css = 'color:'.self::RED.';background:'.self::RED.';border:solid '.self::RED
            .';outline:solid 1px '.self::RED.';text-decoration:underline '.self::RED.';font-size:'.$size.'px';
        $html = '<p style="'.$css.'">X</p>';
        self::assertSame(Pdf::html(str_replace(self::RED, $expected, $html))->output(), Pdf::html($html)->output());

        $alpha = 'rgb(0 0 0 / calc(.5 + sign(1em - 10px) * .5))';
        $html = '<p style="font-size:'.$size.'px;background:'.$alpha.';border:solid 1px '.$alpha
            .';outline:1px solid '.$alpha.';text-decoration:underline '.$alpha.'">X</p>';
        self::assertSame(Pdf::html(str_replace($alpha, $background, $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['rgb', 22])]
    #[TestWith(['hsl', 18])]
    #[TestWith(['hwb', 4])]
    #[TestWith(['lab', 8])]
    #[TestWith(['color-function', 20])]
    public function testFontRelativeColorsFromWebPlatformTests(string $family, int $count): void
    {
        $source = file_get_contents(__DIR__.'/../proof/wpt/css/css-color/parsing/color-valid-'.$family.'.html');
        self::assertIsString($source);
        $pattern = $family === 'color-function'
            ? '/test_valid_value\("color", \x60([^\x60]+sign\(1em - 10px\)[^\x60]*)\x60/'
            : '/^\s*\["([^"]+sign\(1em - 10px\)[^"]*)",/m';
        preg_match_all($pattern, $source, $rows);
        $checked = 0;
        $pdf = static fn (int $size, string $paint) => Pdf::html(
            '<p style="background:'.$paint.';font-size:'.$size.'px">X</p>'
        )->output();
        foreach ($rows[1] as $input) {
            foreach ($family === 'color-function' ? Color::PREDEFINED : [''] as $space) {
                $value = str_replace('${colorSpace}', $space, $input);
                foreach ([9 => '-1', 10 => '0', 11 => '1'] as $size => $sign) {
                    $reference = str_replace('sign(1em - 10px)', $sign, $value);
                    self::assertSame($pdf($size, $reference), $pdf($size, $value), $value);
                }
                ++$checked;
            }
        }
        self::assertSame($count, $checked);
    }

    public function testTheCascadeSetsTheFontSizeBeforeTheColor(): void
    {
        $html = '<style>html{color:'.self::RED.';font-size:9px} p{background:'.self::RED.'; font-size:20px}'
            .'p{font-size:10px !important}</style><p style="font-size:11px">A</p>';
        $reference = '<style>html{color:#600;font-size:9px}p{background:#800000;font-size:10px}</style><p>A</p>';
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    public function testInheritedBackgroundUsesTheParentFontSizeAndTheChildTextColor(): void
    {
        $html = '<style>div{font-size:9px;background:'.self::MIX.';color:red}'
            .'p{font-size:11px;color:lime;background:inherit}p::before{content:"A";background:inherit}</style>'
            .'<div><p>X</p></div>';
        $reference = str_replace(self::MIX, 'color-mix(in srgb, currentColor 40%, blue)', $html);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    public function testPageAndMarginBoxColorsUseTheirOwnFontSizes(): void
    {
        $html = '<style>@page{font-size:9px;background:'.self::RED.';border:1px solid '.self::RED.';'
            .'@top-left{content:"A";font-size:11px;color:'.self::RED.';background:inherit}} </style>X';
        $reference = '<style>@page{font-size:9px;background:#600;border:1px solid #600;'
            .'@top-left{content:"A";font-size:11px;color:#900;background:#600}} </style>X';
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    public function testGeneratedTextAndMarkersUseTheirOwnFontSizes(): void
    {
        $html = '<style>li::before{content:"A";color:'.self::RED.';font-size:9px}'
            .'li::marker{color:'.self::RED.';font-size:10px}</style><ul><li>X</li></ul>';
        $reference = '<style>li::before{content:"A";color:#600;font-size:9px}'
            .'li::marker{color:#800000;font-size:10px}</style><ul><li>X</li></ul>';
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    public function testFontRelativeColorsInFeatureQueries(): void
    {
        $css = '@supports (color:'.self::RED.') {p{color:green}}'
            .'@supports (color:rgb(0 0 0 / sign(1em - 10px))) {p{display:none}}';
        self::assertSame(Pdf::html('<p style="color:green">X</p>')->output(),
            Pdf::html('<style>'.$css.'</style><p>X</p>')->output());
    }

    #[TestWith(['rgb(calc(10% + sign(1em - 10px)) 0 0)'])]
    #[TestWith(['rgb(calc(1 / sign(1em - 10px)) 0 0)'])]
    #[TestWith(['rgb(calc(30 + sign(1em/**/-/**/10px)) 0 0)'])]
    #[TestWith(['rgb(0 0 0 / calc(1 + sign(1em - 10px)))'])]
    #[TestWith(['rgb(0 0 0 / calc(1 - sign(1em - 10px)))'])]
    #[TestWith(['rgb(0 0 0 / abs(sign(1em - 10px)))'])]
    #[TestWith(['rgb(calc(sign(1em - 10px) + 20px) 0 0)'])]
    #[TestWith(['rgb(calc(sign(1em - 10px)) 0 0) extra'])]
    #[TestWith(['rgb(calc(sign(1em - 10px) * 1%) 0 0 / calc(.5))'])]
    public function testInvalidColorsFailEvenInInactiveRules(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">p{color:'.$value.'}</style>X');
    }

    #[TestWith([9, '#313300'])]
    #[TestWith([10, '#323300'])]
    #[TestWith([11, '#333300'])]
    #[TestWith([12, '#333200'])]
    #[TestWith([13, '#333100'])]
    public function testIndependentThresholdsInTheSameColor(int $size, string $expected): void
    {
        $color = 'rgb(calc(50 + sign(1em - 10px)) calc(50 + sign(12px - 1em)) 0)';
        $html = '<p style="font-size:'.$size.'px;color:'.$color.'">A</p>';
        self::assertSame(Pdf::html(str_replace($color, $expected, $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['1em - 10.000000000000001px', '#600'])]
    #[TestWith(['1em - 7.5pt', '#800000'])]
    #[TestWith(['1em - 9.999999999999999px', '#900'])]
    #[TestWith(['(2em - 20px) / 3', '#800000'])]
    public function testColorCalculationsUseExactFractionalLengths(string $sum, string $expected): void
    {
        $color = str_replace('1em - 10px', $sum, self::RED);
        $html = '<p style="font-size:10px;color:'.$color.'">A</p>';
        self::assertSame(Pdf::html(str_replace($color, $expected, $html))->output(), Pdf::html($html)->output());
    }
}
