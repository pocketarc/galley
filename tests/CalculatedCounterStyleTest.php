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

final class CalculatedCounterStyleTest extends TestCase
{
    private function style(string $css): CounterSymbols
    {
        $strings = [];
        $rule = Tokenizer::prepare($css, $strings);

        $style = Declarations::counterStyle('Folio', $rule, $strings);

        return CounterExtension::resolve(['Folio' => $style])['Folio'];
    }

    public function testCalculatedDescriptorsSetPrintedAndViewerLabels(): void
    {
        $path = __DIR__.'/../proof/fixtures/calculated-counter-styles-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $pdf = Pdf::html($html);
        self::assertCount(3, $pdf->papers);
        $bytes = $pdf->output();
        self::assertStringContainsString('/PageLabels << /Nums [0 << /P <41> >> 1 << /P <42> >>'
            .' 2 << /P <303033> >>] >>', $bytes);
        preg_match_all('/^stream\n(.*?)endstream/ms', $bytes, $actual);
        preg_match_all('/^stream\n(.*?)endstream/ms', Pdf::html($reference)->output(), $expected);
        self::assertSame($expected[1], $actual[1]);
        foreach ([['North', 'A', 'X'], ['South', 'B', 'Y'], ['East', '003', 'YX']] as $index => $row) {
            preg_match_all('/<([0-9a-f]+)> Tj/', $actual[1][$index], $matches);
            self::assertSame($row, array_map(hex2bin(...), $matches[1]));
        }
    }

    #[TestWith(['system:fixed calc(-3 / 2);symbols:A B', -1, 'A'])]
    #[TestWith(['system:fixed MAX(1, 3 / 2);symbols:A B', 2, 'A'])]
    #[TestWith(['system:fixed calc(3e9);symbols:A', 2147483647, 'A'])]
    #[TestWith(['system:fixed calc(-3e9);symbols:A', -2147483648, 'A'])]
    #[TestWith(['system:extends decimal;pad:calc(5 / 2) "0"', -2, '-02'])]
    #[TestWith(['system:extends decimal;pad:calc(-2) "0"', 7, '7'])]
    #[TestWith(['system:extends decimal;pad:calc(3e9) X;fallback:upper-roman', 4, 'IV'])]
    #[TestWith(['system:cyclic;symbols:A;range:infinite calc(-1.5), min(1, 3) max(2, 5)', -1, 'A'])]
    #[TestWith(['system:cyclic;symbols:A;range:infinite calc(-1.5), min(1, 3) max(2, 5)', 0, '0'])]
    #[TestWith(['system:cyclic;symbols:A;range:calc(2.25)calc(2.1)', 2, 'A'])]
    #[TestWith(['system:cyclic;symbols:A;range:calc(2)infinite', 100, 'A'])]
    #[TestWith(['system:cyclic;symbols:A;range:calc(-3)-1', -2, 'A'])]
    #[TestWith(['system:additive;additive-symbols:max(1, 2.5) X, calc(1) I', 4, 'XI'])]
    #[TestWith(['system:additive;additive-symbols:calc(-1) Z', 0, 'Z'])]
    #[TestWith(['system:additive;additive-symbols:calc(3e9) A', 2147483647, 'A'])]
    public function testCalculatedDescriptorsRoundBeforeFormatting(string $css, int $value, string $label): void
    {
        self::assertSame($label, $this->style($css)->format($value));
    }

    #[TestWith(['pad:CALC(3)Ab', 'AbAb7'])]
    #[TestWith(['pad:"(,)"max(3, 2)', '(,)(,)7'])]
    #[TestWith(['pad:min/**/calc(3)', 'minmin7'])]
    #[TestWith(['pad:clamp(1, 1 + 2, 4)"X"', 'XX7'])]
    #[TestWith(['pad:Ab calc(1 /**/+ 2)', 'AbAb7'])]
    public function testCalculatedDescriptorsKeepEachSymbolIntact(string $css, string $label): void
    {
        self::assertSame($label, $this->style('system:extends decimal;'.$css)->format(7));
    }

    #[TestWith(['system:fixed calc(1px);symbols:A'])]
    #[TestWith(['system:fixed calc(1/**/+ 2);symbols:A'])]
    #[TestWith(['system:fixed calc(1) 2;symbols:A'])]
    #[TestWith(['system:fixedcalc(2);symbols:A'])]
    #[TestWith(['system:cyclic calc(1);symbols:A'])]
    #[TestWith(['system:extends decimal;pad:calc(1 / 0) X'])]
    #[TestWith(['system:extends decimal;pad:calc(1/**/+ 2) X'])]
    #[TestWith(['system:extends decimal;pad:calc(50%) X'])]
    #[TestWith(['system:extends decimal;pad:Xcalc(2)'])]
    #[TestWith(['system:extends decimal;pad:calc(2) X Y'])]
    #[TestWith(['system:extends decimal;pad:calc(2) calc(3)'])]
    #[TestWith(['system:extends decimal;range:calc(2.5) max(1, 2)'])]
    #[TestWith(['system:extends decimal;range:calc(1/**/+ 2) 4'])]
    #[TestWith(['system:extends decimal;range:1calc(2)'])]
    #[TestWith(['system:extends decimal;range:calc(1) 2,'])]
    #[TestWith(['system:extends decimal;range:calc(1)'])]
    #[TestWith(['system:extends decimal;range:calc(1) 2 3'])]
    #[TestWith(['system:extends decimal;range:1 max(2, 3'])]
    #[TestWith(['system:additive;additive-symbols:calc(2.4) A, calc(1.5) B'])]
    #[TestWith(['system:additive;additive-symbols:calc(1) A, B max(1, 2)'])]
    #[TestWith(['system:additive;additive-symbols:calc(1/**/+ 2) A'])]
    #[TestWith(['system:additive;additive-symbols:calc(-1) X, 0 Y'])]
    public function testInvalidCalculationsFailInInactiveStyles(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {@counter-style C {'.$css.'}}</style>X');
    }

    public function testLimitsApplyToEachCalculationSeparately(): void
    {
        $sum = implode(' + ', array_fill(0, 32, '1'));
        $rule = "system:fixed calc({$sum});symbols:A;range:calc({$sum}) calc({$sum})";
        self::assertSame('A', $this->style($rule)->format(32));
        $this->expectException(InvalidArgumentException::class);
        $this->style($rule.";pad:calc({$sum} + 1) X");
    }

    public function testCalculatedRangesClampLargeIntegers(): void
    {
        $large = str_repeat('9', 10000);
        $style = $this->style("system:cyclic;symbols:X;range:-{$large} calc(3e9)");
        self::assertSame('X', $style->format(-2147483648));
        self::assertSame('X', $style->format(2147483647));
        self::assertSame('2147483648', $style->format(2147483648));
        self::assertSame('-2147483649', $style->format(-2147483649));
    }

    public function testCalculatedDescriptorsKeepTheLastDeclaration(): void
    {
        $style = $this->style('system:fixed calc(0);system:fixed calc(1);symbols:A;pad:calc(2) X;pad:calc(3) Y');
        self::assertSame('YYA', $style->format(1));
    }
}
