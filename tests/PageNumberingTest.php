<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Pdf;

final class PageNumberingTest extends TestCase
{
    public function testHiddenCoverResetsTheNumberBeforeAutomaticAndForcedBreaks(): void
    {
        $pdf = Pdf::html(<<<'HTML'
            <style>
              @page {
                size: 96px 60px;
                margin: 20px 0;
                @bottom-center { content: counter(page, upper-roman) "/" counter(pages, decimal-leading-zero) }
              }
              @page :first { counter-reset: page +5; @bottom-center { content: none } }
            </style>
            Cover<p style="break-before:page">12345678901</p><p style="break-before:page">End</p>
            HTML);

        $this->assertLabels($pdf, [
            null,
            ['14.40 4.50', 'VII/04'],
            ['10.80 4.50', 'VIII/04'],
            ['18.00 4.50', 'IX/04'],
        ]);
    }

    public function testNamedAndFirstRulesCancelEachCounterPropertyIndependently(): void
    {
        $pdf = Pdf::html(<<<'HTML'
            <style>
              @page :first { counter-increment: none }
              @page Report { counter-set: none }
              @page Insert { counter-reset: none; counter-increment: none; counter-set: none }
              @page {
                counter-set: page -5;
                counter-increment: page -2;
                counter-reset: page 40;
                @top-left { content: counter(page) "/" counter(pages) }
              }
            </style>
            <div style="page:Report">A<p style="break-before:page">B</p></div>C<div style="page:Insert">D</div>
            HTML);

        $this->assertLabels($pdf, [
            ['36.00 771.00', '41/4'],
            ['36.00 771.00', '38/4'],
            ['36.00 771.00', '-5/4'],
            ['36.00 771.00', '-4/4'],
        ]);
    }

    public function testOmittedValuesResetBeforeIncrementAndSetAfterwards(): void
    {
        $pdf = Pdf::html(<<<'HTML'
            <style>
              @page {
                counter-increment: page 3;
                @top-left { content: counter(page) " (" counter(page, lower-roman) ")" }
              }
              @page Chapter { counter-reset: page; counter-increment: page }
              @page Insert { counter-set: page }
            </style>
            A<div style="page:Chapter">B</div>C<div style="page:Insert">D</div>E
            HTML);

        $this->assertLabels($pdf, [
            ['36.00 771.00', '3 (iii)'],
            ['36.00 771.00', '1 (i)'],
            ['36.00 771.00', '4 (iv)'],
            ['36.00 771.00', '0 (0)'],
            ['36.00 771.00', '3 (iii)'],
        ]);
    }

    public function testDeclarationsTargetingPagesLeaveBothCountersAlone(): void
    {
        $pdf = Pdf::html(<<<'HTML'
            <style>
              @page { @top-left { content: counter(page, lower-alpha) "/" counter(pages, upper-roman) } }
              @page :first { counter-reset: pages 12 }
              @page Insert { counter-increment: pages -3 }
              @page End { counter-set: pages 0 }
            </style>
            A<div style="page:Insert">B</div><div style="page:End">C</div>
            HTML);

        $this->assertLabels($pdf, [
            ['36.00 771.00', 'a/III'],
            ['36.00 771.00', 'b/III'],
            ['36.00 771.00', 'c/III'],
        ]);
    }

    #[DataProvider('counterStyles')]
    public function testStyleAppliesToBothCounters(string $style, int $value, string $label): void
    {
        $html = '<style>@page { counter-set: page '.$value.';'
            .'@top-left { content: counter(page, '.$style.') "/" counter(pages, '.$style.') } }</style>A';

        $this->assertLabels(Pdf::html($html), [['36.00 771.00', $label]]);
    }

    public static function counterStyles(): iterable
    {
        yield ['decimal', -7, '-7/1'];
        yield ['decimal-leading-zero', -2147483647 - 1, '-2147483648/01'];
        yield ['decimal-leading-zero', -3, '-3/01'];
        yield ['decimal-leading-zero', 0, '00/01'];
        yield ['decimal-leading-zero', 9, '09/01'];
        yield ['decimal-leading-zero', 10, '10/01'];
        yield ['upper-roman', 3999, 'MMMCMXCIX/I'];
        yield ['upper-roman', 4000, '4000/I'];
        yield ['lower-roman', 944, 'cmxliv/i'];
        yield ['lower-roman', 0, '0/i'];
        yield ['upper-alpha', 26, 'Z/A'];
        yield ['lower-alpha', 27, 'aa/a'];
        yield ['upper-latin', 702, 'ZZ/A'];
        yield ['lower-latin', 703, 'aaa/a'];
        yield ['upper-alpha', 2147483647, 'FXSHRXW/A'];
        yield ['upper-alpha', 0, '0/A'];
        yield ['lower-latin', -1, '-1/a'];
    }

    #[DataProvider('romanLabels')]
    public function testRomanLabelFitsExactlyUntilTheThirdSheet(string $counter, array $first): void
    {
        $html = '<style>@page { size:48px 60px; margin:20px 0;'
            .'@bottom-right { content:"p. " counter('.$counter.', lower-roman) } }</style>A<br>B';
        $this->assertLabels(Pdf::html($html), [
            $first,
            ['0.00 4.50', 'p. ii'],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The text in the page margin must fit on one line');
        Pdf::html($html.'<br>C');
    }

    public static function romanLabels(): iterable
    {
        yield ['page', ['7.20 4.50', 'p. i']];
        yield ['pages', ['0.00 4.50', 'p. ii']];
    }

    private function assertLabels(Pdf $pdf, array $expected): void
    {
        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $streams);
        self::assertCount(count($expected), $pdf->papers);
        self::assertCount(count($expected), $streams[1]);
        $start = "/Artifact << /Type /Pagination >> BDC\nBT\n";
        foreach ($streams[1] as $index => $body) {
            $label = $expected[$index];
            self::assertSame($label === null ? 0 : 1, substr_count($body, $start));
            if ($label !== null) {
                [$position, $text] = $label;
                self::assertStringContainsString($start."/F1 12.00 Tf 1 0 0 1 {$position} Tm <"
                    .bin2hex($text)."> Tj\nET\nEMC\n", $body);
            }
        }
    }
}
