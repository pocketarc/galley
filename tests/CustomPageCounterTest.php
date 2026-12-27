<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Css\Tokenizer;
use PocketArc\Galley\Pdf;

final class CustomPageCounterTest extends TestCase
{
    #[TestWith(['counter-reset', 16, 15])]
    #[TestWith(['counter-increment', 10, 13])]
    #[TestWith(['counter-set', 10, 13])]
    public function testUpstreamDeclarations(string $property, int $valid, int $invalid): void
    {
        $increment = $property === 'counter-increment';
        $default = $increment ? 1 : 0;
        $expected = [
            'none' => [],
            'chapter' => [['chapter', $default]],
            'a\ 8 9' => [['a 8', 9]],
            'section -1' => [['section', -1]],
            'section calc(1)' => [['section', 1]],
            'section calc(-2.5)' => [['section', -2]],
            'first -1 second third 99' => [['first', -1], ['second', $default], ['third', 99]],
            'a 1 b 2 c 3 d 4 e 5' => [['a', 1], ['b', 2], ['c', 3], ['d', 4], ['e', 5]],
            'a 1 b 2 c 3 a 4 b 5' => [['a', 1], ['b', 2], ['c', 3], ['a', 4], ['b', 5]],
        ];
        if ($property === 'counter-reset') {
            $expected['chapter chapter 9'] = [['chapter', 0], ['chapter', 9]];
        }
        $reversed = $property === 'counter-reset' ? [
            'reversed(chapter)' => [['chapter', null]],
            'chapter reversed(chapter)' => [['chapter', 0], ['chapter', null]],
            'reversed(chapter) 9 chapter' => [['chapter', 9], ['chapter', 0]],
            'reversed(section) -1' => [['section', -1]],
            'reversed(first) -1 reversed(second) third 99' => [['first', -1], ['second', null], ['third', 99]],
        ] : [];
        foreach (['valid' => $valid, 'invalid' => $invalid] as $kind => $count) {
            $path = __DIR__.'/../proof/wpt/css/css-lists/parsing/'.$property.'-'.$kind.'.html';
            $source = file_get_contents($path);
            self::assertIsString($source);
            preg_match_all("/^test_{$kind}_value\\('{$property}', '([^']+)'/m", $source, $matches);
            self::assertCount($count, $matches[1]);
            foreach ($matches[1] as $input) {
                $value = str_replace('\\\\', '\\', $input);
                $strings = [];
                $css = Tokenizer::prepare($property.':'.$value, $strings);
                if ($kind === 'valid' && isset($expected[$value])) {
                    $list = $expected[$value];
                    self::assertSame([[$property, $list, false]], Declarations::parse($css, strings: $strings), $value);
                    if ($increment) {
                        $list[] = ['page', 1];
                    }
                    self::assertSame([[$property, $list, false]], Declarations::parse($css, true, $strings), $value);
                    unset($expected[$value]);
                    continue;
                }
                if ($kind === 'valid' && isset($reversed[$value])) {
                    self::assertSame([[$property, $reversed[$value], false]], Declarations::parse($css, strings: $strings), $value);
                    unset($reversed[$value]);
                } else {
                    try {
                        Declarations::parse($css, strings: $strings);
                        self::fail($value);
                    } catch (InvalidArgumentException $error) {
                        self::assertStringContainsString('counter declaration', $error->getMessage(), $css);
                    }
                }
                try {
                    Declarations::parse($css, true, $strings);
                    self::fail($value);
                } catch (InvalidArgumentException $error) {
                    self::assertStringContainsString('page counter declaration', $error->getMessage(), $css);
                }
            }
        }
        self::assertSame([], $expected);
        self::assertSame([], $reversed);
    }

    #[TestWith(['part\ 8', 'part\20 8'])]
    #[TestWith(['\31 23', '\00003123'])]
    #[TestWith(['a\,b', 'a\2c b'])]
    #[TestWith(['a\)b', 'a\29 b'])]
    #[TestWith(['\7b step\7d', '\{step\}'])]
    #[TestWith(['\7ae0', '章'])]
    #[TestWith(['\50 art', 'Part'])]
    #[TestWith(['\31', '\000031'])]
    #[TestWith(['\31 8', '\31\38'])]
    public function testEscapedCounterNamesMatchAcrossDeclarationsAndReferences(string $declared, string $read): void
    {
        $format = '<style>body {counter-reset:%1$s  3 part 10} h2 {counter-increment:%2$s;'
            .'bookmark-label:counter(%1$s) " " content(); string-set:Title counter(%2$s)}'
            .'h2::before {content:counters(%2$s, ".") "/" counter(part) " "}'
            .'@page {@top-center {content:string(Title)}}'
            .'@supports (counter-set:%2$s  9) {h2 + h2 {counter-set:%1$s  9}}</style>'
            .'<h2>Orders</h2><h2>Returns</h2>';
        $pdf = Pdf::html(sprintf($format, $declared, $read))->output();
        self::assertSame(Pdf::html(sprintf($format, 'Item', 'Item'))->output(), $pdf);
        self::assertStringContainsString('/Title <'.bin2hex('4 Orders').'>', $pdf);
        self::assertStringContainsString('/Title <'.bin2hex('9 Returns').'>', $pdf);
    }

    public function testEscapedPageCountersControlLabelsAndMargins(): void
    {
        $html = '<style>@page {counter-increment:\70 age 3 part\ 8 2; counter-set:\70 ages 99;'
            .'@top-center {content:counter(pa\67 e) "/" counter(\70 ages) " " counter(part\20 8)}}'
            .'p + p {break-before:page}</style><p>A</p><p>B</p>';
        self::assertSame(['3/2 2', '6/2 4'], $this->labels($html));
        $plain = strtr($html, ['\70 age' => 'page', 'pa\67 e' => 'page', 'part\ 8' => 'item', 'part\20 8' => 'item']);
        self::assertSame(Pdf::html($plain)->output(), Pdf::html($html)->output());
    }

    public function testEscapedNoneClearsTheDeclaration(): void
    {
        foreach (['counter-reset', 'counter-increment', 'counter-set'] as $property) {
            $html = '<style>@page {'.$property.':page 7;'.$property.':\4e one; @top-left {content:counter(page)}}'
                .'body {'.$property.':A 7;'.$property.':n\6f ne} p::before {content:counter(A)}</style><p>X</p>';
            self::assertSame(Pdf::html(str_replace(['\4e one', 'n\6f ne'], 'none', $html))->output(), Pdf::html($html)->output());
        }
    }

    #[TestWith(['p {counter-increment:\70 age}'])]
    #[TestWith(['p {counter-reset:reversed(\70 ages)}'])]
    #[TestWith(['p {counter-reset:reversed(\6e one)}'])]
    #[TestWith(['p {counter-set:a 2\61}'])]
    #[TestWith(['p {counter-set:a \6e one}'])]
    #[TestWith(['p {counter-set:\6e one 3}'])]
    #[TestWith(['p {counter-set:\69 nherit}'])]
    #[TestWith(['p {counter-set:\44 efault}'])]
    #[TestWith(['p::before {content:counter(\70 age)}'])]
    #[TestWith(['p::before {content:counter(\6e one)}'])]
    #[TestWith(['p::before {content:target-counter("#x", \70 ages)}'])]
    #[TestWith(['@page {counter-set:pages 3 \6e one}'])]
    #[TestWith(['@page {@top-left {content:counter(\52 evert-layer)}}'])]
    public function testEscapedNamesCannotBypassCounterRestrictions(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$rule.'</style><p id=x>Orders</p>');
    }

    public function testCalculatedCountersNumberPagesAndHeadings(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/calculated-integers-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        self::assertSame(['Sheet 2', 'Sheet 4'], $this->labels($html));
        self::assertStringContainsString('/PageLabels << /Nums [0 << /S /D /St 2 >> 1 << /S /D /St 4 >>]', $pdf->output());
        preg_match_all('~/Title <([0-9a-f]*)> /Parent ~', $pdf->output(), $titles);
        self::assertSame(['5 Orders', '4 Returns'], array_map(hex2bin(...), $titles[1]));
        $fixed = str_replace(['calc(3 / 2)', 'calc(11 / 2)', 'calc(-3 / 2)', 'calc(1 / 2)'], ['2', '6', '-1', '1'], $html);
        self::assertSame(Pdf::html($fixed)->output(), $pdf->output());
    }

    #[TestWith(['calc(.5)', 1])]
    #[TestWith(['calc(-.5)', 0])]
    #[TestWith(['calc(-1.5)', -1])]
    #[TestWith(['calc(1 / 3 + 1 / 3)', 1])]
    #[TestWith(['calc(.499999999999999999)', 0])]
    #[TestWith(['calc(-.500000000000000001)', -1])]
    #[TestWith(['max(-5, -5 / 2)', -2])]
    #[TestWith(['min(5, 5 / 2)', 3])]
    #[TestWith(['round(down, 7, 2)', 6])]
    #[TestWith(['clamp(1, 7 / 3, 4)', 2])]
    #[TestWith(['calc(1e1 * sign(-1px))', -10])]
    #[TestWith(['calc(2147483647 + 1)', 2147483647])]
    #[TestWith(['calc(-2147483648 - 1)', -2147483648])]
    public function testCounterCalculationsRoundTheFinalValue(string $input, int $expected): void
    {
        foreach (['counter-increment', 'counter-set', 'counter-reset'] as $property) {
            $declaration = $property.':Unit '.$input.' Unit calc(3)';
            $list = [['Unit', $expected], ['Unit', 3]];
            self::assertSame([[$property, $list, false]], Declarations::parse($declaration));
            if ($property === 'counter-increment') {
                $list[] = ['page', 1];
            }
            self::assertSame([[$property, $list, false]], Declarations::parse($declaration, page: true));
        }
    }

    public function testCalculatedAmountsKeepCaseAndReversedCounters(): void
    {
        $input = 'counter-reset: Part CALC(1.5) part reversed(Next) MAX(1, 3) reversed(list-item) calc(-1.5)';
        self::assertSame([['Part', 2], ['part', 0], ['Next', 3], ['list-item', -1, true]], Declarations::parse($input)[0][1]);
        self::assertSame([['calc', 0], ['n', 0]], Declarations::parse('counter-reset:calc n')[0][1]);
    }

    #[TestWith(['calc(1px)'])]
    #[TestWith(['calc(1%)'])]
    #[TestWith(['calc(1x)'])]
    #[TestWith(['calc(1 / 0)'])]
    #[TestWith(['calc(1 + 2'])]
    #[TestWith(['calc(1/**/+ 2)'])]
    #[TestWith(['calc(1) 2'])]
    #[TestWith(['calc(1) calc(2)'])]
    #[TestWith(['min(1px, 2)'])]
    #[TestWith(['max(1,)'])]
    #[TestWith(['unknown(1)'])]
    #[TestWith(['1e2'])]
    public function testInvalidAmountsFailEvenInInactiveRules(string $amount): void
    {
        foreach (['p', '@page'] as $selector) {
            try {
                Pdf::html('<style>@media screen {'.$selector.' {counter-set:A '.$amount.'}}</style>X');
                self::fail($amount);
            } catch (InvalidArgumentException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
    }

    public function testCalculatedPageIncrementsKeepTheDefaultPageStep(): void
    {
        $html = '<style>@page {counter-increment:Unit calc(3 / 2) pages calc(9);'
            .'@top-left {content:counter(Unit) "/" counter(page) "/" counter(pages)}}'
            .'@page :first {counter-set:Unit max(2, 3)}</style>X<p style="break-before:page">Y</p>';
        self::assertSame(['3/1/2', '5/2/2'], $this->labels($html));
    }

    public function testCalculatedAmountsRespectTheParserLimits(): void
    {
        $sum = implode(' + ', array_fill(0, 32, '1'));
        self::assertSame([['A', 32], ['B', 32]], Declarations::parse("counter-set:A calc($sum) B calc($sum)")[0][1]);
        $this->expectException(InvalidArgumentException::class);
        Declarations::parse("counter-increment:A calc($sum + 1)");
    }

    public function testCalculatedCountersFollowTheCascade(): void
    {
        $css = '<style>body {counter-reset:x calc(2)} p {counter-increment:x calc(5 / 2) !important}'
            .'p:before {content:counter(x)} p + p {counter-set:x calc(3 / 2)}</style>';
        $body = '<p style="counter-increment:x 10">X</p><p>Y</p>';
        self::assertSame(Pdf::html('<p>5X</p><p>2Y</p>')->output(), Pdf::html($css.$body)->output());
    }

    public function testAppendixLettersStartAfterTheSummaryAndFollowAutomaticPageBreaks(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/custom-page-counters-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertCount(3, $pdf->papers);
        self::assertStringNotContainsString('/PageLabels', $pdf->output());
        preg_match_all('/^stream\n(.*?)endstream/ms', $pdf->output(), $streams);
        foreach (['1/3', 'A / 2/3', 'B / 3/3'] as $i => $text) {
            $stream = $streams[1][$i];
            self::assertStringContainsString('15.00 67.50 Tm <'.bin2hex('Sheet 0'.($i + 1)).'> Tj', $stream);
            $left = $i === 0 ? '76.50' : '58.50';
            self::assertStringContainsString($left.' 7.50 Tm <'.bin2hex($text).'> Tj', $stream);
        }
        self::assertSame($pdf->output(), Pdf::html($html)->output());
    }

    public function testRepeatedNamesCompoundIncrementsAndKeepTheLastResetAndSet(): void
    {
        $html = '<style>@page {counter-increment:page 3 unit 4 page -1 unit -1 parts;'
            .'@top-left {content:counter(unit) "/" counter(parts) "/" counter(page) "/" counter(pages)}}'
            .'@page :first {counter-reset:unit 10 unit 1 parts 8 pages 5; counter-set:parts 2 parts 5 pages 2}'
            .'@page :left {counter-increment:unit -2 pages 10}</style>X'
            .'<p style="break-before:page">Y</p><p style="break-before:page">Z</p>';
        self::assertSame(['4/5/2/3', '2/5/3/3', '5/6/5/3'], $this->labels($html));
    }

    public function testHiddenLabelsDoNotStopTheCountersOrResetThemOnOtherNamedSheets(): void
    {
        $html = '<style>@page {counter-increment:total;'
            .'@bottom-left {content:counter(part, lower-alpha) ":" counter(total) ":" counter(page)}}'
            .'@page Part {counter-increment:total part !important}'
            .'@page Part:first {counter-increment:page 0; @bottom-left {content:none}}'
            .'@page Stop {counter-increment:none}</style>'
            .'<div style="page:Part">X</div>Y<div style="page:Stop">Z</div><div style="page:Part">W</div>';
        self::assertSame(['a:2:2', 'a:2:3', 'b:3:4'], $this->labels($html));
    }

    public function testCounterNamesAreCaseSensitiveAndMayContainDigitsAndHyphens(): void
    {
        $html = '<style>@page {counter-increment:Page+2 PAGES 3 page-2 4 page1 --2 _A -note pa/**/ge 7;'
            .'@top-left {content:counter(Page) "/" counter(PAGES) "/" counter(page-2) "/" counter(page1)'
            .'"/" counter(--2) "/" counter(_A) "/" counter(-note) "/" counter(pa) "/" counter(ge)'
            .'"/" counter(unused) "/" counter(page) "/" counter(pages)}}</style>X';
        self::assertSame(['2/3/4/1/1/1/1/1/7/0/1/1'], $this->labels($html));
    }

    public function testOnlyTheRunningNumberSetsThePdfViewerLabel(): void
    {
        $css = '@page {counter-set:section 27 page 4; @top-left {content:counter(section, upper-alpha)'
            .' "/" counter(page, lower-roman)}}';
        $html = '<style>'.$css.'</style>X';
        self::assertSame(['AA/iv'], $this->labels($html));
        self::assertStringContainsString('0 << /S /r /St 4 >>', Pdf::html($html)->output());
        $only = '<style>@page {counter-set:section 27; @top-left {content:counter(section, upper-alpha)}}</style>X';
        self::assertStringNotContainsString('/PageLabels', Pdf::html($only)->output());
    }

    public function testTwoBoxesReadTheSameCounterOnEachSheet(): void
    {
        $html = '<style>@page {counter-increment:index; @top-left {content:counter(index)}'
            .'@bottom-center {content:counter(index, upper-roman)}}</style>X<p style="break-before:page">Y</p>';
        self::assertSame(['1', 'I', '2', 'II'], $this->labels($html));
    }

    public function testTheLabelMustFitWhenTheCustomCounterGainsADigit(): void
    {
        $html = '<style>@page {counter-increment:item; @top-left {content:counter(item); width:10px}}'
            .'@page :first {counter-reset:item 8}</style>X';
        self::assertSame(['9'], $this->labels($html));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The text in the page margin must fit on one line');
        Pdf::html($html.'<p style="break-before:page">Y</p>');
    }

    #[TestWith(['counter-set:one 1 two 2147483648'])]
    #[TestWith(['counter-increment:one 1 two -2147483649'])]
    #[TestWith(['counter-reset:page 0 NoNe'])]
    #[TestWith(['counter-increment:two+3+4'])]
    #[TestWith(['counter-increment:two +/**/2'])]
    #[TestWith(['@top-left {content:counter(revert-layer)}'])]
    #[TestWith(['@top-left {content:counter(DeFaUlt)}'])]
    #[TestWith(['@top-left {content:counter(part, unknown)}'])]
    #[TestWith(['@top-left {content:counter(part two)}'])]
    public function testInvalidCountersFailInInactiveRules(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">@page {'.$css.'}</style>X');
    }

    private function labels(string $html): array
    {
        preg_match_all('/\/Artifact << \/Type \/Pagination >> BDC\n(.*?)EMC/s', Pdf::html($html)->output(), $artifacts);
        preg_match_all('/<([0-9a-f]+)> Tj/', implode('', $artifacts[1]), $labels);

        return array_map(hex2bin(...), $labels[1]);
    }
}
