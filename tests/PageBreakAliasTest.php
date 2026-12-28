<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class PageBreakAliasTest extends PaginationTestCase
{
    public function testForcedBreaksAtTheSameBoundaryProduceOneNewSheet(): void
    {
        $body = '<p>A</p><p id="next">B</p><p>C</p>';
        foreach (['page-break-%s: always', 'break-%s: always', 'break-%s: all'] as $declaration) {
            $before = sprintf($declaration, 'before');
            $after = sprintf($declaration, 'after');
            $this->assertPdfPages('#next { '.$before.' }', $body, ['A', 'BC']);
            $this->assertPdfPages('#next { '.$after.' }', $body, ['AB', 'C']);
            $this->assertPdfPages('p { '.$before.'; '.$after.' }', $body, ['A', 'B', 'C']);
        }
    }

    public function testLegacyAndModernPropertiesShareCascadeOrderAndImportance(): void
    {
        $body = '<p>A</p><p id="next">B</p><p>C</p>';
        $this->assertPdfPages('#next { page-break-before: always; break-before: auto; '
            .'break-after: page; page-break-after: auto }', $body, ['ABC']);
        $this->assertPdfPages('#next { break-before: auto; PAGE-BREAK-BEFORE: ALWAYS; '
            .'page-break-after: auto; break-after: page }', $body, ['A', 'B', 'C']);
        $this->assertPdfPages('#next { page-break-before: always; break-after: page }'
            .'p { break-before: auto; page-break-after: auto }', $body, ['A', 'B', 'C']);
        $this->assertPdfPages('p { page-break-before: always !important }',
            '<p>A</p><p style="break-before: auto">B</p>', ['A', 'B']);
        $this->assertPdfPages('#next { break-after: auto !important }',
            '<p id="next" style="page-break-after: always">A</p><p>B</p>', ['AB']);
    }

    public function testLegacyAvoidanceCanMoveAGroupOrYieldToAForcedBreak(): void
    {
        $rules = '@page { size: 96px 60px; margin: 0 }';
        $body = '<p>A<br>B</p><div><p id="c">C</p><p id="d">D</p></div>';
        foreach (['#c { page-break-after: avoid }', '#d { page-break-before: avoid }',
            'div { page-break-inside: avoid }'] as $css) {
            $this->assertPdfPages($rules.$css, $body, ['AB', 'CD']);
            $this->assertPdfPages($rules.$css.'#d { break-before: page }', $body, ['ABC', 'D']);
        }
        $this->assertPdfPages($rules.'div { page-break-inside: avoid; break-inside: auto }', $body, ['ABC', 'D']);
        $this->assertPdfPages($rules.'div { break-inside: avoid-page; page-break-inside: auto }', $body, ['ABC', 'D']);
    }

    public function testTheUpstreamSquareKeepsItsSizeAfterALegacyPageBreak(): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-page/page-size-009-print';
        $test = file_get_contents($path.'.html');
        $reference = file_get_contents($path.'-ref.html');
        self::assertIsString($test);
        self::assertIsString($reference);
        $legacy = str_replace('break-before:page', 'page-break-before:always', $reference, $count);
        self::assertSame(1, $count);

        $render = static fn (string $html): Pdf => Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman);
        $control = $render($reference);
        self::assertSame($control->output(), $render($legacy)->output());

        foreach ([$render($test), $control] as $pdf) {
            self::assertEquals([new Paper(200, 200, 0), new Paper(300, 400, 0)], $pdf->papers);
            preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $streams);
            self::assertCount(2, $streams[1]);
            preg_match_all('/<([0-9a-f]*)> Tj/i', $streams[1][0], $lines);
            self::assertSame('There should be a 200x200 square on the next page.', hex2bin(implode('', $lines[1])));
            self::assertStringNotContainsString(' re f', $streams[1][0]);
            self::assertStringContainsString("0.000000 0.501961 0.000000 rg\n0.00 150.00 150.00 150.00 re f", $streams[1][1]);
            self::assertStringNotContainsString(' Tj', $streams[1][1]);
        }
    }

    #[TestWith(['break-before:page', 'page-break-before:inherit', ['A', 'B', 'C', 'D']])]
    #[TestWith(['page-break-before:always', 'break-before:INHERIT', ['A', 'B', 'C', 'D']])]
    #[TestWith(['break-before:recto', 'page-break-before:var(--side, inherit)', ['A', '', 'B', '', 'C', '', 'D']])]
    #[TestWith(['page-break-before:left', 'break-before:\69 nherit', ['A', 'B', '', 'C', '', 'D']])]
    public function testChildBlocksInheritBreaksWithModernAndLegacyPropertyNames(
        string $parent, string $child, array $pages,
    ): void {
        $body = 'A<section>B<article>C</article><article>D</article></section>';
        $this->assertPdfPages('section{'.$parent.'}article{'.$child.'}', $body, $pages);
    }

    #[TestWith(['div{break-after:page}p{page-break-after:inherit}', ['A', 'B', 'C', 'D']])]
    #[TestWith(['div{page-break-after:always}p{break-after:inherit;page-break-after:unset}', ['ABC', 'D']])]
    #[TestWith(['div{break-after:page}p{break-after:inherit!important;page-break-after:auto}', ['A', 'B', 'C', 'D']])]
    #[TestWith(['@layer a{div{break-after:page}p{break-after:inherit}}p{break-after:revert-layer}', ['A', 'B', 'C', 'D']])]
    #[TestWith(['div{break-after:page}p{break-after:inherit;break-after:var(--missing)}', ['ABC', 'D']])]
    public function testInheritedBreaksUseTheWinningDeclaration(string $css, array $pages): void
    {
        $this->assertPdfPages($css, '<div><p>A</p><p>B</p>C</div>D', $pages);
    }

    public function testFirstSheetSelectionUsesTheInheritedPageSide(): void
    {
        $css = '@page{size:100px 60px;margin:0}@page:first:left{width:140px}@page:right{width:80px}'
            .'div{break-before:left}section{break-after:right}';
        $body = '<div><section></section><p>A</p></div>';
        self::assertSame([80], array_column(Pdf::html('<style>'.$css.'</style>'.$body)->papers, 'widthPx'));
        $html = '<style>'.$css.'p{page-break-before:inherit}</style>'.$body;
        self::assertSame([140], array_column(Pdf::html($html)->papers, 'widthPx'));
    }

    public function testGeneratedBlocksInheritPageBreaks(): void
    {
        $css = 'p{break-after:page}p::before{display:block;content:"A";page-break-after:inherit}';
        $this->assertPdfPages($css, '<p>B</p>C', ['A', 'B', 'C']);
        $css = 'p{page-break-before:always}p::after{display:block;content:"C";break-before:inherit}';
        $this->assertPdfPages($css, 'A<p>B</p>', ['A', 'B', 'C']);
    }

    public function testDisclosureChildrenInheritBreaksFromTheContentBox(): void
    {
        $css = 'details::details-content{break-before:page}summary{list-style:none}p{break-before:inherit}';
        $body = '<details open><summary>A</summary><p>B</p><p>C</p></details>';
        $this->assertPdfPages($css, $body, ['A', 'B', 'C']);
    }

    #[TestWith(['break-inside:avoid-page', 'page-break-inside:inherit'])]
    #[TestWith(['page-break-inside:avoid', 'break-inside:inherit'])]
    public function testChildLinesStayTogetherWithInheritedBreakAvoidance(string $outer, string $inner): void
    {
        $css = '@page{size:100px 60px;margin:0}div{'.$outer.'}';
        $body = '<div>A<p>B<br>B<br>B</p>C</div>';
        $this->assertPdfPages($css, $body, ['ABB', 'BC']);
        $this->assertPdfPages($css.'p{'.$inner.'}', $body, ['A', 'BBB', 'C']);
        $this->assertPdfPages($css.'p{'.$inner.';break-inside:initial}', $body, ['ABB', 'BC']);
        $forcedBody = '<div>A<p>B<b>C</b></p>D</div>';
        $this->assertPdfPages($css.'p{'.$inner.'}b{display:block;break-before:page}', $forcedBody, ['AB', 'CD']);
    }

    public function testNestedBlocksInheritTheParentBreakValue(): void
    {
        $css = 'section{break-before:right}article,div,p{break-before:inherit}';
        $body = 'A<section><article>B</article><article><div>C<p>D</p></div></article></section>';
        $this->assertPdfPages($css, $body, ['A', '', 'B', '', 'C', '', 'D']);
    }

    public function testInheritedBreakOnTheRootDefaultsToAuto(): void
    {
        $css = 'html,body,p{break-before:inherit;page-break-after:inherit}';
        $this->assertPdfPages($css, '<p>A</p><p>B</p>', ['AB']);
    }

    public function testFeatureQueriesSupportInheritForPageBreakProperties(): void
    {
        $css = '@supports (page-break-inside:inherit) and (break-before:inherit){div{break-before:page}p{break-before:inherit}}';
        $this->assertPdfPages($css, '<div>A<p>B</p></div>', ['A', 'B']);
    }

    #[DataProvider('invalidBreaks')]
    public function testUnsupportedBreaksFailEvenInInactiveRules(string $declaration): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen { p { '.$declaration.' } }</style><p>A</p>');
    }

    public static function invalidBreaks(): iterable
    {
        foreach (['page', 'all', 'avoid-page', 'recto', 'verso', 'column'] as $value) {
            yield ['page-break-before: '.$value];
            yield ['page-break-after: '.$value];
        }
        foreach (['page', 'always', 'all', 'avoid-page'] as $value) {
            yield ['page-break-inside: '.$value];
        }
        foreach (['left', 'right', 'recto', 'verso'] as $value) {
            yield ['break-inside: '.$value];
            yield ['page-break-inside: '.$value];
        }
        yield ['break-inside: always'];
        yield ['break-inside: all'];
        yield ['page-break-between: avoid'];
        yield ['page-break-before: always page'];
    }
}
