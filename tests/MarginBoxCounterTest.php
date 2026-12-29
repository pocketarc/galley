<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\PageCounters;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class MarginBoxCounterTest extends TestCase
{
    public function testPageCounterRulesMatchDuringMeasurementAndRendering(): void
    {
        $html = <<<'HTML'
            <style>
              @page { --step: Part 2; counter-increment: var(--step); @top-left { content: counter(page) } }
              @page :first { counter-reset: Part 5 }
              @page :blank { --step: page 0 }
              @page :nth(3) { --step: page 3 Part }
              @page Notes { counter-set: page 7 }
            </style>
            A<p style="page:Notes;break-before:right">B</p>
            HTML;
        $flow = Flow::read($html, new Paper());
        $sequence = new PageCounters($flow->initialCounters());
        $values = [];
        foreach (['', null, 'Notes'] as $index => $name) {
            $rules = $flow->pageCountersFor($name, $index);
            $margins = $flow->marginsFor($name, $index);
            unset($margins['boxes']);
            self::assertSame($margins, $rules);
            $values[] = $sequence->advance($rules);
        }
        self::assertSame([1, 1, 7], array_column($values, 'page'));
        self::assertSame([7, 7, 8], array_column($values, 'Part'));
    }

    public function testMarginBoxCounterChangesDoNotAffectPageReferences(): void
    {
        $css = '@page { @top-left {counter-increment:page 2; content:counter(page) "/" counter(pages)}'
            .' @bottom-right {counter-increment:page 4; content:counter(page) "/" counter(pages)} }'
            .'@page Notes {counter-set:page 7} p {page:Notes; break-before:right}';
        $numbers = 'a::after {content:counter(page) "/" target-counter(attr(href), page)}'
            .'p::before {content:counter(page) "/" counter(pages)}';
        $pdf = Pdf::html('<style>'.$css.$numbers.'</style><a href="#x">A</a><p id=x>B</p>');
        $fixed = Pdf::html('<style>'.$css.'</style><a href="#x">A1/7</a><p id=x>7/3B</p>');
        self::assertSame($fixed->output(), $pdf->output());
        self::assertSame(['3/3', '5/3', '4/3', '6/3', '9/3', '11/3'], $this->labels($pdf));
    }

    public function testGalleyAppliesTheAutomaticIncrementOnlyToThePage(): void
    {
        $html = '<style>@page {counter-increment:Part 2; @top-left {counter-increment:inherit; content:counter(page)}}'
            .'p::after {content:counter(page)} p {break-before:page}</style><p>A</p><p>B</p>';
        $flow = Flow::read($html, new Paper());
        self::assertSame([['Part', 2], ['page', 1]], $flow->pageCountersFor('', 0)['increment']);
        self::assertSame([['Part', 2]], $flow->marginsFor('', 0)['boxes']['top-left']['counter-increment']);
        self::assertSame(['1', '2'], $this->labels(Pdf::html($html)));
    }

    public function testGalleyValidatesMarginBoxesWhenItWritesThePdf(): void
    {
        $html = '<style>@page {@top-left {content:counter(page); font-size:12px; letter-spacing:0.1em}}'
            .'p::before {content:counter(page)}</style><p>A</p>';
        $flow = Flow::read($html, new Paper());
        self::assertSame([['page', 1]], $flow->pageCountersFor('', 0)['increment']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Each CSS length must resolve to a whole number of pixels');
        Pdf::html($html);
    }

    public function testCounterChangesInOneMarginBoxLeaveThePageAndOtherBoxesUnchanged(): void
    {
        $html = <<<'HTML'
            <style>
              html { counter-reset: Part 10 }
              @page {
                counter-increment: Part;
                @top-left { content: counter(Part) }
                @top-right { counter-increment: Part 2 Part; content: counters(Part, ".") }
                @bottom-left { counter-set: Part 7 Part 8; counter-increment: Part; counter-reset: Part 1; content: counter(Part) }
                @bottom-right { content: counter(Part) }
              }
            </style>
            A<p style="break-before:page">B</p>
            HTML;
        self::assertSame(['11', '14', '11', '8', '12', '15', '12', '8'], $this->labels(Pdf::html($html)));
    }

    #[TestWith(['Part 2', '1/7', '2/7'])]
    #[TestWith(['page 3 Part 2', '6/7', '9/7'])]
    #[TestWith(['none', '1/5', '2/5'])]
    public function testInheritedCounterDeclarationsUseExplicitPageValues(string $increment, string $first, string $second): void
    {
        $html = '<style>@page {counter-increment:'.$increment.'; counter-reset:Part 5; counter-set:X 9;'
            .'@top-left {counter-reset:InHeRiT;counter-increment:inherit;content:counter(page) "/" counter(Part)}'
            .'@bottom-left {counter-increment:X 3;counter-set:inherit;content:counter(X)}}'
            .'</style>A<p style="break-before:page">B</p>';
        self::assertSame([$first, '9', $second, '9'], $this->labels(Pdf::html($html)));
    }

    #[TestWith(['initial'])]
    #[TestWith(['unset'])]
    #[TestWith(['none'])]
    #[TestWith(['var(--missing)'])]
    public function testCounterVariablesPreserveCaseAndFollowPageSelectors(string $clear): void
    {
        $html = '<style>html {--start:Part 3 part 8} @page {--step:Part 2; @top-center {counter-reset:var(--start);'
            .'counter-increment:var(--step);counter-set:var(--end, part 7);content:counter(Part) "/" counter(part)}}'
            .'@page :first {--step:Part calc(3 / 2) part;@top-center {counter-set:'.$clear.'}}'
            .'@page :left {@top-center {--step:part 2;counter-set:Part 6 !important;counter-set:part 9}}'
            .'</style>A<p style="break-before:page">B</p><p style="break-before:page">C</p>';
        self::assertSame(['5/9', '6/10', '5/7'], $this->labels(Pdf::html($html)));
    }

    public function testOnlyThePageNumberInTheFooterChanges(): void
    {
        $pdf = Pdf::html('<style>@page {@top-left {content:counter(page)}'
            .'@bottom-right {counter-increment:page;content:"Next " counter(page)}}'
            .'</style>A<p style="break-before:page">B</p>');
        self::assertSame(['1', 'Next 2', '2', 'Next 3'], $this->labels($pdf));
        self::assertStringNotContainsString('/PageLabels', $pdf->output());
    }

    #[TestWith(['upper-roman', 'IV', '/S /R'])]
    #[TestWith(['decimal', '4', '/S /D'])]
    public function testMatchingVisiblePageNumbersSetThePdfViewerLabel(string $style, string $text, string $format): void
    {
        $pdf = Pdf::html('<style>@page {@top-left {counter-increment:page 3;content:counter(page, upper-roman)}'
            .'@top-right {visibility:hidden;content:counter(page)}'
            .'@bottom-left {counter-set:page 4;content:counters(page, ".", '.$style.')}}</style>A');
        self::assertSame(['IV', $text], $this->labels($pdf));
        self::assertStringContainsString('/PageLabels << /Nums [0 << '.$format.' /St 4 >>]', $pdf->output());
    }

    public function testConflictingPageNumbersFallBackToTheRunningPageNumberInDecimal(): void
    {
        $pdf = Pdf::html('<style>@page {counter-set:page 7;'
            .'@top-left {counter-reset:page 2;content:counter(page, lower-roman)}'
            .'@bottom-left {counter-increment:page;content:counter(page, lower-roman)}}</style>A');
        self::assertSame(['ii', 'viii'], $this->labels($pdf));
        self::assertStringContainsString('/PageLabels << /Nums [0 << /S /D /St 7 >>]', $pdf->output());
    }

    #[TestWith(['pages 10'])]
    #[TestWith(['reversed(pages)'])]
    #[TestWith(['reversed(\70 ages)'])]
    public function testCounterDeclarationsOnElementsPagesAndMarginBoxesDoNotChangeTheTotalPageCount(string $reset): void
    {
        $html = <<<HTML
            <style>
              html { counter-reset: $reset }
              p { counter-reset: pages 2; counter-increment: pages; counter-set: pages 99; string-set: Label counter(pages) }
              @page {
                counter-set: pages 5;
                @top-center { counter-reset: pages 4; counter-increment: pages; counter-set: pages 7;
                  content: counter(page) "/" counter(pages) "/" string(Label) }
              }
            </style>
            <p>A</p>
            HTML;
        self::assertSame(['1/1/1'], $this->labels(Pdf::html($html)));
    }

    public function testCounterChangesInAnAbsentMarginBoxHaveNoEffect(): void
    {
        $html = '<style>@page {@top-left {counter-reset:Part 8;counter-increment:page;content:none}'
            .'@bottom-left {content:counter(Part) "/" counter(page)}}'
            .'</style>A<p style="break-before:page">B</p>';
        self::assertSame(['0/1', '0/2'], $this->labels(Pdf::html($html)));
    }

    public function testLocalCounterOverflowFailsBeforeTheFinalAssignment(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The page counter is outside the supported integer range.');
        PageCounters::forBox(['page' => PHP_INT_MAX], [
            'counter-reset' => [], 'counter-increment' => [['page', 1]], 'counter-set' => [['page', 1]],
        ]);
    }

    public function testTheLocalPageNumberMustFitTheMarginBox(): void
    {
        $html = '<style>@page {@top-left {counter-increment:page 8;content:counter(page);width:10px}}</style>A';
        self::assertSame(['9'], $this->labels(Pdf::html($html)));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The text in the page margin must fit on one line');
        Pdf::html($html.'<p style="break-before:page">B</p>');
    }

    public function testRootCounterValuesAreTakenBeforeChildElementsChangeThem(): void
    {
        $html = '<style>html {counter-reset:Part 2147483647 reversed(X);counter-increment:Part;counter-set:Y 7}'
            .'p {counter-increment:X -1;counter-set:Part 1 Y 2} p + p {break-before:page}'
            .'@page {@top-left {content:counter(Part) "/" counter(X) "/" counter(Y)}}'
            .'</style><p>A</p><p>B</p>';
        self::assertSame(['2147483647/3/7', '2147483647/3/7'], $this->labels(Pdf::html($html)));
    }

    public function testBookmarksAndRunningTitlesStayTheSameWhenMarginBoxNumbersChange(): void
    {
        $html = <<<'HTML'
            <style>
              h2 { string-set: Label counter(page); bookmark-label: content() " " counter(page) }
              h2 + h2 { break-before: page }
              a::after { content: target-counter(attr(href), page) }
              @page { @bottom-left { counter-increment: page 2; content: string(Label) "/" counter(page) } }
            </style>
            <h2>Orders</h2><h2 id="end">Returns</h2><a href="#end">End</a>
            HTML;
        $pdf = Pdf::html($html);
        self::assertSame(['1/3', '2/4'], $this->labels($pdf));
        self::assertStringContainsString('/Title <'.bin2hex('Returns 2').'>', $pdf->output());
        $literal = str_replace('target-counter(attr(href), page)', '"2"', $html);
        self::assertSame(Pdf::html($literal)->output(), $pdf->output());
    }

    private function labels(Pdf $pdf): array
    {
        preg_match_all('/\/Artifact << \/Type \/Pagination >> BDC\n(.*?)EMC/s', $pdf->output(), $artifacts);
        preg_match_all('/<([0-9a-f]+)> Tj/', implode('', $artifacts[1]), $labels);

        return array_map(hex2bin(...), $labels[1]);
    }
}
