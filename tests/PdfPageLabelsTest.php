<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Pdf;

final class PdfPageLabelsTest extends TestCase
{
    public function testTheFivePrintedFootersNeedOnlyThreeLabelRanges(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/page-numbering-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertCount(5, $pdf->papers);
        $this->assertRanges('0 << /S /r >> 2 << /S /D /P (0) >> 4 << /P <4141> >>', $pdf);
        $this->assertMargins(['i / 5', 'ii / 5', '01 / 5', '02 / 5', 'AA / 5'], $pdf);
    }

    public function testTheNumberRestartsAfterRomanFrontMatterWithoutMovingTheBookmarks(): void
    {
        $html = <<<'HTML'
            <html lang="en"><title>Orders</title>
            <style>
              @page { @bottom-center { content: "Page " counter(page) " of " counter(pages) } }
              @page Front { @bottom-center { content: counter(page, lower-roman) } }
              @page Start { counter-reset: page }
            </style>
            <div style="page:Front"><h1>Preface</h1><h1 style="break-before:page">Contents</h1></div>
            <h1 style="page:Start">Chapter 1</h1><h1>Chapter 2</h1>
            HTML;
        $pdf = Pdf::html($html);
        self::assertCount(4, $pdf->papers);
        $this->assertRanges('0 << /S /r >> 2 << /S /D >>', $pdf);
        $this->assertMargins(['i', 'ii', 'Page 1 of 4', 'Page 2 of 4'], $pdf);
        $bytes = $pdf->output();
        self::assertStringContainsString('/Lang (en) /ViewerPreferences << /DisplayDocTitle true >> /Outlines ', $bytes);
        preg_match_all('~\n(\d+) 0 obj\n<< /Type /Page /Parent~', $bytes, $pages);
        preg_match_all('~/Dest \[(\d+) 0 R /XYZ~', $bytes, $bookmarks);
        self::assertCount(4, $pages[1]);
        self::assertSame($pages[1], $bookmarks[1]);
        self::assertSame(4, substr_count($bytes, '/S /H1 '));
    }

    public function testHiddenAndTotalOnlyMarginsLeaveBlankLabelsInANumberedDocument(): void
    {
        $pdf = Pdf::html(<<<'HTML'
            <style>
              @page { @bottom-left { content: counter(page) } }
              @page :first { counter-increment: page 0; @bottom-left { content: none } }
              @page Insert { @bottom-left { content: counter(pages) } }
            </style>
            Cover<p style="break-before:page">Orders</p><div style="page:Insert">Returns</div>Appendix
            HTML);
        $this->assertRanges('0 << /P () >> 1 << /S /D >> 2 << /P () >> 3 << /S /D /St 3 >>', $pdf);
        $this->assertMargins(['1', '4', '3'], $pdf);
    }

    #[TestWith([''])]
    #[TestWith(['counter-reset:page 2'])]
    #[TestWith(['@bottom-center {content: "Page" counter(pages)}'])]
    #[TestWith(['@bottom-center {content: "counter(page)"}'])]
    #[TestWith(['@bottom-center {content:counter(page, lower-roman);content:none}'])]
    #[TestWith(['@bottom-center {content: "Page " counter(page) " of " counter(pages)}'])]
    public function testOrdinaryNumberingAndDocumentsWithoutPageNumbersNeedNoTree(string $rule): void
    {
        $html = '<style>@page {'.$rule.'} @page Appendix {@top-left {content:counter(page,lower-alpha)}}'
            .'@media screen {@page {@top-left {content:counter(page,lower-roman)}}}</style>A<p style="break-before:page">B</p>';
        self::assertStringNotContainsString('/PageLabels', Pdf::html($html)->output());
    }

    public function testStyleConflictsUseDecimalAndAliasesAgreeAcrossBoxes(): void
    {
        $pdf = Pdf::html(<<<'HTML'
            <style>
              @page {
                @top-left { content: counter(page, upper-latin) }
                @bottom-right { content: counter(page, upper-alpha) }
              }
              @page :first { counter-set:page 7; @top-left { content: counter(page, lower-roman) } }
              @page Insert {
                @top-left { content: none }
                @bottom-right { content: counter(page, lower-alpha) "/" counter(page, upper-alpha) }
              }
            </style>
            A<p style="break-before:page">B</p><div style="page:Insert">C</div>
            HTML);
        $this->assertRanges('0 << /S /D /St 7 >> 1 << /S /A /St 8 >> 2 << /S /D /St 9 >>', $pdf);
        $this->assertMargins(['vii', 'G', 'H', 'H', 'i/I'], $pdf);
    }

    #[TestWith(['decimal-leading-zero', 8, ['08', '09', '10'], '0 << /S /D /P (0) /St 8 >> 2 << /S /D /St 10 >>'])]
    #[TestWith(['upper-roman', 3998, ['MMMCMXCVIII', 'MMMCMXCIX', '4000'], '0 << /S /R /St 3998 >> 2 << /S /D /St 4000 >>'])]
    #[TestWith(['upper-alpha', 26, ['Z', 'AA', 'AB'], '0 << /S /A /St 26 >> 1 << /P <4141> >> 2 << /P <4142> >>'])]
    #[TestWith(['lower-alpha', 26, ['z', 'aa', 'ab'], '0 << /S /a /St 26 >> 1 << /P <6161> >> 2 << /P <6162> >>'])]
    #[TestWith(['decimal', -1, ['-1', '0', '1'], '0 << /P <2d31> >> 1 << /P <30> >> 2 << /S /D >>'])]
    #[TestWith(['decimal-leading-zero', -1, ['-1', '00', '01'], '0 << /P <2d31> >> 1 << /P <3030> >> 2 << /S /D /P (0) >>'])]
    public function testLabelRangesEndAtFormattingBoundaries(string $style, int $first, array $labels, string $ranges): void
    {
        $pdf = Pdf::html('<style>@page {size:192px 60px;margin:20px 0;@top-left {content:counter(page,'.$style.')}}'
            .'@page :first {counter-set:page '.$first.'}</style>A<br>B<br>C');
        $this->assertRanges($ranges, $pdf);
        $this->assertMargins($labels, $pdf);
    }

    public function testRepeatedAndDescendingNumbersStartNewRanges(): void
    {
        $html = '<style>@page {size:192px 60px;margin:20px 0;counter-increment:page -1;@top-left {content:counter(page)}}'
            .'@page :first {counter-set:page 2} @page :left {counter-increment:page 0}</style>A<br>B<br>C<br>D';
        $pdf = Pdf::html($html);
        $this->assertRanges('0 << /S /D /St 2 >> 1 << /S /D /St 2 >> 2 << /S /D >> 3 << /S /D >>', $pdf);
        $this->assertMargins(['2', '2', '1', '1'], $pdf);
    }

    public function testLargeCounterValuesStayWithinThePdfIntegerRange(): void
    {
        if (PHP_INT_SIZE < 8) {
            self::markTestSkipped();
        }
        $pdf = Pdf::html('<style>@page {size:192px 60px;margin:20px 0;counter-increment:page 2147483647;'
            .'@top-left {content:counter(page)}}</style>A<br>B');
        $this->assertRanges('0 << /S /D /St 2147483647 >> 1 << /P <'.bin2hex('4294967294').'> >>', $pdf);
        $this->assertMargins(['2147483647', '4294967294'], $pdf);
    }

    public function testLabelAndParentTreesHaveIndependentLeavesAtThePageLimit(): void
    {
        $bytes = $this->numberedPages(8191, '@page {counter-increment:page 2}');
        self::assertSame(8191, substr_count($bytes, '/Type /MCR '));
        self::assertSame(1, preg_match('~/PageLabels << /Kids \[(\d+) 0 R (\d+) 0 R (\d+) 0 R\] >>~', $bytes, $labels));
        self::assertSame(1, preg_match('~\n6 0 obj\n<< /Kids \[(\d+) 0 R (\d+) 0 R (\d+) 0 R\] >>~', $bytes, $parents));
        self::assertSame([], array_intersect(array_slice($labels, 1), array_slice($parents, 1)));
        foreach ([[0, 4094], [4095, 8189], [8190, 8190]] as $leaf => [$first, $last]) {
            $pairs = [];
            for ($index = $first; $index <= $last; ++$index) {
                $pairs[] = $index.' << /S /D /St '.(2 * ($index + 1)).' >>';
            }
            $id = $labels[$leaf + 1];
            self::assertStringContainsString("\n{$id} 0 obj\n<< /Limits [{$first} {$last}] /Nums [".implode(' ', $pairs).'] >>', $bytes);
        }
    }

    public function testSparseLabelRangesKeepTheirPageIndexesAcrossLeaves(): void
    {
        $rule = '@page :left {counter-increment:page 2}';
        $pairs = ['0 << /S /D >>'];
        for ($index = 1, $number = 3; $index <= 8187; $index += 2, $number += 3) {
            $pairs[] = "{$index} << /S /D /St {$number} >>";
        }
        $first = implode(' ', $pairs);
        self::assertStringContainsString('/PageLabels << /Nums ['.$first.'] >>', $this->numberedPages(8189, $rule));

        $bytes = $this->numberedPages(8191, $rule);
        self::assertSame(1, preg_match('~/PageLabels << /Kids \[(\d+) 0 R (\d+) 0 R\] >>~', $bytes, $labels));
        self::assertStringContainsString("\n{$labels[1]} 0 obj\n<< /Limits [0 8187] /Nums [{$first}] >>", $bytes);
        $last = '8188 << /S /D /St 12283 >> 8189 << /S /D /St 12285 >> 8190 << /S /D /St 12286 >>';
        self::assertStringContainsString("\n{$labels[2]} 0 obj\n<< /Limits [8188 8190] /Nums [{$last}] >>", $bytes);
    }

    public function testBlankLabelsContinueAcrossLeavesUntilNumberingResumes(): void
    {
        $pdf = Pdf::html('<style>@page {size:96px 40px;margin:0 0 20px;@bottom-center {content:counter(page)}}'
            .'@page Start {counter-increment:page 2} @page Blank {@bottom-center {content:none}} p {width:10px}</style>'
            .'<p style="page:Start">'.str_repeat('X', 4094).'</p><p style="page:Blank">XX</p><p>XXX</p>');
        self::assertCount(4099, $pdf->papers);
        $bytes = $pdf->output();
        self::assertStringContainsString('4093 << /S /D /St 8188 >> 4094 << /P () >>] >>', $bytes);
        self::assertStringContainsString('/Limits [4095 4098] /Nums [4095 << /P () >>'
            .' 4096 << /S /D /St 8191 >> 4098 << /S /D /St 8193 >>] >>', $bytes);
    }

    private function numberedPages(int $count, string $rule): string
    {
        $pdf = Pdf::html('<style>@page {size:96px 40px;margin:0 0 20px;@bottom-center {content:counter(page)}}'
            .$rule.' p {width:10px}</style><p>'.str_repeat('X', $count).'</p>');
        self::assertCount($count, $pdf->papers);

        return $pdf->output();
    }

    private function assertRanges(string $expected, Pdf $pdf): void
    {
        self::assertStringContainsString('/PageLabels << /Nums ['.$expected.'] >>', $pdf->output());
    }

    private function assertMargins(array $expected, Pdf $pdf): void
    {
        preg_match_all('~/Artifact << /Type /Pagination >> BDC\nBT\n[^\n]+ Tm <([0-9a-f]+)> Tj~', $pdf->output(), $matches);
        self::assertSame($expected, array_map('hex2bin', $matches[1]));
    }
}
