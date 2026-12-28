<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class NamedPageTest extends TestCase
{
    #[TestWith(['\30', '\000030'])]
    #[TestWith(['\31 23', '\00003123'])]
    #[TestWith(['report\:paid', 'report\3a paid'])]
    #[TestWith(['\7ae0', '章'])]
    #[TestWith(['a\,b', 'a\2c b'])]
    #[TestWith(['a\ b', 'a\20 b'])]
    #[TestWith(['a\;b', 'a\3b b'])]
    #[TestWith(['a\{b\}', 'a\7b b\7d'])]
    public function testEscapedPageNamesSelectTheSameSheets(string $selector, string $value): void
    {
        $format = '<style>@page {size:180px 100px; margin:0} @page %1$s {size:120px 100px}'
            .'@page %1$s:left {size:140px 100px} @supports (page:%2$s) {section {page:%2$s}}'
            .'</style><p>A</p><section><p style="page:\41 uto">B</p><p style="page:%1$s">C</p></section><p>D</p>';
        $pdf = Pdf::html(sprintf($format, $selector, $value));
        $base = new Paper(180, 100, 0);
        self::assertEquals([$base, new Paper(140, 100, 0), $base], $pdf->papers);
        self::assertSame(Pdf::html(sprintf($format, 'Report', 'Report'))->output(), $pdf->output());
    }

    #[TestWith(['p{page:Notes;page:inherit}', [160]])]
    #[TestWith(['p{page:inherit;page:Notes}', [160, 200, 160]])]
    #[TestWith(['p{page:inherit!important;page:Notes}', [160]])]
    #[TestWith(['@layer a{p{page:inherit}}p{page:Notes;page:revert-layer}', [160]])]
    #[TestWith(['p{page:Notes}@supports (page:inherit){p{page:inherit}}', [160]])]
    public function testInheritedPageNameComesFromTheWinningDeclaration(string $rules, array $widths): void
    {
        $html = '<style>@page{margin:0}@page Report{size:160px 80px}@page Notes{size:200px 80px}'
            .'section{page:Report}'.$rules.'</style><section>A<p>B</p>C</section>';
        self::assertSame($widths, array_column(Pdf::html($html)->papers, 'widthPx'));
    }

    #[TestWith(['Report'])]
    #[TestWith(['Été'])]
    #[TestWith(['章'])]
    #[TestWith(['Report\:Notes'])]
    public function testFirstAndSubsequentSheetsUseTheInheritedPageName(string $name): void
    {
        $format = '<style>@page{size:120px 60px;margin:0}@page %1$s:first{size:160px 60px}'
            .'@page %1$s:left{size:200px 60px}section{page:%1$s}article,p{page:Notes;page:%2$s}'
            .'p+p{break-before:page}</style><section><article><p>A</p><p>B</p></article></section>C';
        $pdf = Pdf::html(sprintf($format, $name, 'inherit'));
        self::assertSame([160, 200, 120], array_column($pdf->papers, 'widthPx'));
        self::assertSame(Pdf::html(sprintf($format, $name, $name))->output(), $pdf->output());
    }

    public function testGeneratedBlocksInheritThePageNameFromTheirOriginatingElement(): void
    {
        $html = '<style>@page{size:120px 80px;margin:0}@page Notes{size:160px 80px}p{page:Notes}'
            .'p::before,p::after{display:block;content:"X";page:Cover;page:inherit}</style><p>Y</p>A';
        $pdf = Pdf::html($html);
        self::assertSame([160, 120], array_column($pdf->papers, 'widthPx'));
        self::assertSame(Pdf::html(str_replace('page:inherit', 'page:Notes', $html))->output(), $pdf->output());
    }

    public function testDisclosureChildrenInheritThePageNameFromTheContentBox(): void
    {
        $html = '<style>@page{size:120px 80px;margin:0}@page Notes{size:160px 80px}'
            .'details::details-content{page:Notes}p{page:Cover;page:inherit}summary{list-style:none}</style>'
            .'<details open><summary>A</summary><p>B</p></details>C';
        self::assertSame([120, 160, 120], array_column(Pdf::html($html)->papers, 'widthPx'));
    }

    public function testLandscapeSectionReturnsToTheSurroundingPaper(): void
    {
        $html = '<style>@page { size:portrait; margin:8px } @page appendix { size:landscape; margin:4px 12px }'
            .'.appendix { page:appendix } body { background:cyan }</style>'
            .'A<div class="appendix">B<p style="page:auto">C</p></div>D';
        $original = new Paper(100, 160, 0);
        $pdf = Pdf::html($html, $original);
        $portrait = new Paper(100, 160, 8);
        $landscape = new Paper(160, 100, 0, 4, 12, 4, 12);
        self::assertEquals([$portrait, $landscape, $portrait], $pdf->papers);
        self::assertSame($pdf->paper, $pdf->papers[0]);
        self::assertSame(1, substr_count($pdf->output(), '/MediaBox [0 0 75.00 120.00]'));
        self::assertSame(1, substr_count($pdf->output(), '/MediaBox [0 0 120.00 75.00]'));
        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $streams);
        self::assertCount(3, $streams[1]);
        [$first, $second, $third] = $streams[1];
        self::assertStringContainsString('6.00 103.50 Tm <41>', $first);
        self::assertStringContainsString('9.00 3.00 102.00 69.00 re f', $second);
        self::assertStringContainsString('9.00 61.50 Tm <42>', $second);
        self::assertStringContainsString('9.00 46.50 Tm <43>', $second);
        self::assertStringContainsString('6.00 103.50 Tm <44>', $third);
    }

    public function testOnlyTheFirstPrintedSheetMatchesNamedFirstRules(): void
    {
        $html = '<style>@page { size:60px 40px; margin:0 } @page Report { size:96px 20px }'
            .'@page Report:first { size:48px 20px } @page Notes:first { size:1px }'
            .':root { page:Report }</style><p>1234567890123456</p>'
            .'<div style="page:Notes">N</div><p>123456</p>';
        $report = new Paper(96, 20, 0);
        $pdf = Pdf::html($html);
        self::assertEquals([new Paper(48, 20, 0), $report, $report, new Paper(60, 40, 0), $report], $pdf->papers);
        self::assertSame([['12345'], ['6789012345'], ['6'], ['N'], ['123456']], $this->lines($html));
        self::assertSame(3, substr_count($pdf->output(), '/S /P '));
        self::assertSame(5, substr_count($pdf->output(), '/Type /MCR '));
    }

    public function testFirstNestedNameSetsTheViewportAndUnusedContinuationRulesStayLazy(): void
    {
        $html = '<style>@page { size:1px } @page Cover:first { size:120px 60px; margin:10px }'
            .'@page Body { size:210px 80px; margin:0 }</style>'
            .'<div style="page:Body"><div style="page:Unused"></div><span>&#12;</span>'
            .'<p style="page:Cover">A</p><div style="width:100vw;height:100vh;background:green">B</div></div>';
        $pdf = Pdf::html($html);
        self::assertEquals([new Paper(120, 60, 10), new Paper(210, 80, 0)], $pdf->papers);
        self::assertStringContainsString('0.00 30.00 75.00 30.00 re f', $pdf->output());
    }

    public function testForcedBreakUsesTheContinuationOrTheNewNamedPaper(): void
    {
        $style = '<style>@page { margin:0 } @page Cover:first { size:48px 20px }'
            .'@page Cover { size:96px 40px } @page Report { size:144px 40px }</style>';
        $first = $style.'<body style="page:Cover">A';
        $same = $first.'<p style="break-before:page">123456789012</p>';
        $changed = $first.'<p style="break-before:page;page:Report">123456789012</p>';

        self::assertSame([['A'], ['1234567890', '12']], $this->lines($same));
        self::assertSame([['A'], ['123456789012']], $this->lines($changed));
        self::assertSame(96, Pdf::html($same)->papers[1]->widthPx);
        self::assertSame(144, Pdf::html($changed)->papers[1]->widthPx);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testEmptyChildrenUseLittleMemoryWhileWaitingForTheNextRow(): void
    {
        Pdf::html('A');
        $style = '<style>@page { size:48px 60px; margin:0 } @page Wide { size:200px 60px }'
            .'.empty { width:80px }</style>';
        foreach (['', 'break-before:page'] as $break) {
            $html = $style.'A<div style="width:50%;'.$break.'">'
                .str_repeat('<div class="empty"></div><div style="width:50%"></div>', 5000)
                .'<p style="page:Wide">B</p></div>';
            $flow = Flow::read($html, new Paper());
            memory_reset_peak_usage();
            $before = memory_get_usage();
            $pages = iterator_to_array(TextLayout::pages($flow));
            $allocated = memory_get_peak_usage() - $before;

            self::assertLessThan(1024 * 1024, $allocated);
            self::assertSame([['A'], ['B']], array_map(static fn (array $page) => array_column($page, 'text'), $pages));
        }
    }

    public function testEmptyChildrenWithDifferentConstraintsMustEachFitTheDestination(): void
    {
        $html = '<style>@page { size:200px 60px; margin:0 } @page Narrow { size:96px 60px }</style>'
            .'A<div style="width:50%"><div style="width:40px"></div>'
            .'<div style="width:40px;padding-right:9px"></div><div style="width:40px"></div>'
            .'<p style="page:Narrow">B</p></div>';
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }

    public function testDistinctPercentagesKeepTheirFractionalDigits(): void
    {
        $html = '<style>@page { size:200px 60px; margin:0 }</style>A<div>'
            .'<div style="width:50.5%"></div><div style="width:50.05%"></div>B</div>';
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }

    public function testEqualWidthsInsideDifferentParentsAreCheckedSeparately(): void
    {
        $html = '<style>@page { size:200px 60px; margin:0 }</style>A<div>'
            .'<div><div style="width:80px"></div></div>'
            .'<div style="width:50px"><div style="width:80px"></div></div>B</div>';
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }

    public function testNamedFragmentsRemeasureTheEnclosingBorderAndBackground(): void
    {
        $html = '<style>@page { size:100px 44px; margin:0 } @page Chart { size:216px 80px; margin:10px }</style>'
            .'<div style="border:2px solid red;background:yellow">A'
            .'<div style="page:Chart;width:50%;background:green">12345678901</div>B</div>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([['A'], ['1234567890', '1'], ['B']], $this->lines($html));
        self::assertContainsEquals(new Rectangle('ff0000', 0, 0, 100, 2), $pages[0]);
        self::assertContainsEquals(new Rectangle('ffff00', 2, 2, 96, 20), $pages[0]);
        self::assertContainsEquals(new Rectangle('ff0000', 204, 10, 2, 40), $pages[1]);
        self::assertContainsEquals(new Rectangle('ffff00', 12, 10, 192, 40), $pages[1]);
        self::assertContainsEquals(new Rectangle('008000', 12, 10, 96, 40), $pages[1]);
        self::assertContainsEquals(new Rectangle('ffff00', 2, 0, 96, 20), $pages[2]);
        self::assertContainsEquals(new Rectangle('ff0000', 0, 20, 100, 2), $pages[2]);
    }

    public function testReservedEmptyBlocksCanSelectAndFillNamedSheets(): void
    {
        $html = '<style>@page { size:48px 20px; margin:0 } @page Wide { size:192px 60px }</style>'
            .'<div style="page:Wide;min-height:60px"><div style="width:160px"></div></div>'
            .'<div style="page:Wide">A</div>B<div style="page:Wide"></div>';
        $wide = new Paper(192, 60, 0);
        self::assertEquals([$wide, $wide, new Paper(48, 20, 0)], Pdf::html($html)->papers);
        self::assertSame([[], ['A'], ['B']], $this->lines($html));
    }

    public function testNameChangesBeatAvoidanceAndDoNotRequireMatchingRules(): void
    {
        $html = '<body style="page:Outer;break-inside:avoid"><p style="break-after:avoid">A</p>'
            .'<div style="page:outer;break-before:avoid">B</div><div style="page:Outer">C</div>D';
        self::assertSame([['A'], ['B'], ['C', 'D']], $this->lines($html));
    }

    public function testEmptyDocumentTakesTheBodyPageName(): void
    {
        $html = '<style>@page Main { size:240px 160px; margin:0 } body { page:Main }</style>';
        self::assertEquals([new Paper(240, 160, 0)], Pdf::html($html)->papers);
    }

    public function testTrailingEmptyChildCannotMoveOutsideItsParentAfterAForcedBreak(): void
    {
        $html = '<style>@page { size:100px 60px; margin:0 } @page Small { size:48px 60px }</style>'
            .'<div style="width:96px;height:20px">A<div style="width:10px;break-before:page"></div></div>'
            .'<p style="page:Small">B</p>';
        self::assertSame([['A'], ['B']], $this->lines($html));
    }

    public function testTrailingEmptyChildCannotUseTheNextSectionsExtraWidth(): void
    {
        $html = '<style>@page { size:100px 60px; margin:0 } @page Wide { size:200px 60px }</style>'
            .'<div style="width:50%">A<div style="width:80px;break-before:page"></div></div>'
            .'<p style="page:Wide">B</p>';
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }

    public function testRedundantFirstRulePreservesBreakAvoidance(): void
    {
        $css = '<style>@page A { margin:0; size:100px 60px }';
        $body = '</style><body style="page:A">A<div style="break-inside:avoid">'
            .'B<br>C<br>D<p style="break-before:avoid">E</p></div>';
        $expected = $this->lines($css.$body);
        self::assertSame([['A'], ['B', 'C'], ['D', 'E']], $expected);
        self::assertSame($expected, $this->lines($css.'@page A:first { margin:0 }'.$body));
    }

    #[DataProvider('invalidLayouts')]
    public function testInvalidNamedLayoutsAreRejected(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }

    public static function invalidLayouts(): iterable
    {
        yield ['<div style="height:80px">A<div style="page:New">B</div></div>'];
        yield ['<style>@page Small { size:20px 19px; margin:0 }</style>A<p style="page:Small">B</p>'];
        yield ['<style>@page Small { size:48px; margin:0 }</style>A<div style="page:Small"><p style="width:96px"></p>B</div>'];
        yield ['<style>@page Small { size:48px; margin:0 }</style>A<div style="page:Small;height:60px"></div>'];
        yield ['<style>@page Small { size:48px; margin:0 }</style><div style="width:96px">A<p style="page:Small">B</p></div>'];
    }

    private function lines(string $html): array
    {
        $pages = TextLayout::pages(Flow::read($html, new Paper()));

        return array_map(static fn (array $page) => array_column($page, 'text'), iterator_to_array($pages));
    }
}
