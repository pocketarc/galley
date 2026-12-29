<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class HiddenAttributeTest extends TestCase
{
    #[TestWith(['a'])]
    #[TestWith(['b'])]
    #[TestWith(['e'])]
    #[TestWith(['f'])]
    #[TestWith(['g'])]
    #[TestWith(['-ref'])]
    public function testUpstreamDocumentsPrintExactlyOneVisibleParagraph(string $suffix): void
    {
        $path = __DIR__.'/../proof/wpt/html/editing/the-hidden-attribute/hidden-1'.$suffix.'.html';
        $html = file_get_contents($path);
        self::assertIsString($html);
        $pdf = Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman);
        self::assertCount(1, $pdf->papers);
        $output = $pdf->output();
        self::assertSame(1, substr_count($output, '/S /P '));
        preg_match_all('/<([a-f0-9]*)> Tj/', $output, $text);
        self::assertSame(['This line should be visible.'], array_map('hex2bin', $text[1]));
    }

    public function testHiddenElementsLeaveNoTextSpaceOrBreaks(): void
    {
        $html = 'One co<span HIDDEN="">&eacute;</span><br hidden=false>f'
            .'<div hidden=" until-found"><p style="display:block">Draft</p></div>'
            .'<p hidden="HIDDEN" style="break-before:page">Internal</p>fee';

        self::assertSame(Pdf::html('One coffee')->output(), Pdf::html($html)->output());
    }

    public function testHiddenSiblingsKeepTheirPositionAcrossPageBreaks(): void
    {
        $html = '<style>p[hidden] + p:nth-child(3) {break-before:page; color:green}'
            .'@media screen { [hidden] {display:block} }</style>'
            .'<p>Order 17</p><p hidden>Internal</p><p>Total 42</p>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['Order 17'], array_column($pages[0], 'text'));
        self::assertSame(['Total 42'], array_column($pages[1], 'text'));
        self::assertSame(['008000'], array_column($pages[1], 'color'));
    }

    public function testPrintRulesAndInlineStylesOverrideOnlyTheElementsTheyMatch(): void
    {
        $html = '<style>@media print { .receipt {display:block} br {display:inline} }'
            .'.private {display:none !important}</style>'
            .'<p hidden class=receipt>Order<br hidden>17<span hidden style="display:inline"> paid</span></p>'
            .'<div hidden><p class=receipt>Internal</p></div>'
            .'<p hidden class=private style="display:block">Draft</p>';
        self::assertSame(Pdf::html('<p>Order<br>17 paid</p>')->output(), Pdf::html($html)->output());
    }

    public function testOnlyVisibleContentAffectsPaginationAndTheFirstSheet(): void
    {
        $html = '<style>@page :first {size:120px 80px; margin:10px} @page Draft {size:1px}'
            .'div {page:Draft; break-after:avoid; min-height:100px}</style>'
            .'<div hidden><p>Draft</p></div><p>Receipt</p>';
        $flow = Flow::read($html, new Paper());
        self::assertFalse($flow->needsSectionPlan());
        self::assertNull($flow->withoutAvoidance());
        self::assertEquals([new Paper(120, 80, 10)], Pdf::html($html)->papers);
    }

    #[TestWith(['<html hidden lang=en>', '<body>'])]
    #[TestWith(['<html lang=en>', '<body hidden>'])]
    public function testHiddenDocumentsKeepTheirMetadataAndRunningLabels(string $root, string $body): void
    {
        $head = '<head hidden><title hidden>Receipt</title>'
            .'<style hidden>@page { @top-center { content:"Page " counter(page) } }</style></head>';
        $html = $root.$head.$body.'<p style="display:block">Internal</p>';
        $pdf = Pdf::html($html);
        self::assertCount(1, $pdf->papers);
        $output = $pdf->output();
        self::assertStringContainsString('/Title <'.bin2hex('Receipt').'>', $output);
        self::assertStringContainsString('/Lang (en)', $output);
        self::assertStringContainsString('<'.bin2hex('Page 1').'> Tj', $output);
        self::assertStringNotContainsString('<'.bin2hex('Internal').'> Tj', $output);
    }

    #[TestWith(['<p hidden=until-found>Note</p>'])]
    #[TestWith(['<div hidden><span hidden="UNTIL-FOUND">Note</span></div>'])]
    #[TestWith(['<p hidden="until&#45;found" style="display:block">Note</p>'])]
    #[TestWith(['<p>Text</p><head hidden="until-found">'])]
    #[TestWith(["<p>Text</p><head HIDDEN = 'UnTiL&#x2D;FoUnD'>"])]
    #[TestWith(['<p>Text</p><head hidden=until&#45found>'])]
    #[TestWith(['<p hidden="unt&#x69l-fo&#117nd">Note</p>'])]
    public function testUnsupportedHiddenUntilFoundIsRejected(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported HTML attribute value: hidden="until-found".');
        Pdf::html($html);
    }

    #[TestWith(['until&amp;#45;found'])]
    #[TestWith(['until&#x2Dfound'])]
    #[TestWith(['until-found&#32;'])]
    #[TestWith(["'until-found'"])]
    public function testOtherHiddenValuesStillUseTheHiddenDefault(string $value): void
    {
        $html = '<p hidden="'.$value.'">Internal</p><p>Text</p>';
        self::assertSame(Pdf::html('<p>Text</p>')->output(), Pdf::html($html)->output());
    }

    #[TestWith(['<p hidden style="display:grid">Note</p>'])]
    #[TestWith(['<div hidden><img></div>'])]
    #[TestWith(['<span hidden style="display:inline">&eacute;</span>'])]
    public function testHiddenContentStillGoesThroughValidation(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }
}
