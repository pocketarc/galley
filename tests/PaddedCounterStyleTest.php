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

final class PaddedCounterStyleTest extends TestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/css-counter-styles/counter-style-at-rule/descriptor-';

    private function style(string $css): CounterSymbols
    {
        $strings = [];
        $rule = Tokenizer::prepare($css, $strings);

        $style = Declarations::counterStyle('Label', $rule, $strings);

        return CounterExtension::resolve(['Label' => $style])['Label'];
    }

    #[TestWith(['pad', 'b', -2, 5])]
    #[TestWith(['pad', 'd', 1, 1])]
    #[TestWith(['negative', 'b', -2, 5])]
    public function testUpstreamDecimalStyles(string $descriptor, string $name, int $first, int $count): void
    {
        $html = file_get_contents(self::WPT.$descriptor.'.html');
        $reference = file_get_contents(self::WPT.$descriptor.'-ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        self::assertSame(1, preg_match('/@counter-style '.$name.' \{([^}]+)\}/', $html, $rule));
        self::assertSame(1, preg_match('/<!-- list-style-type: '.$name.' -->(.*?)(?:<!--|\z)/s', $reference, $section));
        preg_match_all('~<div>(.*?)\.&nbsp;</div>~', $section[1], $values);
        self::assertCount($count, $values[1]);
        $style = $this->style($rule[1]);
        foreach ($values[1] as $offset => $value) {
            self::assertSame($value, $style->format($first + $offset));
        }
    }

    #[TestWith(['pad', '001'])]
    #[TestWith(['negative', '!1'])]
    public function testInvalidUpstreamDescriptorsFailIndividually(string $name, string $expected): void
    {
        $source = file_get_contents(self::WPT.$name.'-invalid.html');
        self::assertIsString($source);
        preg_match_all('/'.$name.': [^;]+;/', $source, $values);
        self::assertCount(4, $values[0]);
        $base = 'system: extends decimal;';
        self::assertSame($expected, $this->style($base.$values[0][0])->format($name === 'pad' ? 1 : -1));
        foreach (array_slice($values[0], 1) as $value) {
            try {
                $this->style($base.$value);
                self::fail($value);
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('@counter-style', $error->getMessage(), $value);
            }
        }
    }

    public function testThreeSheetsShowThePaddedNumbersInPrintAndInTheViewer(): void
    {
        $path = __DIR__.'/../proof/fixtures/padded-counter-styles-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $pdf = Pdf::html($html);
        self::assertCount(3, $pdf->papers);
        $bytes = $pdf->output();
        self::assertStringContainsString('/PageLabels << /Nums [0 << /P <303031> >> 1 << /P <303032> >>'
            .' 2 << /P <303033> >>] >>', $bytes);
        preg_match_all('/^stream\n(.*?)endstream/ms', $bytes, $actual);
        preg_match_all('/^stream\n(.*?)endstream/ms', Pdf::html($reference)->output(), $expected);
        self::assertSame($expected[1], $actual[1]);
        foreach ([['North', '001', '(02)'], ['South', '002', '(01)'], ['East', '003', '0000']] as $index => $row) {
            preg_match_all('/<([0-9a-f]+)> Tj/', $actual[1][$index], $matches);
            self::assertSame($row, array_map(hex2bin(...), $matches[1]));
        }
    }

    #[TestWith(['system:extends decimal;pad:4 "0"', -2, '-002'])]
    #[TestWith(['system:extends decimal;pad:4 "0"', 12345, '12345'])]
    #[TestWith(['SYSTEM:EXTENDS DECIMAL;PAD:"+ "+3', 1, '+ + 1'])]
    #[TestWith(['system:extends decimal;pad:+003"b"', 0, 'bb0'])]
    #[TestWith(['system:extends decimal;pad:-0 a', -1, '-1'])]
    #[TestWith(['system:extends decimal;negative:"" "-" ;pad:3 X', -5, 'X5-'])]
    #[TestWith(['system:extends decimal;negative:Debit;pad:7 X', -5, 'DebitX5'])]
    #[TestWith(['system:extends decimal;negative:"" "";pad:3 XY', -5, 'XYXY5'])]
    #[TestWith(['system:extends decimal;negative:Left Right;negative:N;pad:8 x;pad:y 4', -5, 'Nyy5'])]
    #[TestWith(['system:numeric;symbols:A B;negative:"(" ")";pad:6 "."', -5, '(.BAB)'])]
    #[TestWith(['system:fixed -2;symbols:X;negative:N;pad:3 a', -2, 'aaX'])]
    #[TestWith(['system:fixed -2;symbols:X;negative:N;pad:3 a', -1, '-1'])]
    #[TestWith(['system:cyclic;symbols:A B;negative:N;pad:3 a', -2, 'aaB'])]
    #[TestWith(['system:alphabetic;symbols:Zero One;pad:5 z', 2, 'zzOne'])]
    #[TestWith(['system:alphabetic;symbols:Zero One;pad:5 z', -2, '-2'])]
    #[TestWith(['symbols:"";pad:3 z', 2, 'zzz'])]
    #[TestWith(['symbols:XY;pad:5 z', 2, 'zXYXY'])]
    #[TestWith(['symbols:X;pad:5 z', 0, '0'])]
    #[TestWith(['system:fixed -1;system:extends decimal;pad:4 x', -1, '-xx1'])]
    #[TestWith(['system:extends decimal;system:fixed;symbols:Y;pad:2 x', 1, 'xY'])]
    public function testPaddingFollowsTheSystem(string $css, int $value, string $label): void
    {
        self::assertSame($label, $this->style($css)->format($value));
    }

    public function testWidthsCountGraphemeClustersBeforeWhitespaceCollapses(): void
    {
        $style = $this->style('symbols:"\D\A" "\A0" "\200B";pad:3 X');
        self::assertSame("XX\r\n", $style->format(1));
        self::assertSame("XX\u{00a0}", $style->format(2));
        self::assertSame("XX\u{200b}", $style->format(3));
    }

    public function testLengthLimitsIncludePaddingAndBothSigns(): void
    {
        $base = 'system:extends decimal;negative:"(" ")";pad:';
        self::assertSame('('.str_repeat('0', 57).'5)', $this->style($base.'60 "0"')->format(-5));
        self::assertSame('-5', $this->style($base.'61 "0"')->format(-5));
        self::assertSame('5', $this->style($base.'31 "XY"')->format(5));
        self::assertSame('-5', $this->style($base.'2147483647 X')->format(-5));
        self::assertSame('(5)', $this->style($base.'2147483647 ""')->format(-5));
        self::assertSame('('.substr(strval(PHP_INT_MIN), 1).')', $this->style($base.'2 X')->format(PHP_INT_MIN));
    }

    #[TestWith(['pad:3 "0"', 'pad:4 "0"', 2])]
    #[TestWith(['negative:N', 'negative:"(" ")"', -2])]
    public function testDifferentFormatsCannotShareTheViewerLabel(string $first, string $second, int $value): void
    {
        $html = '<style>@counter-style A {system:extends decimal;'.$first.'}'
            .'@counter-style B {system:extends decimal;'.$second.'}'
            .'@page {counter-set:page '.$value.'; @top-left {content:counter(page, A)}'
            .'@bottom-left {content:counter(page, B)}}</style>X';
        $expected = $value > 0 ? '/S /D /St 2' : '/P <2d32>';
        self::assertStringContainsString('/PageLabels << /Nums [0 << '.$expected.' >>] >>', Pdf::html($html)->output());
    }

    #[TestWith(['system:extends decimal;symbols:A B'])]
    #[TestWith(['system:extends decimal;pad:3.0 X'])]
    #[TestWith(['system:extends decimal;pad:2147483648 X'])]
    #[TestWith(['system:extends decimal;pad:3X'])]
    #[TestWith(['system:extends decimal;pad:X3'])]
    #[TestWith(['system:extends decimal;pad:1e2 X'])]
    #[TestWith(['system:extends decimal;pad:3 X Y'])]
    #[TestWith(['system:extends decimal;pad:3 "0" !important'])]
    #[TestWith(['system:extends decimal;negative:url("a")'])]
    #[TestWith(['system:extends decimal;negative:unset'])]
    #[TestWith(['system:extends decimal;negative:"(" , ")"'])]
    #[TestWith(['system:extends decimal;negative:'])]
    public function testUnsupportedDescriptorsFailInInactiveMedia(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">@counter-style A {'.$css.'}</style>X');
    }
}
