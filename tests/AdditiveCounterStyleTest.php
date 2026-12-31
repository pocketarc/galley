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

final class AdditiveCounterStyleTest extends TestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/css-counter-styles/counter-style-at-rule/';

    private function style(string $css): CounterSymbols
    {
        $strings = [];
        $rule = Tokenizer::prepare($css, $strings);

        $style = Declarations::counterStyle('Folio', $rule, $strings);

        return CounterExtension::resolve(['Folio' => $style])['Folio'];
    }

    #[TestWith([[1 => 'I', 5 => 'V']])]
    #[TestWith([[5 => 'V', 0 => 'Z', 1 => 'I']])]
    #[TestWith([[-1 => 'I']])]
    #[TestWith([['five' => 'V']])]
    #[TestWith([['2147483648' => 'M']])]
    #[TestWith([[1 => 42]])]
    public function testTheFactoryRejectsInvalidAdditiveSymbols(array $symbols): void
    {
        self::assertNull(CounterSymbols::create('additive', $symbols));
    }

    public function testTheFactoryAcceptsDescendingWeightsIncludingZero(): void
    {
        $style = CounterSymbols::create('additive', [2147483647 => 'M', 5 => 'V', 1 => 'I', 0 => 'Z']);
        self::assertNotNull($style);
        self::assertSame(['M', 'VI', 'V', 'Z'], array_map($style->format(...), [2147483647, 6, 5, 0]));
    }

    public function testUpstreamWeightsAndSymbolOrder(): void
    {
        $source = file_get_contents(self::WPT.'additive-symbols-syntax.html');
        self::assertIsString($source);
        preg_match_all("/test_(valid|invalid)_additive_symbols\('([^']*)'/", $source, $cases, PREG_SET_ORDER);
        self::assertCount(8, $cases);
        foreach ($cases as [, $kind, $value]) {
            try {
                $style = $this->style('system:additive;additive-symbols:'.$value);
                self::assertSame('valid', $kind, $value);
                $expected = match ($value) {
                    '0 "X"' => ['X', '1', '6'],
                    '5 "V", 1 "I"' => ['0', 'I', 'VI'],
                    default => ['0', 'X', 'XXXXXX'],
                };
                self::assertSame($expected, array_map($style->format(...), [0, 1, 6]));
            } catch (InvalidArgumentException) {
                self::assertSame('invalid', $kind, $value);
            }
        }
    }

    public function testUpstreamGreedyWeightsLeaveFourUnrepresented(): void
    {
        $html = file_get_contents(self::WPT.'system-additive.html');
        $reference = file_get_contents(self::WPT.'system-additive-ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        self::assertSame(1, preg_match('/@counter-style c \{([^}]+)\}/', $html, $rule));
        self::assertSame(1, preg_match('/<!-- list-style-type: c -->(.*?)<!--/s', $reference, $section));
        preg_match_all('~<div>(.*?)\.&nbsp;</div>~', $section[1], $values);
        self::assertSame(['1', 'b', 'a', '4', 'ab'], $values[1]);
        self::assertSame($values[1], array_map($this->style($rule[1])->format(...), range(1, 5)));
    }

    public function testUpstreamMissingWeightsFail(): void
    {
        $html = file_get_contents(self::WPT.'system-additive-invalid.html');
        self::assertIsString($html);
        self::assertSame(1, preg_match('~<style[^>]*>(.*?)</style>~s', $html, $rule));
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$rule[1].'</style>X');
    }

    public function testTallySymbolsInPrintAndInTheViewer(): void
    {
        $path = __DIR__.'/../proof/fixtures/additive-counter-styles-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $pdf = Pdf::html($html);
        self::assertCount(3, $pdf->papers);
        $bytes = $pdf->output();
        self::assertStringContainsString('/PageLabels << /Nums [0 << /P <49494949> >> 1 << /P <56> >>'
            .' 2 << /P <5649> >>] >>', $bytes);
        preg_match_all('/^stream\n(.*?)endstream/ms', $bytes, $actual);
        preg_match_all('/^stream\n(.*?)endstream/ms', Pdf::html($reference)->output(), $expected);
        self::assertSame($expected[1], $actual[1]);
        foreach ([['North', 'IIII', 'IIII / 3'], ['South', 'V', 'V / 3'], ['East', 'VI', 'VI / 3']] as $index => $row) {
            preg_match_all('/<([0-9a-f]+)> Tj/', $actual[1][$index], $matches);
            self::assertSame($row, array_map(hex2bin(...), $matches[1]));
        }
    }

    #[TestWith(['5 V, 1 I, 0 Z', ['-2', '-1', 'Z', 'I', 'II', 'III', 'IIII', 'V', 'VI']])]
    #[TestWith(['X 2, "i"1', ['-2', '-1', '0', 'i', 'X', 'Xi', 'XX', 'XXi', 'XXX']])]
    #[TestWith(['3 A, 2 B', ['-2', '-1', '0', '1', 'B', 'A', '4', 'AB', 'AA']])]
    #[TestWith(['3 A, 0 Z', ['-2', '-1', 'Z', '1', '2', 'A', '4', '5', 'AA']])]
    #[TestWith(['0 ""', ['-2', '-1', '', '1', '2', '3', '4', '5', '6']])]
    #[TestWith(['+02 "", I+1, -0 Z', ['-2', '-1', 'Z', 'I', '', 'I', '', 'I', '']])]
    public function testWeightsInEitherOrder(string $pairs, array $expected): void
    {
        $style = $this->style('SYSTEM:ADDITIVE;ADDITIVE-SYMBOLS:'.$pairs);
        self::assertSame($expected, array_map($style->format(...), range(-2, 6)));
    }

    public function testExplicitRangesAllowSignedTalliesAndFallbackGetsTheOriginalValue(): void
    {
        $style = $this->style('system:additive;additive-symbols:3 A, 2 B, 0 Z;negative:"(" ")";'
            .'range:-5 5;pad:4 ".";fallback:decimal-leading-zero');
        self::assertSame(['-6', '(AB)', '-4', '(.A)', '(.B)', '-1', '...Z', '01', '...B', '...A', '04', '..AB', '06'],
            array_map($style->format(...), range(-6, 6)));
    }

    public function testOnlyTheWinningDescriptorsChooseWeights(): void
    {
        $rules = 'symbols:X;additive-symbols:1 A;system:additive;additive-symbols:3 B, 1 C';
        self::assertSame('BC', $this->style($rules)->format(4));
        self::assertSame('XXXX', $this->style($rules.';system:symbolic')->format(4));
    }

    public function testEmptySymbolsAndExtremeQuotientsStayBounded(): void
    {
        $base = 'system:additive;range:infinite infinite;additive-symbols:';
        $style = $this->style($base.'6 X, 1 I');
        self::assertSame(str_repeat('X', 60), $style->format(360));
        self::assertSame('361', $style->format(361));
        self::assertSame('-360', $style->format(-360));
        self::assertSame(strval(PHP_INT_MIN), $this->style($base.'1 A')->format(PHP_INT_MIN));
        self::assertSame('-', $this->style($base.'1 ""')->format(PHP_INT_MIN));
        self::assertSame('I', $this->style($base.'2 "", 1 I')->format(PHP_INT_MAX));
        self::assertSame('A', $this->style($base.'2147483647 A')->format(2147483647));
        self::assertSame('5', $this->style($base.'5 "'.str_repeat('A', 61).'"')->format(5));
    }

    #[TestWith([5, '/P <56>'])]
    #[TestWith([4, '/S /D /St 5'])]
    public function testViewerLabelsDependOnTheWeightsAsWellAsTheSymbols(int $weight, string $label): void
    {
        $html = '<style>@counter-style A {system:additive;additive-symbols:5 V,1 I}'
            .'@counter-style B {system:additive;additive-symbols:'.$weight.' V,1 I}'
            .'@page {counter-set:page 5;@top-left {content:counter(page,A)}'
            .'@bottom-right {content:counter(page,B)}}</style>X';
        self::assertStringContainsString('/PageLabels << /Nums [0 << '.$label.' >>] >>', Pdf::html($html)->output());
    }

    public function testInlineSymbolsDoNotAcceptWeightedSystems(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@page {@top-left {content:counter(page, symbols(additive "X"))}}</style>X');
    }

    #[TestWith(['system:extends decimal;additive-symbols:1 X'])]
    #[TestWith(['system:fixed;additive-symbols:1 X'])]
    #[TestWith(['system:additive 2;additive-symbols:1 X'])]
    #[TestWith(['system:additive;additive-symbols:1 X,'])]
    #[TestWith(['system:additive;additive-symbols:0 X, 0 Y'])]
    #[TestWith(['system:additive;additive-symbols:1 I, 5 V;additive-symbols:5 V, 1 I'])]
    #[TestWith(['system:additive;additive-symbols:1 X 2 Y'])]
    #[TestWith(['system:additive;additive-symbols:2147483648 X'])]
    #[TestWith(['system:additive;additive-symbols:1.0 X'])]
    #[TestWith(['system:additive;additive-symbols:1 X Y'])]
    #[TestWith(['system:additive;additive-symbols:1X'])]
    #[TestWith(['system:additive;additive-symbols:1 url("X")'])]
    #[TestWith(['system:additive;additive-symbols:1 X !important'])]
    public function testMalformedRulesFailEvenInInactiveMedia(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">@counter-style A {'.$css.'}</style>X');
    }
}
