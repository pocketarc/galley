<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\CounterExtension;
use PocketArc\Galley\Css\CounterSymbols;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Css\Tokenizer;
use PocketArc\Galley\Pdf;

final class CounterStyleRangeTest extends TestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/css-counter-styles/counter-style-at-rule/';

    private function style(string $css): CounterSymbols
    {
        $strings = [];
        $rule = Tokenizer::prepare($css, $strings);

        $style = Declarations::counterStyle('Folio', $rule, $strings);

        return CounterExtension::resolve(['Folio' => $style])['Folio'];
    }

    private function label(string $rules, string $name, int $number): string
    {
        $css = '@page {counter-set:page '.$number.'; @top-left {content:counter(page, '.$name.')}}';
        $bytes = Pdf::html('<style>'.$css.'</style><style>'.$rules.'</style>X')->output();
        self::assertSame(1, preg_match('~/Artifact << /Type /Pagination >> BDC\nBT\n.*?<([0-9a-f]+)> Tj~s', $bytes, $printed));
        self::assertStringContainsString('/PageLabels << /Nums [0 << /P <'.$printed[1].'> >>] >>', $bytes);

        return hex2bin($printed[1]);
    }

    public function testUpstreamFallbackCyclesResolveForEachValue(): void
    {
        $html = file_get_contents(self::WPT.'descriptor-fallback.html');
        $reference = file_get_contents(self::WPT.'descriptor-fallback-ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        self::assertSame(1, preg_match('~<style[^>]*>(.*?)</style>~s', $html, $css));
        preg_match_all('~<!-- list-style-type: (\w+) -->(.*?)(?=<!--|\z)~s', $reference, $groups, PREG_SET_ORDER);
        self::assertCount(3, $groups);
        foreach ($groups as [, $name, $rows]) {
            preg_match_all('~<div>(.*?)\.&nbsp;</div>~', $rows, $values);
            self::assertCount(9, $values[1]);
            foreach ($values[1] as $index => $expected) {
                self::assertSame($expected, $this->label($css[1], $name, $index + 1));
            }
        }
    }

    public function testUpstreamRangeSyntax(): void
    {
        $source = file_get_contents(self::WPT.'range-syntax.html');
        self::assertIsString($source);
        preg_match_all("/test_(valid|invalid)_range\('([^']*)'\)/", $source, $cases, PREG_SET_ORDER);
        self::assertCount(8, $cases);
        foreach ($cases as [, $kind, $value]) {
            try {
                $this->style('system:cyclic;symbols:A;range:'.$value);
                self::assertSame('valid', $kind, $value);
            } catch (InvalidArgumentException) {
                self::assertSame('invalid', $kind, $value);
            }
        }
    }

    #[TestWith(['range', 4])]
    #[TestWith(['fallback', 3])]
    public function testUpstreamInvalidDescriptors(string $name, int $count): void
    {
        $source = file_get_contents(self::WPT.'descriptor-'.$name.'-invalid.html');
        self::assertIsString($source);
        preg_match_all('/'.$name.': [^;]+;/', $source, $values);
        self::assertCount($count, $values[0]);
        foreach ($values[0] as $index => $value) {
            try {
                $this->style('system:fixed;symbols:A;'.$value);
                self::assertSame(0, $index, $value);
            } catch (InvalidArgumentException) {
                self::assertGreaterThan(0, $index, $value);
            }
        }
    }

    public function testOpeningSheetsAndDecimalFallbackInPrintAndInTheViewer(): void
    {
        $path = __DIR__.'/../proof/fixtures/counter-style-ranges-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $pdf = Pdf::html($html);
        self::assertCount(3, $pdf->papers);
        $bytes = $pdf->output();
        self::assertStringContainsString('/PageLabels << /Nums [0 << /P <41> >> 1 << /P <42> >>'
            .' 2 << /P <3033> >>] >>', $bytes);
        preg_match_all('/^stream\n(.*?)endstream/ms', $bytes, $actual);
        preg_match_all('/^stream\n(.*?)endstream/ms', Pdf::html($reference)->output(), $expected);
        self::assertSame($expected[1], $actual[1]);
        foreach ([['North', 'A', 'Front'], ['South', 'B', 'Back'], ['East', '03', 'Front']] as $index => $row) {
            preg_match_all('/<([0-9a-f]+)> Tj/', $actual[1][$index], $matches);
            self::assertSame($row, array_map(hex2bin(...), $matches[1]));
        }
    }

    public function testRangesUseInclusiveEndpointsAndKeepOverlapsAndGaps(): void
    {
        $symbolic = $this->style('symbols:A;range:infinite infinite');
        self::assertSame(strval(PHP_INT_MIN), $symbolic->format(PHP_INT_MIN));
        $style = $this->style('system:cyclic;symbols:x;range:INFINITE -3, -1 2, 2 4, 7 7, 9 infinite');
        foreach ([PHP_INT_MIN, -3, -1, 0, 1, 2, 3, 4, 7, 9, PHP_INT_MAX] as $number) {
            self::assertSame('x', $style->format($number));
        }
        foreach ([-2, 5, 6, 8] as $number) {
            self::assertSame(strval($number), $style->format($number));
        }
    }

    public function testLargeBoundsClampBeforeComparison(): void
    {
        $style = $this->style('system:cyclic;symbols:A;range:-9999999999999999999999 +9999999999999999999999');
        self::assertSame('A', $style->format(-2147483647 - 1));
        self::assertSame('A', $style->format(2147483647));
        self::assertTrue($style->matches($this->style('system:cyclic;symbols:A;range:-2147483648 2147483647')));
        if (PHP_INT_SIZE > 4) {
            self::assertSame('-2147483649', $style->format(-2147483649));
            self::assertSame('2147483648', $style->format(2147483648));
        }
    }

    #[TestWith(['system:alphabetic;symbols:A B;negative:"(" ")";range:-5 -1;pad:5 "0"', -5, '(0BA)'])]
    #[TestWith(['symbols:A B;range:infinite 0;negative:N', -5, 'NAAA'])]
    #[TestWith(['symbols:A B;range:infinite 0;negative:N;range:AUTO', -5, '-5'])]
    #[TestWith(['symbols:A B;range:infinite 0;fallback:decimal-leading-zero', 0, '00'])]
    #[TestWith(['system:fixed -2;symbols:X Y;range:-2-1', -1, 'Y'])]
    #[TestWith(['system:fixed -2;symbols:X Y;range:-1 1', -2, '-2'])]
    #[TestWith(['system:fixed;symbols:X Y;range:1 8;fallback:UPPER-ROMAN', 4, 'IV'])]
    #[TestWith(['system:cyclic;symbols:X Y;range:1+3;fallback:upper-latin', 4, 'D'])]
    #[TestWith(['system:cyclic;symbols:X Y;range:1 1;fallback:missing', 4, '4'])]
    #[TestWith(['system:extends decimal;range:1 1;pad:4 "0";fallback:upper-roman', 2, 'II'])]
    #[TestWith(['system:extends decimal;range:1 1;range:0 4;pad:4 "0";fallback:upper-roman', 2, '0002'])]
    #[TestWith(['system:extends decimal;pad:2147483647 x;fallback:upper-roman', 4, 'IV'])]
    #[TestWith(['symbols:A;range:infinite infinite;fallback:upper-alpha', 61, 'BI'])]
    #[TestWith(['symbols:A;range:1 3;fallback:unknown;fallback:upper-roman', 10, 'X'])]
    public function testValuesThatNeedAnAlternateStyle(string $css, int $value, string $label): void
    {
        self::assertSame($label, $this->style($css)->format($value));
    }

    public function testTheLastMatchingDefinitionSuppliesItsOwnPaddingAndSign(): void
    {
        $css = '@counter-style A {symbols:X;negative:A;range:1 infinite;fallback:B}'
            .'@counter-style B {system:extends decimal;pad:4 "0";negative:"(" ")"}'
            .'@media screen {@counter-style B {symbols:Y}}';
        self::assertSame('(02)', $this->label($css, 'A', -2));
        self::assertSame('Z', $this->label($css.'@counter-style B {symbols:Z;system:cyclic}', 'A', -2));
        self::assertSame('-2', $this->label(str_replace('fallback:B', 'fallback:b', $css), 'A', -2));
    }

    #[TestWith(['lower-greek'])]
    #[TestWith(['DISC'])]
    #[TestWith(['CJK-Ideographic'])]
    public function testUnsupportedPredefinedFallbacksFailInsteadOfPrintingDecimal(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->label('@counter-style A {system:fixed;symbols:X;fallback:'.$name.'}', 'A', 2);
    }

    public function testFallbacksUseMatchingDefinitionsEvenWhenDeclaredLater(): void
    {
        $css = '@counter-style A {system:fixed;symbols:X;fallback:B}'
            .'@counter-style B {system:fixed;symbols:Y;fallback:Lower-Greek}';
        self::assertSame('G', $this->label($css.'</style><style>@counter-style lower-greek {system:cyclic;symbols:G}', 'A', 2));
        $this->expectException(InvalidArgumentException::class);
        $this->label($css.'@media screen {@counter-style lower-greek {system:cyclic;symbols:G}}', 'A', 2);
    }

    public function testFallbacksUseTheSameLatinAliasesAsDirectReferences(): void
    {
        $css = '@counter-style A {system:fixed;symbols:X;fallback:UPPER-LATIN}'
            .'@counter-style upper-alpha {system:cyclic;symbols:Y}';
        self::assertSame('Y', $this->label($css, 'A', 2));
        self::assertSame('Z', $this->label($css.'@counter-style upper-latin {system:cyclic;symbols:Z}', 'A', 2));
    }

    public function testFallbackCanOverrideABuiltInAndStillEndInALoop(): void
    {
        $css = '@counter-style A {symbols:X;range:1 1;fallback:Upper-Roman}'
            .'@counter-style upper-roman {system:cyclic;symbols:U;range:2 2;fallback:A}';
        self::assertSame('X', $this->label($css, 'A', 1));
        self::assertSame('U', $this->label($css, 'A', 2));
        self::assertSame('3', $this->label($css, 'A', 3));
        self::assertSame('3', $this->label('@counter-style A {symbols:X;range:1 1;fallback:A}', 'A', 3));
    }

    #[TestWith(['range:1 2', 'range:3 4'])]
    #[TestWith(['fallback:upper-roman', 'fallback:upper-alpha'])]
    public function testConflictingFormatsUseDecimalViewerLabels(string $first, string $second): void
    {
        $html = '<style>@counter-style A {system:fixed;symbols:X Y;'.$first.'}'
            .'@counter-style B {system:fixed;symbols:X Y;'.$second.'}'
            .'@page {counter-set:page 4; @top-left {content:counter(page, A)}'
            .'@bottom-left {content:counter(page, B)}}</style>X';
        self::assertStringContainsString('/PageLabels << /Nums [0 << /S /D /St 4 >>] >>', Pdf::html($html)->output());
    }

    #[TestWith(['range:1 2,'])]
    #[TestWith(['range:auto, 0 5'])]
    #[TestWith(['range:1infinite'])]
    #[TestWith(['range:0 3, 5 4'])]
    #[TestWith(['range:0 1 2'])]
    #[TestWith(['range:0 2.5'])]
    #[TestWith(['range:0 2e1'])]
    #[TestWith(['range:infinite-1'])]
    #[TestWith(['fallback:lower-greek'])]
    #[TestWith(['fallback:lower-greek;fallback:decimal'])]
    #[TestWith(['fallback:none'])]
    #[TestWith(['fallback:initial'])]
    #[TestWith(['fallback:abc !important'])]
    #[TestWith(['fallback:symbols("X")'])]
    public function testInvalidDescriptorsFailInInactiveMedia(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">@counter-style A {symbols:X;'.$css.'}</style>X');
    }
}
