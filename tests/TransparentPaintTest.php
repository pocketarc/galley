<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class TransparentPaintTest extends PaginationTestCase
{
    #[TestWith(['rgb', 6])]
    #[TestWith(['hsl', 7])]
    #[TestWith(['hwb', 7])]
    #[TestWith(['color-function', 6, 'srgb'])]
    #[TestWith(['color-function', 6, 'srgb-linear'])]
    #[TestWith(['color-function', 6, 'display-p3'])]
    #[TestWith(['color-function', 6, 'display-p3-linear'])]
    #[TestWith(['color-function', 6, 'a98-rgb'])]
    #[TestWith(['color-function', 6, 'prophoto-rgb'])]
    #[TestWith(['color-function', 6, 'rec2020'])]
    #[TestWith(['color-function', 6, 'xyz'])]
    #[TestWith(['color-function', 6, 'xyz-d50'])]
    #[TestWith(['color-function', 6, 'xyz-d65'])]
    public function testTransparentValuesFromWpt(string $model, int $count, string $space = ''): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-color/parsing/color-valid-'.$model.'.html');
        self::assertIsString($html);
        if ($model === 'color-function') {
            preg_match_all('/test_valid_value\("color", `(color\(\$\{colorSpace\} [^()]+?\))`, `color\([^()]+ \/ (?:0|none)\)/',
                $html, $cases);
        } else {
            preg_match_all('/^\s*\["([^"]+\([^()]* \/ (?:0|none)\))",/m', $html, $cases);
        }
        self::assertCount($count, $cases[1]);
        $expected = Pdf::html('<p>A</p>')->output();
        foreach ($cases[1] as $case) {
            $value = str_replace('${colorSpace}', $space, $case);
            self::assertSame(Color::TRANSPARENT, Color::parsePaint($value), $value);
            self::assertNull(Color::parse($value), $value);
            self::assertSame($expected, Pdf::html('<p style="background:'.$value.'">A</p>')->output(), $value);
        }
    }

    #[TestWith(['TrAnSpArEnT'])]
    #[TestWith(['#1230'])]
    #[TestWith(['#aB12Cd00'])]
    #[TestWith(['rgb(255 0 0 / 0%)'])]
    #[TestWith(['rgba(12, 34, 56, -1)'])]
    #[TestWith(['hsla(90deg, 100%, 50%, 0)'])]
    #[TestWith(['hwb(270 20% 40% / none)'])]
    #[TestWith(['color(srgb .4 .2 .6 / -0.1%)'])]
    public function testOnlyTheSpaceForTheBorderRemainsAcrossPages(string $value): void
    {
        $css = '@page {size:76px 40px; margin:4px} p {font:20px/24px Courier}';
        $rules = $css.'@page {background:red; background-color:'.$value.'; outline:2px solid '.$value.'}'
            .'body, p, mark {background:lime; background:'.$value.' content-box}'
            .'p {border:4px double '.$value.'; text-decoration:underline wavy '.$value.'}'
            .'mark {color:inherit; text-decoration:line-through; text-decoration-color:'.$value.'}';
        $body = '<p>AB<mark>CDEFGH</mark>IJ</p>';
        $this->assertPdfPages($rules, $body, ['ABCDE', 'FGHIJ']);
        $pdf = Pdf::html('<style>'.$rules.'</style>'.$body)->output();
        self::assertSame(Pdf::html('<style>'.$css.'p {padding:4px}</style><p>ABCDEFGHIJ</p>')->output(), $pdf);
        self::assertStringNotContainsString('/Artifact', $pdf);
        self::assertStringNotContainsString('/Wave', $pdf);
    }

    public function testTransparentLinesLeaveTheAncestorDecorationInPlace(): void
    {
        $css = '<style>p {text-decoration:navy underline dashed} ins {text-decoration-color:#0000!important;'
            .'text-decoration:overline red} del {text-decoration-color:inherit}</style>';
        $body = '<p>A<ins>B<del>C</del>D</ins>E</p>';
        self::assertSame(Pdf::html($css.'<p>ABCDE</p>')->output(), Pdf::html($css.$body)->output());
    }

    public function testChildrenCanInheritTheHiddenLineAndGiveItANewColor(): void
    {
        $css = '<style>p {text-decoration:underline double transparent} span {text-decoration:inherit;'
            .'text-decoration-color:currentColor; color:green}</style>';
        $reference = '<p>A<span style="text-decoration:underline double; color:green">B</span>C</p>';
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($css.'<p>A<span>B</span>C</p>')->output());
    }

    public function testPageRulesRestoreAnOutlineWithoutResettingItsWidthOrOffset(): void
    {
        $css = '<style>@page {outline:solid 4px transparent; outline-offset:3px}'
            .'@page :left {outline-color:navy} @page :first {outline-color:rgb(0 0 0 / 0)}</style>';
        $flow = Flow::read($css.'A', new Paper());
        self::assertNull($flow->pageOutlineFor('', 0));
        self::assertSame(['000080', 4, 3, 'solid'], $flow->pageOutlineFor('', 1));
        self::assertNull($flow->pageOutlineFor('', 2));
    }

    public function testTinyPositiveAlphaDoesNotBecomeZero(): void
    {
        foreach (['9999', str_repeat('9', 500)] as $exponent) {
            self::assertNull(Color::parsePaint("rgb(0 0 0 / 1e-$exponent)"));
            self::assertSame(Color::TRANSPARENT, Color::parsePaint("rgb(0 0 0 / -1e-$exponent)"));
            self::assertSame(Color::TRANSPARENT, Color::parsePaint("rgb(0 0 0 / 0e$exponent)"));
        }
    }

    #[TestWith(['color:#0000'])]
    #[TestWith(['background:rgb(0 0 0 / 0) red'])]
    #[TestWith(['background-color:rgba(0, 0, 0, none)'])]
    #[TestWith(['border-color:rgb(0, 0%, 0, 0)'])]
    #[TestWith(['border:solid color(srgb 1 2 / 0)'])]
    #[TestWith(['background:hwb(45% 0 0 / none)'])]
    #[TestWith(['text-decoration:underline transparent #1230'])]
    #[TestWith(['text-decoration:line-through rgba(1,2,3,.2,4)'])]
    #[TestWith(['text-decoration-color:#aabbcc0g'])]
    #[TestWith(['text-decoration-color:hsl(0 0 0 / 0 / 0)'])]
    public function testMalformedOrUnsupportedColorsStillFail(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {p {'.$rule.'}}</style>A');
    }
}
