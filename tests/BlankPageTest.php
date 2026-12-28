<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Pdf;

final class BlankPageTest extends PaginationTestCase
{
    private const string SIZE = '@page{size:160px 100px;margin:24px 0}';
    private const string BREAKS = 'p+p{break-before:right}section{break-before:left;break-after:left}';
    private const string BODY = '<p>A</p><p>B</p><section>C</section>D';

    public function testBlankPagesKeepTheFooterWhenTheHeaderIsHidden(): void
    {
        $css = self::SIZE.self::BREAKS.'@page{@bottom-center{content:counter(page)}}'
            .'@page:blank{@top-left{content:none}}@page:left{@top-left{content:"L"}}@page:right{@top-left{content:"R"}}';
        $this->assertPdfPages($css, self::BODY, ['AR1', '2', 'BR3', 'CL4', '5', 'DL6']);
    }

    public function testOnlyInsertedPagesMatchBlank(): void
    {
        $rules = self::SIZE.'@page:blank{@top-center{content:"X"}}';
        $this->assertPdfPages($rules, '', ['']);
        $this->assertPdfPages($rules.'div{height:1px;break-before:page;break-after:page}', 'A<div></div>B', ['A', '', 'B']);
        $this->assertPdfPages($rules.'div{height:1px;break-before:right;break-after:page}', 'A<div></div>B', ['A', 'X', '', 'B']);
        $this->assertPdfPages($rules.'p{break-before:page}', 'A<p>B</p>', ['A', 'B']);
    }

    #[TestWith([':blank'])]
    #[TestWith([':BLANK'])]
    #[TestWith([':b\\6c ank'])]
    #[TestWith([':right:blank, :blank:left'])]
    public function testBlankRulesWinOverSideRulesAndRespectImportance(string $selector): void
    {
        $rules = self::SIZE.self::BREAKS.'@page '.$selector.'{@top-center{content:"X"}}'
            .'@page:left:left:left{@top-center{content:"L"}}@page:right{@top-center{content:"R"}}';
        $this->assertPdfPages($rules, self::BODY, ['AR', 'X', 'BR', 'CL', 'X', 'DL']);
        $this->assertPdfPages($rules.'@page:blank:blank{@top-center{content:"Y"}}'
            .'@page:right{@top-center{content:"Z"!important}}', self::BODY, ['AZ', 'Y', 'BZ', 'CL', 'Z', 'DL']);
    }

    public function testBlankPagesHaveSeparateSizesAndStylesOnEachSide(): void
    {
        $rules = self::SIZE.self::BREAKS.'@page:blank{width:130px}@page:blank:left{width:140px;page-orientation:rotate-left}'
            .'@page:right:blank{width:180px;page-orientation:rotate-right}';
        $pdf = Pdf::html('<style>'.$rules.'</style>'.self::BODY);
        self::assertSame([160, 140, 160, 160, 180, 160], array_column($pdf->papers, 'widthPx'));
        self::assertSame(1, substr_count($pdf->output(), '/Rotate 270'));
        self::assertSame(1, substr_count($pdf->output(), '/Rotate 90'));
    }

    public function testBlankCountersAgreeWithPageReferences(): void
    {
        $rules = self::SIZE.'@page{@bottom-center{content:counter(page) "/" counter(pages)}}'
            .'@page:blank{counter-set:page 7}nav::after{content:target-counter("#n",page)}section{break-before:right}';
        $this->assertPdfPages($rules, '<nav>A</nav><section id="n">N</section>', ['A81/3', '7/3', 'N8/3']);
    }

    public function testBlankRulesDoNotAffectTheFirstPrintedPage(): void
    {
        $rules = self::SIZE.'@page:first:blank, :blank:left:right{size:1px;margin:2px}'
            .'@page:first:left{@top-center{content:"L"}}@page:blank{@top-center{content:"X"}}p{break-before:verso}';
        $this->assertPdfPages($rules, '<p>A</p><p>B</p>', ['AL', 'X', 'B']);
    }

    public function testThePrintedPagesMatchTheReference(): void
    {
        $base = __DIR__.'/../proof/fixtures/blank-pages-';
        $test = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($test);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($test)->output());
    }

    public function testBlankPageVariablesUseThePageFont(): void
    {
        $rules = self::SIZE.self::BREAKS.'@page:blank{--width:7em;font-size:20px;size:var(--width) 100px}'
            .'@page:blank:right{--width:9em}';
        $pdf = Pdf::html('<style>'.$rules.'</style>'.self::BODY);
        self::assertSame([160, 140, 160, 160, 180, 160], array_column($pdf->papers, 'widthPx'));
    }

    public function testANamedPageDoesNotSupplyTheBlankPageStyle(): void
    {
        $rules = self::SIZE.'@page:blank{@top-center{content:"X"}}@page N{@top-center{content:"N"}}'
            .'@page N:blank{@top-center{content:"Y"}}p{page:N;break-before:right}';
        $this->assertPdfPages($rules, '<p>A</p><p>B</p>', ['AN', 'X', 'BN']);
    }
}
