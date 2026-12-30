<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Pdf;

final class RunningHeaderTest extends TestCase
{
    private function margins(Pdf $pdf): array
    {
        preg_match_all('/^stream\n(.*?)endstream/ms', $pdf->output(), $streams);
        $result = [];
        foreach ($streams[1] as $stream) {
            if (!str_contains($stream, '/MCID ')) {
                continue;
            }
            preg_match_all('~/Artifact << /Type /Pagination >> BDC\nBT\n(.*?)ET\nEMC~s', $stream, $boxes);
            $labels = [];
            foreach ($boxes[1] as $box) {
                preg_match_all('/<([0-9a-f]+)> Tj/', $box, $text);
                $labels[] = hex2bin(implode('', $text[1]));
            }
            $result[] = $labels;
        }
        self::assertCount(count($pdf->papers), $result);

        return $result;
    }

    #[TestWith(['string-set-001', [['hello, world']]])]
    #[TestWith(['string-set-002', [['Chapter Title']]])]
    #[TestWith(['string-set-003', [['Chapter Title']]])]
    #[TestWith(['string-set-004', [['C']]])]
    #[TestWith(['string-set-005', [['1']]])]
    #[TestWith(['string-set-008', [['Chapter Title', 'C', 'Chapter Title']]])]
    #[TestWith(['string-set-009', [['1 of 1']]])]
    #[TestWith(['string-set-012', [['Hello, World']]])]
    #[TestWith(['using-strings-001', [['Section One']]])]
    #[TestWith(['using-strings-002', [['Section Six']]])]
    #[TestWith(['using-strings-003', [[], ['Section Two'], ['Section Four']]])]
    #[TestWith(['using-strings-004', [[], ['Chapter Title'], ['Chapter Title'], ['Chapter Title']]])]
    #[TestWith(['using-strings-005', [['Section One'], ['Section Three'], ['Section Six']]])]
    public function testUpstreamRunningTitles(string $name, array $expected): void
    {
        $source = file_get_contents(__DIR__.'/../proof/wpt/css/css-gcpm/'.$name.'.html');
        self::assertIsString($source);
        self::assertSame(1, preg_match('~<style[^>]*>(.*?)</style>~s', $source, $style));
        preg_match_all('~<h[12][^>]*>.*?</h[12]>|<p\b[^>]*>.*?</p>~s', $source, $blocks);
        $html = '<style>'.$style[1].'</style>';
        foreach ($blocks[0] as $block) {
            $html .= str_starts_with($block, '<p') ? '<p>X</p>' : $block;
        }
        self::assertSame($expected, $this->margins(Pdf::html($html)));
    }

    public function testNamedPagesAndViewerLabels(): void
    {
        $path = __DIR__.'/../proof/fixtures/running-headers-';
        $source = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($source);
        self::assertIsString($reference);
        $pdf = Pdf::html($source);
        $fixed = Pdf::html($reference);
        self::assertSame([
            ['North', 'South', 'North / i'],
            ['South', 'East', 'East / ii'],
            ['East', 'East', 'East / iii', 'East'],
        ], $this->margins($pdf));
        self::assertStringContainsString('/PageLabels << /Nums [0 << /S /r', $pdf->output());
        preg_match_all('~/Title <([0-9a-f]+)> /Parent ~', $pdf->output(), $bookmarks);
        self::assertSame(['North', 'South', 'Eastern hills'], array_map(hex2bin(...), $bookmarks[1]));
        preg_match_all('/^stream\n(.*?)endstream/ms', $fixed->output(), $expected);
        preg_match_all('/^stream\n(.*?)endstream/ms', $pdf->output(), $actual);
        self::assertSame($expected[1], $actual[1]);
    }

    public function testOnlyLiveCountersDetermineViewerLabels(): void
    {
        $fixture = file_get_contents(__DIR__.'/../proof/fixtures/running-counters-print.html');
        self::assertIsString($fixture);
        $pdf = Pdf::html($fixture);
        self::assertSame([
            ['Orders - 001 / p. 1', 'i / 3'],
            ['Orders - 001 / p. 1', 'ii / 3'],
            ['Returns - 003 / p. 3', 'iii / 3'],
        ], $this->margins($pdf));
        self::assertStringContainsString('/PageLabels << /Nums [0 << /S /r >>] >>', $pdf->output());
    }

    public function testAHeadingThatSpansPagesKeepsItsFirstPageNumber(): void
    {
        $html = <<<'HTML'
            <style>
              @page {
                size: 360px 84px; margin: 30px 10px;
                @top-left { content: string(Title, first-except) }
              }
              @page :first { counter-set: page 21 }
              h2 { string-set: Title content() " / " counter(page) " of " counter(pages) }
            </style>
            <h2>North<br>West</h2><p>Report</p>
            HTML;
        $pdf = Pdf::html($html);
        self::assertSame([[], ['North West / 21 of 3'], ['North West / 21 of 3']], $this->margins($pdf));
        self::assertStringNotContainsString('/PageLabels', $pdf->output());
    }

    public function testCounterValuesAreCapturedAfterPageRulesEvenWithoutBoxes(): void
    {
        $html = <<<'HTML'
            <style>
              @page {counter-increment: Seq 2}
              @page :first {counter-reset: Seq 4; counter-set: page 7}
              @page :left { @top-left {content: string(A) "/" string(B) "/" string(C) "/" counter(Seq)} }
              h2 { string-set: A counter(page, Code), B counters(Seq, ".", upper-alpha),
                               C counter(seq) ":" counter(pages, symbols(cyclic "Less" "More")) }
              p { break-before: page }
            </style>
            <style>@counter-style Code {system: extends decimal; pad: 2 "0"}</style>
            <h2>First</h2><p>Next</p>
            HTML;
        self::assertSame([[], ['07/F/0:More/8']], $this->margins(Pdf::html($html)));
    }

    #[TestWith([' ', 'A'])]
    #[TestWith(['\200b ', 'A'])]
    #[TestWith(['\a0 ', '  A'])]
    public function testAStoredCounterUsesTheSameSpacingAsALiveCounter(string $space, string $expected): void
    {
        $symbol = str_repeat($space, $space === '\a0 ' ? 2 : 42).'A';
        $counter = 'counter(page, symbols(cyclic "'.$symbol.'"))';
        $html = '<style>@page {size:120px 80px; margin:30px 0;'
            .'@top-left {content:string(x)} @bottom-left {content:'.$counter.'}}'
            .'h1 {string-set:x '.$counter.'}</style><h1>A</h1>';
        self::assertSame([[$expected, $expected]], $this->margins(Pdf::html($html)));
    }

    #[TestWith([-6])]
    #[TestWith([-5])]
    public function testNegativeWordSpacingFitsTheSameSavedAndLiveCounter(int $spacing): void
    {
        $symbol = str_repeat(' \a0 ', 27).'A';
        $counter = 'counter(page, symbols(cyclic "'.$symbol.'"))';
        $html = '<style>@page {size:60px 80px; margin:30px 0; font:10px Courier; word-spacing:'.$spacing.'px;'
            .'@top-left {content:string(x)} @bottom-left {content:'.$counter.'}}'
            .'h1 {string-set:x '.$counter.'}</style><h1>A</h1>';
        $expected = str_repeat(' ', 53).'A';
        self::assertSame([[$expected, $expected]], $this->margins(Pdf::html($html)));
    }

    public function testSavedCounterSpacesStillCountWhenTheyExceedTheSheetWidth(): void
    {
        $symbol = str_repeat(' \a0 ', 28).'A';
        $html = '<style>@page {size:60px 80px; margin:30px 0; font:10px Courier; word-spacing:-5px;'
            .'@top-left {content:string(x)}} h1 {string-set:x counter(page, symbols(cyclic "'.$symbol.'"))}</style>'
            .'<h1>A</h1>';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must fit on one line');
        Pdf::html($html);
    }

    public function testFirstAndLastTitlesKeepTheirOpeningPageAndCounterStyleFallback(): void
    {
        $html = <<<'HTML'
            <style>
              @page {
                @top-left { content: string(x, start) "/" string(x) "/" string(x, last) "/" counter(page, UPPER-LATIN) }
              }
              h2 { string-set: x content() counter(page, upper-latin) }
              p { break-before: page }
              @counter-style upper-alpha { system: extends decimal; pad: 2 "0"; range: 1 1; fallback: More }
              @counter-style More { system: extends upper-roman }
            </style>
            <h2>A</h2><h2>B</h2><p>Next</p><h2>C</h2><h2>D</h2><p>End</p>
            HTML;
        self::assertSame([['A01/A01/B01/01'], ['B01/CII/DII/II'], ['DII/DII/DII/III']], $this->margins(Pdf::html($html)));
    }

    public function testInlineAndStylesheetCountersUseTheSamePrintStyle(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-left { content: string(item) } }
              h1 { string-set: item counter(page, Code) }
              p { break-before: page; string-set: item "old" }
            </style>
            <style media="print">@counter-style Code {symbols: North South}</style>
            <style media="screen">@counter-style Code {symbols: East West}</style>
            <h1>One</h1><p style="string-set: item COUNTER(page, Code)">Two</p>
            HTML;
        self::assertSame([['North'], ['South']], $this->margins(Pdf::html($html)));
    }

    public function testSplitHeadingSetsTheWholeTitleOnlyOnItsFirstSheet(): void
    {
        $html = <<<'HTML'
            <style>
              @page {
                size: 280px 84px; margin: 30px 10px;
                @top-left { content: string(h) }
                @bottom-left { content: string(h, first-except) }
              }
              h2 { string-set: h content(); text-transform: uppercase; bookmark-level: none }
            </style>
            <h2>North<span hidden>East</span><br>We<wbr>st</h2><p>Details</p>
            HTML;
        $pdf = Pdf::html($html);
        self::assertSame([['North West'], ['North West', 'North West'], ['North West', 'North West']],
            $this->margins($pdf));
        self::assertStringNotContainsString('/Outlines', $pdf->output());
        self::assertStringNotContainsString('/PageLabels', $pdf->output());
    }

    public function testNamesAreIndependentAndTheWinningDeclarationReplacesTheWholeList(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-left { content: "A" STRING(Tag, FIRST) "/" string(tag) "/" string(missing) } }
              p { string-set: Tag "Old", missing "Old" }
              @media print {
                p.on { string-set: Tag attr(DATA-Code, "B, C") " " CONTENT(text), tag attr(title, content()) !important }
              }
              .next { break-before: page; string-set: none }
            </style>
            <p class="on" style="string-set: none" title="Short">Full</p>
            <p hidden>Secret</p>
            <p class="next">Next</p>
            <p class="on" data-code="D" style="break-before:page">End</p>
            HTML;
        self::assertSame([['AB, C Full/Short/'], ['AB, C Full/Short/'], ['AD End/End/']],
            $this->margins(Pdf::html($html)));
    }

    public function testAnAssignmentOnASheetWithoutMarginBoxesSurvivesAnInvalidTypedAttribute(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-left { content: string(Title, last) } }
              @page :first { @top-left { content: none } }
              h1 { string-set: Title content() }
              h2 { break-before: page; string-set: Title "Other", code attr(data-code raw-string) }
            </style>
            <h1>Opening</h1><h2>Details</h2>
            HTML;
        self::assertSame([[], ['Opening']], $this->margins(Pdf::html($html)));
    }

    public function testInlineContentsAndIndependentCaseChanges(): void
    {
        $css = '<style>@page { @top-left { content: string(Head); text-transform: lowercase } }</style>';
        $pdf = Pdf::html($css.'<h1 style="string-set: Head contents; text-transform: uppercase">Mixed Case</h1>');
        self::assertSame([['mixed case']], $this->margins($pdf));
        self::assertStringContainsString('/Title <'.bin2hex('Mixed Case').'>', $pdf->output());
    }

    public function testAnEmptyValueClearsTheRunningTitle(): void
    {
        $html = '<style>@page { @top-left {content: "[" string(page, last) "]"} }'
            .'h1 {string-set:page attr(title,content())} p {break-before:page}</style>'
            .'<h1>Old</h1><h1 title="">New</h1><p>Next</p>';
        self::assertSame([['[]'], ['[]']], $this->margins(Pdf::html($html)));
    }

    public function testEachTitleCollapsesSpacesWithoutTrimmingTheJoinBetweenParts(): void
    {
        $html = '<style>@page { @top-left {content:"A" string(h) "B"} }'
            .'h1 { string-set:h attr(title) "  " content() attr(data-end,"  ") }</style>'
            .'<h1 title="   ">Red   Fox</h1>';
        self::assertSame([['A Red Fox B']], $this->margins(Pdf::html($html)));
    }

    public function testRunningTitlesRejectBlocksInsideHeadings(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Use only text and inline elements inside a heading.');
        Pdf::html('<style>@page { @top-left {content:string(x) "/" string(x, last)} }'
            .'h1 {string-set:x content()}</style><h1>A<div>B</div>C</h1>');
    }

    public function testOnlyTheFirstAndLastTitlesOnEachSheetAffectLaterSheets(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-left {content:"[" string(x, start) "/" string(x) "/" string(x, last) "/" string(x, first-except) "]"} }
              h1 {string-set:x attr(title), x content()}
              p {break-before:page}
            </style>
            <h1 title="A">B</h1><h1 title="C">D</h1><h1 title="E">F</h1>
            <p>Next</p><h1 title="G">H</h1><h1 title="I">J</h1>
            <p>End</p>
            HTML;
        self::assertSame([['[A/A/F/]'], ['[F/G/J/]'], ['[J/J/J/J]']], $this->margins(Pdf::html($html)));
    }

    public function testUnusedAssignmentsSkipAttributeValuesButStillRequireTypedAttributes(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-left {content:string(h, last)} }
              @media screen { @page { @top-right {content:string(unused)} } }
              h1 {string-set:unused attr(title), h content()}
              h2 {string-set:h attr(title), unused attr(data-code raw-string)}
            </style>
            <h1 title="Café">North</h1><h2 title="Café">South</h2>
            HTML;
        self::assertSame([['North']], $this->margins(Pdf::html($html)));
    }

    public function testCountersAloneNeedNoRunningTitles(): void
    {
        $html = '<style>@page { @top-left {content:counter(page)} }'
            .'p {string-set:x attr(title)}</style><p title="Café">Text</p>';
        self::assertSame([['1']], $this->margins(Pdf::html($html)));
    }

    #[TestWith(['"\A0 X\A0\A0 Y\A0"'])]
    #[TestWith(['attr(title)'])]
    #[TestWith(['attr(data-code, "\A0 X\A0\A0 Y\A0")'])]
    #[TestWith(['content()'])]
    public function testNonbreakingSpacesSurviveInEveryTitleSource(string $value): void
    {
        $html = '<style>@page { @top-left {content:string(h)} } h1 {string-set:h '.$value.';text-transform:uppercase}</style>'
            .'<h1 title="&nbsp;X&nbsp;&nbsp;Y&nbsp;">&nbsp;X<span>&nbsp;&nbsp;</span>Y&nbsp;</h1>';
        self::assertSame([[' X  Y ']], $this->margins(Pdf::html($html)));
    }

    public function testZeroWidthCharactersAndCollapsedSpacesDoNotExhaustTheWidthLimit(): void
    {
        $spaces = str_repeat('string(x) "\200B" ', 150);
        $html = '<style>@page { @top-left {content:'.$spaces.'} @bottom-left {content:"A" '.$spaces.'counter(page)} }'
            .'h1 {string-set:x " "}</style><h1>Title</h1>';
        self::assertSame([['A 1']], $this->margins(Pdf::html($html)));
    }

    public function testNarrowNonbreakingSpacesCanFitMoreCharactersThanCollapsedWords(): void
    {
        $html = '<style>@page {size:84px 100px; margin:30px 0; @top-left {font:20px Courier; word-spacing:-11px;'
            .'content:string(h)} } h1 {string-set:h attr(title)}</style><h1 title="'.str_repeat('&nbsp;', 80).'">X</h1>';
        self::assertSame([[str_repeat(' ', 80)]], $this->margins(Pdf::html($html)));
    }

    #[TestWith(['counter(page)', '1'])]
    #[TestWith(['string(s0) "/" string(s0, last)', 'X/X'])]
    public function testSharedAssignmentsUseBoundedMemory(string $content, string $expected): void
    {
        $assignments = [];
        for ($i = 0; $i < 400; ++$i) {
            $assignments[] = 's'.$i.' content()';
        }
        $html = '<style>@page { @top-center {content:'.$content.'} } p {string-set:'.implode(',', $assignments).'}'
            .'</style>'.str_repeat('<p>X</p>', 300);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $pdf = Pdf::html($html);
        self::assertLessThan(12 * 1024 * 1024, memory_get_peak_usage() - $before);
        self::assertSame([$expected], $this->margins($pdf)[0]);
    }

    public function testRepeatedAssignmentsToAUsedNameDoNotAccumulateAcrossElements(): void
    {
        $html = '<style>@page { @top-left {content:string(x) "/" string(x, last)} }'
            .'p {string-set:x "First",'.str_repeat('x content(),', 400).'x "Last"}</style>'.str_repeat('<p>X</p>', 300);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $pdf = Pdf::html($html);
        self::assertLessThan(12 * 1024 * 1024, memory_get_peak_usage() - $before);
        self::assertSame(array_fill(0, count($pdf->papers), ['First/Last']), $this->margins($pdf));
    }

    public function testAnEmptyLineBeforeAHeadingKeepsThePreviousStartValue(): void
    {
        $html = '<style>@page { @top-left {content:string(h, start) "/" string(h)} }'
            .'h1 {string-set:h content()} p {break-before:page}</style>'
            .'<h1>North</h1><p><br></p><h1>South</h1>';
        self::assertSame([['North/North'], ['North/South']], $this->margins(Pdf::html($html)));
    }

    public function testZeroAdvanceSpacesStillHaveABoundedExpansion(): void
    {
        $html = '<style>@page { @top-left {font:20px Courier; word-spacing:-12px; content:string(h)} }'
            .'h1 {string-set:h '.str_repeat('attr(title) ', 1024).'}</style>'
            .'<h1 title="'.str_repeat('&nbsp;', 64).'">X</h1>';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The complete label exceeds the 65535-character limit.');
        Pdf::html($html);
    }

    public function testChangingSheetWidthKeepsTheAssignmentOnTheFirstSheet(): void
    {
        $html = <<<'HTML'
            <style>
              @page {
                size: 220px 80px; margin: 30px 10px;
                @top-left { content: string(h) }
                @bottom-left { content: string(h, first-except) }
              }
              @page :first { size: 180px 80px }
              h1 { width: 25%; string-set: h content(); text-transform: uppercase }
            </style>
            <h1>Ship<span>ping</span> rate</h1>
            HTML;
        $title = 'Shipping rate';
        self::assertSame([[$title], [$title, $title], [$title, $title]], $this->margins(Pdf::html($html)));
    }

    public function testRepeatedLongValuesMustFitTheMargin(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must fit on one line');
        Pdf::html('<style>@page { @top-center {content:string(name)} } h1 {string-set:name '
            .str_repeat('attr(title) ', 1000).'}</style><h1 title="'.str_repeat('X', 50000).'">Heading</h1>');
    }

    #[TestWith(['p { string-set: h counter() }'])]
    #[TestWith(['p { string-set: h counter(page, "x") }'])]
    #[TestWith(['p { string-set: h counter(page, Missing) }'])]
    #[TestWith(['p { string-set: h counters(page) }'])]
    #[TestWith(['p { string-set: h counters(page, upper-roman) }'])]
    #[TestWith(['@media screen { p { string-set: h counter(page, Missing) } }'])]
    #[TestWith(['@media screen { @counter-style Code { symbols: X } } p { string-set: h counter(page, Code) }'])]
    #[TestWith(['p { string-set: heading }'])]
    #[TestWith(['span { string-set: heading content() }'])]
    #[TestWith(['p { string-set: 1heading content() }'])]
    #[TestWith(['p { string-set: default "test" }'])]
    #[TestWith(['p { string-set: none "test" }'])]
    #[TestWith(['p { string-set: x content(), }'])]
    #[TestWith(['p { string-set: x attr(title),,y "z" }'])]
    #[TestWith(['p { string-set: x content(before) }'])]
    #[TestWith(['p { string-set: x attr(title, "a", "b") }'])]
    #[TestWith(['@page { @top-left {content: string()} }'])]
    #[TestWith(['@page { @top-left {content: string(12)} }'])]
    #[TestWith(['@page { @top-left {content: string(inherit)} }'])]
    #[TestWith(['@page { @top-left {content: string(title,)} }'])]
    #[TestWith(['@page { @top-left {content: string(title, next)} }'])]
    #[TestWith(['@page { @top-left {content: string(title, first, last)} }'])]
    public function testUnsupportedSyntax(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p><span>Title</span></p>');
    }
}
