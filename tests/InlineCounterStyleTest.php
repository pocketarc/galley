<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\MarginContent;
use PocketArc\Galley\Css\Tokenizer;
use PocketArc\Galley\Pdf;

final class InlineCounterStyleTest extends TestCase
{
    private function content(string $value): MarginContent
    {
        $strings = [];
        $css = Tokenizer::prepare($value, $strings);
        $content = MarginContent::parse($css, $strings);
        self::assertNotNull($content);

        return $content;
    }

    private function reject(string $value): void
    {
        try {
            Pdf::html('<style media="screen">@page {@top-left {content:'.$value.'}}</style>X');
            self::fail($value);
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('page margin box', $error->getMessage(), $value);
        }
    }

    public function testUpstreamCounterFunctionExamplesInGeneratedContent(): void
    {
        $root = __DIR__.'/../proof/wpt/css/';
        $valid = file_get_contents($root.'css-content/parsing/content-valid.html');
        self::assertIsString($valid);
        preg_match_all('/test_valid_value_combinations\("content", (["\x60])(counters?\(counter-name.*?\))\1[,)]/', $valid, $matches);
        self::assertCount(17, $matches[2]);
        foreach ($matches[2] as $value) {
            if (str_contains($value, 'counter-style')) {
                $this->reject($value);
                continue;
            }
            $expected = match (true) {
                str_contains($value, 'numeric') => 'bb',
                str_contains($value, 'alphabetic') => 'aa',
                str_contains($value, 'cyclic') => 'a',
                str_contains($value, 'fixed') => '3',
                str_contains($value, 'symbols(') => 'aaa',
                default => '3',
            };
            $html = '<style>@page {counter-set:counter-name 3; @top-left {content:'.$value.'}}</style>X';
            self::assertStringContainsString(' Tm <'.bin2hex($expected).'> Tj', Pdf::html($html)->output(), $value);
        }

        $invalid = file_get_contents($root.'css-content/parsing/content-invalid.html');
        self::assertIsString($invalid);
        preg_match_all('/test_invalid_value_combinations\("content", \x60(counters?\(.*?\))\x60/', $invalid, $matches);
        self::assertCount(9, $matches[1]);
        foreach ($matches[1] as $value) {
            $this->reject($value);
        }
        $lists = file_get_contents($root.'css-lists/parsing/content-invalid.html');
        self::assertIsString($lists);
        preg_match_all("/test_invalid_value\('content', '([^']+)'/", $lists, $matches);
        self::assertCount(24, $matches[1]);
        foreach ($matches[1] as $value) {
            $this->reject($value);
        }
    }

    #[TestWith(['cyclic', ['B', 'A', 'B', 'A', 'B', 'A', 'B', 'A', 'B', 'A']])]
    #[TestWith(['fixed', ['-2', '-1', '0', 'A', 'B', '3', '4', '5', '6', '7']])]
    #[TestWith(['', ['-2', '-1', '0', 'A', 'B', 'AA', 'BB', 'AAA', 'BBB', 'AAAA']])]
    #[TestWith(['symbolic', ['-2', '-1', '0', 'A', 'B', 'AA', 'BB', 'AAA', 'BBB', 'AAAA']])]
    #[TestWith(['alphabetic', ['-2', '-1', '0', 'A', 'B', 'AA', 'AB', 'BA', 'BB', 'AAA']])]
    #[TestWith(['numeric', ['-BA', '-B', 'A', 'B', 'BA', 'BB', 'BAA', 'BAB', 'BBA', 'BBB']])]
    public function testEachSystemAtAndBeyondBothEndsOfTheSymbolList(string $system, array $expected): void
    {
        $style = 'symbols('.$system.' "A" "B")';
        $content = $this->content('counter(page, '.$style.') "/" counters(Total, ".", '.$style.')');
        foreach ($expected as $index => $label) {
            $number = $index - 2;
            $counters = ['page' => $number, 'pages' => 10, 'total' => 99, 'Total' => $number];
            self::assertSame($label.'/'.$label, $content->text($counters));
        }
    }

    public function testSeparatorsAreQuotedAndOnlyAppearBetweenNestedValues(): void
    {
        $content = $this->content('COUNTERS(page, ");, }", UPPER-LATIN) ":" counters(pages, "") "/" counters(n, ".")');
        self::assertSame('AA:30/0', $content->text(['page' => 27, 'pages' => 30]));
        $content = $this->content('counters(page, ".", SyMbOlS(CyClIc"First""Second"))');
        self::assertSame('First', $content->text(['page' => 3]));
    }

    public function testParsingCollapsesLiteralWhitespaceOnBothSidesOfACounter(): void
    {
        $gap = " \t".'\200B  ';
        $content = $this->content('"Page'.$gap.'" counter(page) "'.$gap.'of\A0 3"');
        self::assertEquals($this->content('"Page " counter(page) " of\A0 3"'), $content);
        self::assertSame('Page 2 of 3', $content->text(['page' => 2]));
    }

    public function testWhitespaceCollapsesAcrossStringsAndGeneratedSymbols(): void
    {
        $value = '"Left " counter(page, symbols(cyclic " \A Mid\200B dle  ")) " Right"';
        self::assertSame('Left Middle Right', $this->content($value)->text(['page' => 1]));
        $value = '"Left " counter(page, symbols("")) " Right"';
        self::assertSame('Left Right', $this->content($value)->text(['page' => 1]));
        $value = 'counter(page, symbols("A\A0\A0  B"))';
        self::assertSame('A   B', $this->content($value)->text(['page' => 1]));
    }

    public function testTheFallbackCountsCodePointsBeforeExpandingRepeats(): void
    {
        $content = $this->content('counter(page, symbols("A\A0"))');
        self::assertSame(str_repeat('A ', 30), $content->text(['page' => 30]));
        self::assertSame('31', $content->text(['page' => 31]));
        self::assertSame('2147483647', $content->text(['page' => 2147483647]));
        self::assertSame('', $this->content('counter(page, symbols(""))')->text(['page' => 2147483647]));
        $numeric = $this->content('counter(page, symbols(numeric "0" "11"))');
        self::assertSame('-'.str_repeat('1', 58).'0', $numeric->text(['page' => -(2 ** 30 - 2)]));
        self::assertSame(strval(-(2 ** 30 - 1)), $numeric->text(['page' => -(2 ** 30 - 1)]));
        $minimum = $this->content('counter(page, symbols(numeric "00" "11"))');
        self::assertSame(strval(PHP_INT_MIN), $minimum->text(['page' => PHP_INT_MIN]));
        $cyclic = $this->content('counter(page, symbols(cyclic "'.str_repeat('a', 61).'"))');
        self::assertSame('1', $cyclic->text(['page' => 1]));
    }

    public function testPrintedTextAndViewerLabelsFollowTheSameSequence(): void
    {
        $path = __DIR__.'/../proof/fixtures/inline-counter-styles-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $pdf = Pdf::html($html);
        self::assertCount(4, $pdf->papers);
        $bytes = $pdf->output();
        self::assertStringContainsString('/PageLabels << /Nums [0 << /P <41> >> 1 << /P <42> >>'
            .' 2 << /P <4141> >> 3 << /P <4142> >>] >>', $bytes);
        preg_match_all('/^stream\n(.*?)endstream/ms', $bytes, $actual);
        preg_match_all('/^stream\n(.*?)endstream/ms', Pdf::html($reference)->output(), $expected);
        self::assertSame($expected[1], $actual[1]);
        foreach ([
            ['North', 'Front', '*', 'Part A / 100'], ['South', 'Back', '+', 'Part B / 100'],
            ['East', 'Front', '**', 'Part AA / 100'], ['West', 'Back', '++', 'Part AB / 100'],
        ] as $i => $labels) {
            preg_match_all('/<([0-9a-f]+)> Tj/', $actual[1][$i], $printed);
            self::assertSame($labels, array_map(hex2bin(...), $printed[1]));
        }
    }

    public function testMatchingSymbolsShareOneLiteralRangeBeforeTextTransformation(): void
    {
        $html = '<style>@page {text-transform:uppercase; @top-left {content:counter(page, symbols(cyclic "ab"))}'
            .'@bottom-center {content:counters(page, ".", SYMBOLS(CYCLIC "ab"))}}</style>X<p style="break-before:page">Y</p>';
        $bytes = Pdf::html($html)->output();
        self::assertStringContainsString('/PageLabels << /Nums [0 << /P <6162> >>] >>', $bytes);
        self::assertSame(4, substr_count($bytes, ' <4142> Tj'));
    }

    public function testConflictingSymbolsFallBackToDecimalEvenForSimilarStrings(): void
    {
        $html = '<style>@page {counter-set:page 3; @top-left {content:counter(page, symbols(cyclic "01"))}'
            .'@bottom-center {content:counter(page, symbols(cyclic "1"))}}</style>X';
        $bytes = Pdf::html($html)->output();
        self::assertStringContainsString('/PageLabels << /Nums [0 << /S /D /St 3 >>] >>', $bytes);
        self::assertStringContainsString(' Tm <3031> Tj', $bytes);
        self::assertStringContainsString(' Tm <31> Tj', $bytes);
    }

    public function testEverySheetMustHaveEnoughRoomForItsExpandedSymbols(): void
    {
        $html = '<style>@page {font-size:20px; @top-left {content:counter(page, symbols("*")); width:12px}}</style>X';
        self::assertCount(1, Pdf::html($html)->papers);
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html.'<p style="break-before:page">Y</p>');
    }

    #[TestWith(['counters(page, decimal)'])]
    #[TestWith(['counters(page, ".",)'])]
    #[TestWith(['counters(page, "." "-")'])]
    #[TestWith(['counters(page, symbols("*"))'])]
    #[TestWith(['counter(page, ".")'])]
    #[TestWith(['counter(page, ".", lower-alpha)'])]
    #[TestWith(['counter(page, symbols("A", "B"))'])]
    #[TestWith(['counter(page, symbols(fixed 2 "A"))'])]
    #[TestWith(['counter(page, symbols(cyclic url("a")))'])]
    #[TestWith(['counter(page, symbols("A") "B")'])]
    #[TestWith(['counter(page, symbols(unknown "A"))'])]
    #[TestWith(['counter(page, symbols("*")'])]
    public function testMalformedOrUnsupportedFunctionsFailInInactiveRules(string $value): void
    {
        $this->reject($value);
    }
}
