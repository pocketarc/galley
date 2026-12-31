<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\DeclarationContext;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Pdf;

final class CustomPageCounterTest extends PaginationTestCase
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
            'section -1' => [['section', -1]],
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
                $css = $property.':'.$value;
                if ($kind === 'valid' && isset($expected[$value])) {
                    $list = $expected[$value];
                    self::assertSame([[$property, $list, false]], Declarations::parse($css), $css);
                    if ($increment) {
                        $list[] = ['page', 1];
                    }
                    self::assertSame([[$property, $list, false]], Declarations::parse($css, DeclarationContext::Page), $css);
                    unset($expected[$value]);
                    continue;
                }
                if ($kind === 'valid' && isset($reversed[$value])) {
                    self::assertSame([[$property, $reversed[$value], false]], Declarations::parse($css), $css);
                    unset($reversed[$value]);
                } else {
                    try {
                        Declarations::parse($css);
                        self::fail($css);
                    } catch (InvalidArgumentException $error) {
                        self::assertStringContainsString('counter declaration', $error->getMessage(), $css);
                    }
                }
                try {
                    Declarations::parse($css, DeclarationContext::Page);
                    self::fail($css);
                } catch (InvalidArgumentException $error) {
                    self::assertStringContainsString('page counter declaration', $error->getMessage(), $css);
                }
            }
        }
        self::assertSame([], $expected);
        self::assertSame([], $reversed);
    }

    public function testAppendixLettersStartAfterTheSummaryAndFollowAutomaticPageBreaks(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/custom-page-counters-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertCount(3, $pdf->papers);
        $bytes = $pdf->output();
        self::assertStringNotContainsString('/PageLabels', $bytes);
        self::assertSame(['Document', 'P', 'P'], $this->structure($bytes, [1, 1, 1]));
        self::assertSame(3, preg_match_all('/^stream\n(.*?)endstream$/ms', $bytes, $streams));
        foreach (['1/3', 'A / 2/3', 'B / 3/3'] as $i => $text) {
            $stream = $streams[1][$i];
            self::assertSame(2, substr_count($stream, '/Artifact << /Type /Pagination >> BDC'));
            self::assertStringContainsString('15.00 67.50 Tm <'.bin2hex('Sheet 0'.($i + 1)).'> Tj', $stream);
            $left = $i === 0 ? '76.50' : '58.50';
            self::assertStringContainsString($left.' 7.50 Tm <'.bin2hex($text).'> Tj', $stream);
        }
        self::assertSame($bytes, Pdf::html($html)->output());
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

    public function testThePhysicalTotalSurvivesChangesToOtherCountersInTheSameList(): void
    {
        $html = '<style>@page {counter-increment:pages 80 count 2 page 3;'
            .'@top-left {content:counter(count) "/" counter(page) "/" counter(pages)}'
            .'@bottom-left {content:counter(pages) "/" counter(page) "/" counter(count)}}'
            .'@page :first {counter-reset:pages 10 count 1; counter-set:page 7 pages 99}</style>'
            .'A<p style="break-before:page">B</p>';
        self::assertSame(['3/7/2', '2/7/3', '5/10/2', '2/10/5'], $this->labels($html));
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
