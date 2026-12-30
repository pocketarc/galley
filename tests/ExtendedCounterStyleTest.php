<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\CounterExtension;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Pdf;

final class ExtendedCounterStyleTest extends TestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/css-counter-styles/counter-style-at-rule/';

    private function label(string $rules, string $name, int $number): string
    {
        $css = '@page {counter-set:page '.$number.'; @top-left {content:counter(page, '.$name.')}}';
        $bytes = Pdf::html('<style>'.$css.'</style><style>'.$rules.'</style>X')->output();
        self::assertSame(1, preg_match('~/Artifact << /Type /Pagination >> BDC\nBT\n.*?<([0-9a-f]+)> Tj~s', $bytes, $printed));
        self::assertStringContainsString('/PageLabels << /Nums [0 << /P <'.$printed[1].'> >>] >>', $bytes);

        return hex2bin($printed[1]);
    }

    private function upstream(string $name): array
    {
        $source = file_get_contents(self::WPT.$name.'.html');
        $reference = file_get_contents(self::WPT.$name.'-ref.html');
        self::assertIsString($source);
        self::assertIsString($reference);
        self::assertSame(1, preg_match('~<style[^>]*>(.*?)</style>~s', $source, $block));

        return [$block[1], $reference];
    }

    public function testUpstreamInheritedRomanStylesKeepSeparateRanges(): void
    {
        [$css, $reference] = $this->upstream('system-extends');
        foreach (['a' => 'Chapter', 'b' => 'Section'] as $name => $prefix) {
            preg_match_all('~<div>'.$prefix.' (.*?)\.&nbsp;</div>~', $reference, $values);
            self::assertCount(10, $values[1]);
            foreach ($values[1] as $index => $value) {
                self::assertSame($value, $this->label($css, $name, $index - 2));
            }
        }
    }

    public function testUpstreamRangesCanExtendTheRomanAlgorithmPastItsDefaultLimits(): void
    {
        [$css, $reference] = $this->upstream('descriptor-range');
        preg_match_all('~<div>(.*?)\.&nbsp;</div>~', $reference, $values);
        self::assertCount(17, $values[1]);
        foreach ([...range(-3, 11), 3999, 4000] as $index => $number) {
            self::assertSame($values[1][$index], $this->label($css, 'a', $number));
        }
    }

    public function testUpstreamFixedSystemsKeepTheFirstValue(): void
    {
        [$css, $reference] = $this->upstream('system-extends-fixed');
        self::assertSame(1, preg_match('~<style[^>]*>(.*?)</style>~s', $reference, $block));
        foreach (['1', '2', 'Y', 'E', 'S', '6'] as $i => $expected) {
            self::assertSame($expected, $this->label($block[1], 'a', $i + 1));
            self::assertSame($expected, $this->label($css, 'b', $i + 1));
        }
    }

    public function testUpstreamCyclesAndUndefinedNamesUseDecimalAsTheBase(): void
    {
        [$css, $reference] = $this->upstream('system-extends-invalid');
        preg_match_all('/@counter-style (\w) \{([^}]+)\}/', $css, $rules, PREG_SET_ORDER);
        self::assertCount(7, $rules);
        preg_match_all('~<div>(.*?)</div>~', $reference, $rows);
        self::assertSame(['a1b', '2b', 'c3.&nbsp;', 'd4.&nbsp;', 'e5.&nbsp;'], $rows[1]);
        $valid = implode('', array_column(array_slice($rules, 0, 5), 0));
        foreach (['1', '2', 'c3', '4', '5'] as $index => $expected) {
            self::assertSame($expected, $this->label($valid, $rules[$index][1], $index + 1));
        }
        foreach (array_slice($rules, 5) as [$rule]) {
            try {
                Pdf::html('<style>'.$rule.'</style>X');
                self::fail($rule);
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('@counter-style', $error->getMessage());
            }
        }
    }

    public function testAnInheritedFallbackInPrintAndInTheViewer(): void
    {
        $path = __DIR__.'/../proof/fixtures/extended-counter-styles-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $pdf = Pdf::html($html);
        self::assertCount(3, $pdf->papers);
        $bytes = $pdf->output();
        self::assertStringContainsString('/PageLabels << /Nums [0 << /P <49> >> 1 << /P <4949> >>'
            .' 2 << /P <303033> >>] >>', $bytes);
        preg_match_all('/^stream\n(.*?)endstream/ms', $bytes, $actual);
        preg_match_all('/^stream\n(.*?)endstream/ms', Pdf::html($reference)->output(), $expected);
        self::assertSame($expected[1], $actual[1]);
        foreach ([['North', 'I', '0001'], ['South', 'II', '0002'], ['East', '003', '0003']] as $index => $row) {
            preg_match_all('/<([0-9a-f]+)> Tj/', $actual[1][$index], $matches);
            self::assertSame($row, array_map(hex2bin(...), $matches[1]));
        }
    }

    #[TestWith(['decimal', 12, '12'])]
    #[TestWith(['DECIMAL-LEADING-ZERO', 3, '03'])]
    #[TestWith(['upper-alpha', 27, 'AA'])]
    #[TestWith(['lower-alpha', 28, 'ab'])]
    #[TestWith(['lower-latin', 27, 'aa'])]
    #[TestWith(['upper-latin', 28, 'AB'])]
    #[TestWith(['lower-roman', 999, 'cmxcix'])]
    #[TestWith(['upper-roman', 4, 'IV'])]
    #[TestWith(['upper-roman', 4000, '4000'])]
    #[TestWith(['upper-roman;range:auto', 4000, 'MMMM'])]
    #[TestWith(['lower-roman;range:infinite infinite;negative:"(" ")"', -9, '(ix)'])]
    #[TestWith(['lower-roman;range:infinite infinite;fallback:decimal-leading-zero', 0, '00'])]
    #[TestWith(['unknown;pad:4 "0"', -3, '-003'])]
    public function testBuiltInStyles(string $base, int $number, string $expected): void
    {
        self::assertSame($expected, $this->label('@counter-style A {SYSTEM:EXTENDS '.$base.'}', 'A', $number));
    }

    #[TestWith(['disc'])]
    #[TestWith(['lower-greek'])]
    #[TestWith(['Arabic-Indic'])]
    #[TestWith(['cjk-ideographic'])]
    public function testUnsupportedPredefinedBasesRequireADefinition(string $base): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->label('@counter-style Header {system:extends '.$base.'}', 'Header', 1);
    }

    public function testOnlyMatchingDefinitionsCanSupplyAnUnsupportedBase(): void
    {
        $css = '@counter-style Header {system:extends LOWER-GREEK;pad:2 X}';
        $base = '@counter-style lower-greek {system:fixed;symbols:G}';
        self::assertSame('XG', $this->label($css.'</style><style>'.$base, 'Header', 1));
        $this->expectException(InvalidArgumentException::class);
        $this->label($css.'@media screen {'.$base.'}', 'Header', 1);
    }

    public function testLatinBasesFollowAlphabeticDefinitionsUnlessRedefined(): void
    {
        $css = '@counter-style Header {system:extends UPPER-LATIN}'
            .'@counter-style upper-alpha {system:extends Base}'
            .'@counter-style Base {system:cyclic;symbols:Y}';
        self::assertSame('Y', $this->label($css, 'Header', 4));
        self::assertSame('Z', $this->label($css.'@counter-style upper-latin {system:cyclic;symbols:Z}', 'Header', 4));
    }

    public function testALatinBaseCanBeRedefinedAfterParsingTheExtension(): void
    {
        $header = Declarations::counterStyle('Header', 'system:extends upper-latin', []);
        $latin = Declarations::counterStyle('upper-latin', 'system:cyclic;symbols:Y', []);
        $styles = CounterExtension::resolve(['Header' => $header, 'upper-latin' => $latin]);
        self::assertSame('Y', $styles['Header']->format(4));
    }

    #[TestWith(['upper-roman', '', 'IV', '/S /R /St 4'])]
    #[TestWith(['lower-latin', '', 'd', '/S /a /St 4'])]
    #[TestWith(['decimal-leading-zero', '', '04', '/S /D /P (0) /St 4'])]
    #[TestWith(['upper-roman', 'range:1 5', 'IV', '/S /D /St 4'])]
    #[TestWith(['upper-roman', 'fallback:lower-alpha', 'IV', '/S /D /St 4'])]
    public function testViewerLabelsCompareBuiltInAndExtendedStylesInEitherOrder(
        string $base,
        string $descriptors,
        string $printed,
        string $viewer,
    ): void {
        foreach ([['Header', $base], [$base, 'Header']] as [$top, $bottom]) {
            $html = '<style>@counter-style Header {system:extends '.$base.';'.$descriptors.'}'
                .'@page {counter-set:page 4;@top-left {content:counter(page,'.$top.')}'
                .'@bottom-right {content:counters(page,".",'.$bottom.')}}</style>X';
            $bytes = Pdf::html($html)->output();
            self::assertSame(2, substr_count($bytes, '<'.bin2hex($printed).'> Tj'));
            self::assertStringContainsString('/PageLabels << /Nums [0 << '.$viewer.' >>] >>', $bytes);
        }
    }

    public function testTheLastActiveBaseSuppliesEveryUnspecifiedDescriptor(): void
    {
        $css = '@counter-style A {system:extends B;pad:4 X}'
            .'@counter-style B {system:extends C;range:infinite 10}'
            .'@counter-style C {system:cyclic;symbols:Old}'
            .'@media print {@counter-style C {system:numeric;symbols:X Y;range:1 1;negative:"(" ")";fallback:D}}'
            .'@counter-style D {system:extends upper-roman}'
            .'@media screen {@counter-style C {system:extends A}}';
        self::assertSame('(XY)', $this->label($css, 'A', -1));
        self::assertSame('XXYX', $this->label($css, 'A', 2));
        self::assertSame('XI', $this->label($css, 'A', 11));
        self::assertSame('II', $this->label($css, 'C', 2));
    }

    public function testDerivedStylesCanResetInheritedValues(): void
    {
        $css = '@counter-style A {system:extends decimal;pad:5 X;negative:N;range:1 2;fallback:upper-roman}'
            .'@counter-style B {system:extends A;pad:0 "";negative:"-";range:auto}'
            .'@counter-style C {system:extends A;fallback:decimal}';
        self::assertSame('-2', $this->label($css, 'B', -2));
        self::assertSame('III', $this->label($css, 'A', 3));
        self::assertSame('3', $this->label($css, 'C', 3));
    }

    public function testEachMemberOfACycleExtendsDecimalIndependently(): void
    {
        $css = '@counter-style Child {system:extends A;negative:N}'
            .'@counter-style A {system:extends B;pad:4 "0"}'
            .'@counter-style B {system:extends C;pad:3 x}'
            .'@counter-style C {system:extends A;negative:C}';
        self::assertSame('N001', $this->label($css, 'Child', -1));
        self::assertSame('-001', $this->label($css, 'A', -1));
        self::assertSame('-x1', $this->label($css, 'B', -1));
        self::assertSame('C1', $this->label($css, 'C', -1));
    }

    public function testBuiltInNamesRespectRedefinitionsAndCustomNamesKeepTheirCase(): void
    {
        $css = '@counter-style Label {system:extends UPPER-ROMAN}'
            .'@counter-style upper-roman {system:fixed 3;symbols:Y E S}'
            .'@counter-style Reference {system:extends label}';
        self::assertSame('Y', $this->label($css, 'Label', 3));
        self::assertSame('3', $this->label($css, 'Reference', 3));
    }

    public function testALongChainResolvesEveryStyleIncludingTheSharedBase(): void
    {
        $rules = [];
        for ($i = 0; $i < 2000; ++$i) {
            $name = 'Step'.$i;
            $rules[$name] = Declarations::counterStyle($name, 'system:extends Step'.($i + 1), []);
        }
        $rules['Step2000'] = Declarations::counterStyle('Step2000', 'system:fixed 2;symbols:Final', []);
        $styles = CounterExtension::resolve($rules);
        self::assertCount(2001, $styles);
        foreach (['Step0', 'Step999', 'Step1999', 'Step2000'] as $key) {
            self::assertSame('Final', $styles[$key]->format(2));
        }
    }

    #[TestWith(['system:extends'])]
    #[TestWith(['system:extends A B'])]
    #[TestWith(['system:extends "A"'])]
    #[TestWith(['system:extends initial'])]
    #[TestWith(['system:extends disc'])]
    #[TestWith(['system:extends lower-greek;system:extends decimal'])]
    #[TestWith(['system:extends none'])]
    #[TestWith(['system:extends 9C'])]
    #[TestWith(['system:extends other;symbols:X'])]
    #[TestWith(['system:extends other;additive-symbols:1 X'])]
    public function testMalformedExtensionsFailInInactiveMedia(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">@counter-style A {'.$css.'}</style>X');
    }
}
