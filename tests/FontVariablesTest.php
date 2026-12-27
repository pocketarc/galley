<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class FontVariablesTest extends TestCase
{
    private function compare(string $css, string $reference, string $html = '<p>X<br>Y</p>'): void
    {
        $pdf = static fn (string $style) => Pdf::html('<style>'.$style.'</style>'.$html)->output();
        self::assertSame($pdf($reference), $pdf($css));
    }

    // The upstream test uses Ahem, which Galley does not embed. Times Roman makes family selection visible.
    // The second case replaces a zero `font-size` with a supported size before applying the longhand override.
    #[TestWith(['--foo: "Times Roman"; font-family: var(--foo); font-size: 150px; line-height: 1;'])]
    #[TestWith(['--foo: 1px "Times Roman"; font: var(--foo); font-size: 150px; line-height: 150px;'])]
    #[TestWith(['--foo: "Times Roman", sans-serif; font: 150px/1 var(--foo);'])]
    #[TestWith(['--foo: "Times Roman"; font: 150px/1 var(--foo), sans-serif;'])]
    #[TestWith(['--foo: 1 "Times Roman"; font: 150px/var(--foo);'])]
    #[TestWith(['--foo: 150px/1 "Times Roman"; font: var(--foo);'])]
    public function testFontDeclarationsAdaptedFromWebPlatformTests(string $css): void
    {
        $this->compare('p{'.$css.'}', 'p{font:150px/1 Times}');
    }

    public function testVariablesCanSupplyEachFontProperty(): void
    {
        $this->compare('p{--style:italic;--face:"Times Roman";--weight:700;--size:20px;--step:1.5;'
            .'font-style:var(--style);font-family:var(--face);font-weight:var(--weight);'
            .'font-size:var(--size);line-height:var(--step)}', 'p{font:italic bold 20px/30px Times}');
    }

    public function testQuotedFamiliesKeepTheirMeaningAcrossStyleElements(): void
    {
        $input = '<style>:root{--face:"明朝","Times Roman";--label:italic 16px var(--face)}</style>'
            .'<style>p{font:var(--label,"Helvetica")}p::before{content:"A"}</style>'
            .'<p style="font-family:var(--face,\'Courier\')">X</p>'
            .'<p style="--face: \'Helvetica\'; font:var(--label)">Y</p>';
        $reference = '<style>p{font:italic 16px Times}p::before{content:"A"}</style><p>X</p><p>Y</p>';
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($input)->output());
        $this->compare('p{--face:"serif",Helvetica;font-family:var(--face)}', 'p{font-family:Helvetica}');
        $this->compare('p{--face:"var(--bad);color:red",Times;font-family:var(--face)}', 'p{font-family:Times}');
    }

    public function testEscapedFamilyNamesSurviveSubstitution(): void
    {
        $input = '<style>:root{--family:Times\ Roman}</style><style>p{font:16px var(--family, "Helvetica")}</style><p>X</p>';
        self::assertSame(Pdf::html('<p style="font:16px Times">X</p>')->output(), Pdf::html($input)->output());
        $this->compare('p{--face:T\69 mes;font:16px var(--face)}', 'p{font:16px Times}');
    }

    public function testFontShorthandAndLonghandsCompeteIndependently(): void
    {
        $this->compare('p{--heading:bold 24px/1.5 "Times Roman";font-style:italic!important;'
            .'font:var(--heading);font-size:20px}', 'p{font:italic bold 20px/30px Times}');
        $this->compare('p{--f:16px serif;font:var(--f)!important;font-weight:bold}', 'p{font:16px Times}');
    }

    public function testMissingVariablesRestoreTheInheritedFont(): void
    {
        $this->compare('body{font:bold 18px/1.5 Times}p{font:italic 16px Courier;font:var(--missing)}',
            'body{font:bold 18px/1.5 Times}');
        $this->compare('p{font:var(--fallback, italic 16px/2 "Times Roman")}', 'p{font:italic 16px/32px Times}');
    }

    public function testFontVariablesUseTheParentSize(): void
    {
        $this->compare(':root{--size:125%;--step:1.5em}body{font:16px Times}p{font:var(--size)/var(--step) serif}',
            'body{font:16px Times}p{font:20px/30px Times}');
    }

    public function testGeneratedTextAndMarkersUseFontVariables(): void
    {
        $this->compare('li{--font:bold 12px/16px "Helvetica"}li::marker{font:var(--font)}'
            .'li::before{content:"A";font:var(--font)}',
            'li::marker{font:bold 12px/16px Helvetica}li::before{content:"A";font:bold 12px/16px Helvetica}',
            '<ul><li>X</li></ul>');
    }

    public function testVariableFontSizesSetTheColorAndPageDimensions(): void
    {
        $this->compare(':root{--size:20px;font-size:var(--size)}@page{size:12rem 8rem;margin:1rem}'
            .'p{font-size:calc(var(--size) / 2);color:rgb(calc(50% + 10% * sign(1em - 10px)) 0 0)}',
            ':root{font-size:20px}@page{size:240px 160px;margin:20px}p{font-size:10px;color:#800000}');
    }

    #[TestWith(['--size:16;font-size:var(--size)px'])]
    #[TestWith(['--size:0px;font-size:var(--size)'])]
    #[TestWith(['--n:10px;font-weight:var(--n)'])]
    #[TestWith(['--f:"serif";font-family:var(--f,Times)'])]
    #[TestWith(['--f:italic 20px;font:var(--f)'])]
    #[TestWith(['--f:"navy";color:var(--f)'])]
    public function testUnsupportedFontValuesStillFailAfterSubstitution(string $style): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>p{'.$style.'}</style><p>X</p>');
    }

    public function testVariableFontFeatureQueries(): void
    {
        $this->compare('@supports (font:var(--f)) and (font-family:var(--face, "Times Roman"))'
            .'{p{color:green}}@supports (font-size:var(size)){p{display:none}}', 'p{color:green}');
    }

    public function testFontVariablesMatchTheReference(): void
    {
        $base = __DIR__.'/../proof/fixtures/font-variables-';
        $html = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame(['Books', 'and ink', 'One two', 'three four', 'One two three four'], array_column($lines, 'text'));
        self::assertSame([Font::TimesBold, Font::TimesBold, Font::Courier, Font::Courier, Font::Helvetica],
            array_column($lines, 'font'));
        self::assertSame(30, $lines[1]->baselinePx - $lines[0]->baselinePx);
    }
}
