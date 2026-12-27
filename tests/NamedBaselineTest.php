<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Pdf;

final class NamedBaselineTest extends PaginationTestCase
{
    public function testNamedBaselinesMatchExplicitShifts(): void
    {
        $base = __DIR__.'/../proof/fixtures/named-baselines-';
        $html = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['alignment-baseline', 'valid', 9, 9, false])]
    #[TestWith(['alignment-baseline', 'valid', 9, 9, true])]
    #[TestWith(['alignment-baseline', 'invalid', 6, 0, false])]
    #[TestWith(['alignment-baseline', 'invalid', 6, 0, true])]
    #[TestWith(['alignment-baseline', 'computed', 9, 9, false])]
    #[TestWith(['alignment-baseline', 'computed', 9, 9, true])]
    #[TestWith(['baseline-shift', 'valid', 9, 9, false])]
    #[TestWith(['baseline-shift', 'valid', 9, 9, true])]
    #[TestWith(['baseline-shift', 'invalid', 5, 0, false])]
    #[TestWith(['baseline-shift', 'invalid', 5, 0, true])]
    #[TestWith(['baseline-shift', 'computed', 8, 8, false])]
    #[TestWith(['baseline-shift', 'computed', 8, 8, true])]
    public function testUpstreamBaselineLonghands(
        string $name, string $kind, int $count, int $supported, bool $variable,
    ): void {
        $base = __DIR__.'/../proof/wpt/css/css-inline/parsing/';
        $html = file_get_contents($base.$name.'-'.$kind.'.html');
        self::assertIsString($html);
        self::assertSame($count, preg_match_all('/test_'.$kind.'_value\("'.$name.'", "([^"]+)"/', $html, $cases));
        $accepted = 0;
        foreach ($cases[1] as $value) {
            $rule = $variable ? '--part:'.$value.';'.$name.':var(--part)' : $name.':'.$value;
            $css = 'body {font:20px Times} span {font:40px/50px Times;'.$rule.'}';
            $expected = $kind === 'invalid' ? null : match ($value) {
                'baseline', 'alphabetic', '0' => 0,
                'text-top' => -15,
                'text-bottom', 'ideographic' => 5,
                'middle', 'central', 'mathematical' => -5,
                'hanging' => -12,
                '-10px', 'calc(10px - 0.5em)' => -10,
                '20%' => 10,
                'calc(2em + 3ex)' => 134,
                'sub' => -4,
                'super' => 7,
                'top' => -17,
                'center' => -5,
                'bottom' => 8,
                default => self::fail($value),
            };
            try {
                [[$line]] = $this->pages('A<span>B</span>C', $css, '@page {margin:0}');
                self::assertNotNull($expected, $css);
                self::assertSame($expected === 0 ? [] : [1 => $expected, 2 => 0], $line->riseChanges, $css);
                ++$accepted;
            } catch (InvalidArgumentException $error) {
                self::assertNull($expected, $css.' '.$error->getMessage());
            }
        }
        self::assertSame($supported, $accepted);
    }

    #[TestWith(['baseline-shift:2px!important;vertical-align:var(--position)', 14])]
    #[TestWith(['vertical-align:var(--position);alignment-baseline:var(--anchor)', 2])]
    #[TestWith(['baseline-shift:var(--rise)!important;vertical-align:var(--position)', 16])]
    #[TestWith(['vertical-align:var(--position);baseline-shift:var(--missing)', 12])]
    #[TestWith(['vertical-align:var(--position);vertical-align:var(--missing)', 0])]
    #[TestWith(['vertical-align:var(--position);baseline-source:var(--source,last)', 18])]
    #[TestWith(['vertical-align:var(--position);baseline-shift:calc(var(--rise) + 2px)', 18])]
    public function testBaselineVariablesRespectTheWinningLonghands(string $rule, int $expected): void
    {
        $css = 'body {font:32px Courier;--position:text-top 6px;--anchor:text-bottom;--rise:4px}'
            .'span {font:16px Courier;'.$rule.'}';
        [[$line]] = $this->pages('A<span>B</span>C', $css, '@page {margin:0}');
        self::assertSame($expected === 0 ? [] : [1 => $expected, 2 => 0], $line->riseChanges);
    }

    public function testGeneratedTextUsesItsOwnLineHeightForVariableShifts(): void
    {
        $css = 'p {--shift:25%} p::before {content:"A";font:12px/16px Courier;baseline-shift:var(--shift)}';
        [[$line]] = $this->pages('<p>B</p>', $css, '@page {margin:0}');
        self::assertSame('AB', $line->text);
        self::assertSame([4, 0], $line->riseChanges);
    }

    #[TestWith(['span {--anchor:middle central;vertical-align:var(--anchor)}'])]
    #[TestWith(['span {baseline-source:var(--source,first last)}'])]
    #[TestWith(['p {baseline-shift:var(--rise,2px)}'])]
    #[TestWith(['p {z-index:var(--level,1)}'])]
    #[TestWith(['@page {vertical-align:var(--edge,top)}'])]
    #[TestWith(['@page {@top-center {content:"A";vertical-align:var(--edge,25%)}}'])]
    #[TestWith(['@page {@top-center {content:"A";baseline-shift:var(--rise,2px)}}'])]
    public function testInvalidAlignmentVariablesFailAfterSubstitution(string $rules): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$rules.'</style><p><span>A</span></p>');
    }

    #[TestWith(['vertical-align:text-top 2px;baseline-shift:4px', 16])]
    #[TestWith(['vertical-align:text-top 2px;alignment-baseline:text-bottom', -2])]
    #[TestWith(['baseline-shift:4px!important;vertical-align:text-top', 16])]
    #[TestWith(['alignment-baseline:text-top!important;vertical-align:2px', 14])]
    #[TestWith(['alignment-baseline:text-top;vertical-align:2px', 2])]
    #[TestWith(['baseline-shift:4px;vertical-align:text-top', 12])]
    #[TestWith(['vertical-align:text-top 2px;alignment-baseline:initial', 2])]
    #[TestWith(['vertical-align:text-top 2px;baseline-shift:unset', 12])]
    #[TestWith(['vertical-align:text-top 2px;vertical-align:initial', 0])]
    #[TestWith(['vertical-align:first middle super;vertical-align:unset', 0])]
    public function testTheShorthandResetsOnlyTheComponentsItWins(string $style, int $rise): void
    {
        $css = 'body {font:32px Courier} span {font:16px Courier;'.$style.'}';
        [[$line]] = $this->pages('A<span>B</span>C', $css, '@page {margin:0}');
        self::assertSame($rise === 0 ? [] : [1 => $rise, 2 => 0], $line->riseChanges);
    }

    #[TestWith(['vertical-align:inherit', 22])]
    #[TestWith(['alignment-baseline:inherit', 20])]
    #[TestWith(['alignment-baseline:inherit;baseline-shift:3px', 23])]
    public function testInheritedBaselinesUseEachPairsFonts(string $rule, int $expected): void
    {
        $css = 'p {font:32px Courier} span {font:16px Courier;vertical-align:text-top 2px}'
            .'i {font:8px Courier;'.$rule.'}';
        [[$line]] = $this->pages('<p>A<span>B<i>C</i>D</span>E</p>', $css, '@page {margin:0}');
        self::assertSame([1 => 14, 2 => $expected, 3 => 14, 4 => 0], $line->riseChanges);
    }

    public function testTheShiftCanBeInheritedWithoutTheBaseline(): void
    {
        $css = 'p {font:32px Courier} span {font:16px/20px Courier;vertical-align:text-top 10%}'
            .'i {font:8px/10px Courier;baseline-shift:inherit}';
        [[$line]] = $this->pages('<p>A<span>B<i>C</i>D</span>E</p>', $css, '@page {margin:0}');
        self::assertSame([1 => 14, 2 => 16, 3 => 14, 4 => 0], $line->riseChanges);
    }

    public function testGeneratedTextUsesTheSurroundingFont(): void
    {
        $css = 'p {font:32px Courier} p::before {font:16px Courier;content:"A";'
            .'alignment-baseline:text-top;baseline-shift:2px}';
        [[$line]] = $this->pages('<p>B</p>', $css, '@page {margin:0}');
        self::assertSame('AB', $line->text);
        self::assertSame([14, 0], $line->riseChanges);
    }

    public function testBaselineAlignmentCanChangeThePageBreak(): void
    {
        $body = 'A<span>B</span>C<br>Next';
        $css = 'body {font:24px/30px Courier} span {font:12px/18px Courier;vertical-align:text-top}';
        $page = '@page {size:150px 60px;margin:0}';
        self::assertSame([[['ABC', 0, 22]], [['Next', 0, 21]]], $this->lines($this->pages($body, $css, $page)));
        self::assertSame([[['ABC', 0, 22], ['Next', 0, 52]]],
            $this->lines($this->pages($body, $css, str_replace('60px', '61px', $page))));
    }

    #[TestWith(['p {alignment-baseline:middle}'])]
    #[TestWith(['p {baseline-shift:sub}'])]
    #[TestWith(['br {baseline-source:first}'])]
    #[TestWith(['@page {baseline-shift:1px}'])]
    #[TestWith(['@page {@top-center {content:"A";alignment-baseline:middle}}'])]
    #[TestWith(['span {vertical-align:middle central}'])]
    #[TestWith(['span {vertical-align:first auto}'])]
    #[TestWith(['span {baseline-source:middle}'])]
    #[TestWith(['span {baseline-source:first last}'])]
    #[TestWith(['span {baseline-shift:calc(1px +/**/1px)}'])]
    #[TestWith(['span {baseline-shift:1.5px}'])]
    #[TestWith(['span {baseline-shift:baseline}'])]
    public function testInlineBaselinePropertiesRejectUnsupportedValuesAndContexts(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$rule.'</style><p><span>X</span><br></p>');
    }

    public function testTheMathematicalBaselineUsesTheMinusSignInEachFace(): void
    {
        foreach (Font::cases() as $font) {
            [$bottom, $top] = match ($font) {
                Font::Courier, Font::CourierOblique => [232, 283],
                Font::CourierBold, Font::CourierBoldOblique => [203, 313],
                Font::Helvetica, Font::HelveticaOblique => [216, 289],
                Font::HelveticaBold, Font::HelveticaBoldOblique => [197, 309],
                Font::TimesRoman, Font::TimesItalic => [220, 286],
                Font::TimesBold, Font::TimesBoldItalic => [209, 297],
            };
            self::assertSame($bottom + $top, $font->twiceMathAxis(), $font->value);
        }
    }

    #[TestWith(['32px Helvetica', '16px Courier', 5])]
    #[TestWith(['24px Courier', '12px Courier', 3])]
    #[TestWith(['12px Courier', '24px Courier', -3])]
    #[TestWith(['40px Times', '40px Helvetica', -1])]
    public function testMiddleUsesBothFontsBeforeRounding(string $parent, string $child, int $rise): void
    {
        $css = 'body {font:'.$parent.'} span {font:'.$child.';vertical-align:middle}';
        [[$line]] = $this->pages('A<span>B</span>C', $css, '@page {margin:0}');
        self::assertSame([1 => $rise, 2 => 0], $line->riseChanges);
    }

    #[TestWith(['text-top', 12])]
    #[TestWith(['text-bottom', -4])]
    #[TestWith(['hanging', 10])]
    #[TestWith(['central', 4])]
    public function testFontMetricsIgnoreExtraLineSpacing(string $alignment, int $rise): void
    {
        foreach (['18px', '36px', '54px'] as $height) {
            $css = 'body {font:32px/48px Courier} span {font:16px/'.$height.' Courier;vertical-align:'.$alignment.'}';
            [[$line]] = $this->pages('A<span>B</span>C', $css, '@page {margin:0}');
            self::assertSame([1 => $rise, 2 => 0], $line->riseChanges);
        }
    }

    public function testBaselineSourceKeepsOneBaselinePerInlineFragment(): void
    {
        $html = '<p style="font:24px Courier">A<span style="font:12px Courier;vertical-align:middle">B<br>C</span>D</p>';
        $reference = Pdf::html($html)->output();
        foreach (['first', 'last', 'auto', 'initial', 'unset', 'inherit'] as $source) {
            $style = 'vertical-align:middle;baseline-source:'.$source;
            self::assertSame($reference, Pdf::html(str_replace('vertical-align:middle', $style, $html))->output());
        }
    }
}
