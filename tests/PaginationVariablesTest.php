<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class PaginationVariablesTest extends PaginationTestCase
{
    public function testPaginationVariablesMatchFourExplicitSheets(): void
    {
        $base = __DIR__.'/../proof/fixtures/pagination-variables-';
        $html = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $pdf = Pdf::html($html);
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
        self::assertSame([160, 160, 200, 200], array_column($pdf->papers, 'widthPx'));
        self::assertSame([
            [['Items', 12, 26], ['Apples', 12, 46]],
            [['Subtotal', 12, 26], ['Total', 12, 46]],
            [['Notes', 24, 26]],
            [['Terms', 24, 26]],
        ], $this->lines($this->pages($html, '', '')));
    }

    public function testPageNameVariablesPreserveCaseAndEscapes(): void
    {
        $html = '<style>@page Report\:paid{size:160px 60px}@page report\:paid{size:180px 60px}'
            .':root{--sheet:\52 eport\:paid}p{page:var(--sheet)}p+p{--sheet:report\:paid}</style><p>A</p><p>B</p>';
        self::assertEquals([new Paper(160, 60, 0), new Paper(180, 60, 0)], Pdf::html($html, new Paper(120, 60, 0))->papers);
    }

    #[TestWith(['INITIAL'])]
    #[TestWith(['unset'])]
    #[TestWith(['in\69 tial'])]
    #[TestWith(['var(--missing)'])]
    public function testMissingPageNamesUseTheNearestNamedAncestor(string $value): void
    {
        $html = '<style>@page Notes{size:150px 60px}section{page:var(--sheet,Notes)}p{page:Else;page:'.$value.'}</style>'
            .'<section>A<p>B</p>C</section>';
        self::assertEquals([new Paper(150, 60, 0)], Pdf::html($html, new Paper(120, 60, 0))->papers);
    }

    public function testVarFallsBackToTheParentPageName(): void
    {
        $html = '<style>@page{size:120px 80px;margin:0}@page Notes{size:160px 80px}'
            .'section{--name:Notes;page:var(--name)}p{page:var(--sheet,inherit)}p+p{--sheet:Report}</style>'
            .'<section>A<p>B</p><p>C</p>D</section>';
        self::assertSame([160, 120, 160], array_column(Pdf::html($html)->papers, 'widthPx'));
    }

    public function testBreakAliasesShareCascadeOrderAndImportance(): void
    {
        $body = '<p>A</p><p>B</p><p>C</p>';
        $this->assertPdfPages('p{--b:always;page-break-before:var(--b)!important;break-before:auto}', $body, ['A', 'B', 'C']);
        $this->assertPdfPages('p{break-before:var(--b,page);page-break-before:auto}', $body, ['ABC']);
        $this->assertPdfPages('p{--b:always;page-break-after:var(--b)}p+p{break-after:auto}', $body, ['A', 'BC']);
        $this->assertPdfPages('p{--b:page;break-after:var(--b)}p+p{break-before:var(--b)}', $body, ['A', 'B', 'C']);
    }

    public function testBreakVariablesKeepShortGroupsTogether(): void
    {
        $body = '<p>A<br>B</p><div><p>C</p><p>D</p></div>';
        $sheet = '@page{size:96px 60px;margin:0}body{--keep:avoid}';
        foreach (['div{page-break-inside:var(--keep)}', 'div{break-inside:var(--keep)}',
            'div p+p{break-before:var(--keep)}', 'div p:first-child{page-break-after:var(--keep)}'] as $rule) {
            $this->assertPdfPages($sheet.$rule, $body, ['AB', 'CD']);
            $this->assertPdfPages($sheet.$rule.'div p+p{break-before:var(--force,page)}', $body, ['ABC', 'D']);
        }
    }

    public function testMissingBreakVariablesRestoreAutomaticBreaks(): void
    {
        foreach (['initial', 'unset', 'var(--absent)'] as $value) {
            $this->assertPdfPages("p{page-break-before:always;break-before:{$value};break-after:page;page-break-after:{$value}}",
                '<p>A</p><p>B</p>', ['AB']);
            $this->assertPdfPages('@page{size:96px 60px;margin:0}div{break-inside:avoid;page-break-inside:'.$value.'}',
                '<p>A<br>B</p><div>C<br>D</div>', ['ABC', 'D']);
        }
    }

    public function testGeneratedBlocksCanSelectANamedPage(): void
    {
        $html = '<style>@page Notes{size:150px 60px}p{--s:Notes}p::before{content:"X";display:block;page:var(--s)}</style><p>Y</p>';
        $base = new Paper(120, 60, 0);
        self::assertEquals([new Paper(150, 60, 0), $base], Pdf::html($html, $base)->papers);
    }

    #[TestWith(['p{page:var(--x,foo bar)}'])]
    #[TestWith(['p{page:var(--x,"Notes")}'])]
    #[TestWith(['p{page-break-inside:var(--x,always)}'])]
    #[TestWith(['p{break-inside:var(--x,page)}'])]
    #[TestWith(['p{page-break-before:var(--x,page)}'])]
    #[TestWith(['p{page-break-after:var(--x,avoid-page)}'])]
    #[TestWith(['p{break-after:var(--x,column)}'])]
    #[TestWith(['@page{page:var(--x,Notes)}'])]
    #[TestWith(['@page{@top-left{break-before:var(--x,page)}}'])]
    #[TestWith(['span{page:var(--x,Report)}'])]
    public function testInvalidPageAndBreakValuesFailAfterSubstitution(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p><span>A</span></p>');
    }
}
