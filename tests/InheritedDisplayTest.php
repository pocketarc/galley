<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Html\Markup;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class InheritedDisplayTest extends PaginationTestCase
{
    public function testInlineElementsCanInheritBlockDisplay(): void
    {
        $body = '<section><span>Orders</span><span>Fees</span></section>';
        $pages = $this->pages($body, 'section > span {display:inherit}', '');
        self::assertSame([[['Orders', 48, 62], ['Fees', 48, 82]]], $this->lines($pages));
    }

    #[TestWith(['block flow', 'block'])]
    #[TestWith(['inline flow', 'inline'])]
    #[TestWith(['list-item flow block', 'list-item'])]
    #[TestWith(['flow-root block', 'flow-root'])]
    #[TestWith(['list-item block flow-root', 'flow-root list-item'])]
    #[TestWith(['none', 'none'])]
    public function testChildrenInheritTheParentsComputedDisplay(string $display, string $expected): void
    {
        $this->assertDisplay('<span style="display:'.$display.'"><b style="display:inherit">A</b></span>', 'b', $expected);
    }

    public function testInheritedDisplayFollowsTheCascade(): void
    {
        $html = '<style>span {display:inherit!important} section {display:none} section {display:block}</style>'
            .'<section>A<span style="display:inline">B</span>C</section>';
        self::assertSame(Pdf::html('<section>A<span style="display:block">B</span>C</section>')->output(),
            Pdf::html($html)->output());
    }

    public function testHiddenElementsCanInheritAVisibleDisplay(): void
    {
        $body = '<section hidden style="display:block"><p hidden style="display:inherit">A</p></section>';
        $this->assertPdfPages('', $body, ['A']);
    }

    public function testChildrenCanInheritInlineDisplay(): void
    {
        $html = '<span>A<span hidden style="display:inherit">B</span>C</span>';
        self::assertSame(Pdf::html('ABC')->output(), Pdf::html($html)->output());
    }

    #[TestWith(['span {display:inherit}', '<ol><li>A<span>B</span></li><li>C</li></ol>', '1.A2.B3.C'])]
    #[TestWith(['li::before {display:inherit;content:"X"} li::before::marker {content:"Y"}', '<ol><li>A</li></ol>', '1.YXA'])]
    public function testAnInheritedListItemHasItsOwnMarker(string $css, string $body, string $expected): void
    {
        $this->assertPdfPages($css, $body, [$expected]);
    }

    public function testListItemsCanInheritBlockDisplay(): void
    {
        $this->assertPdfPages('li:first-child {display:inherit}', '<ol><li>A</li><li>B</li></ol>', ['A1.B']);
    }

    public function testTheFirstSummaryDefaultsToListItem(): void
    {
        $html = '<style>span {display:inherit}</style><details open><p>A</p>'
            .'<summary><span id="a">B</span></summary><summary><span id="b">C</span></summary></details>';
        $this->assertDisplay($html, '#a', 'list-item');
        $this->assertDisplay($html, '#b', 'block');
        $this->assertDisplay('<style>summary {display:block}</style>'.$html, '#a', 'block');
    }

    public function testTheRootInheritsBlockDisplay(): void
    {
        $this->assertDisplay('<html style="display:inherit"><body>A</body></html>', 'html', 'block');
    }

    public function testElementsInheritDisplayThroughTheDisclosureContentBox(): void
    {
        $html = '<style>details {display:flow-root} span {display:inherit}</style>'
            .'<details open><summary>A</summary>B<span>C</span></details>';
        $this->assertDisplay($html, 'span', 'block');
        $this->assertDisplay('<style>details::details-content {display:inherit}</style>'.$html, 'span', 'flow-root');
        $this->assertPdfPages('details::details-content {display:list-item;list-style:decimal inside}', $html, ['A1.B2.C']);
    }

    #[TestWith(['block'])]
    #[TestWith(['inline'])]
    #[TestWith(['flow-root'])]
    #[TestWith(['flow-root list-item'])]
    public function testGeneratedContentInheritsDisplayFromItsOriginatingElement(string $display): void
    {
        $html = '<style>span {display:'.$display.';list-style:decimal inside}'
            .'span::before {display:inherit;content:"A"} span::after {display:inherit;content:"C"}</style><span>B</span>';
        self::assertSame(Pdf::html(str_replace('inherit', $display, $html))->output(), Pdf::html($html)->output());
    }

    public function testBlockPropertiesApplyToGeneratedContentThatInheritsBlockDisplay(): void
    {
        $css = 'p::before {content:"A";padding-left:6px} p::after {content:"C";padding-left:8px}'
            .'p::before, p::after {display:inherit}';
        $pages = $this->pages('<p>B</p>', $css, '');
        self::assertSame([[['A', 54, 62], ['B', 48, 82], ['C', 56, 102]]], $this->lines($pages));
    }

    public function testDisplayInheritanceWorksWithVariablesAndFeatureQueries(): void
    {
        $css = '@supports (display: inherit) {section {--type:flow-root;display:var(--type)} span {display:INHERIT}}';
        $this->assertDisplay('<style>'.$css.'</style><section><span>A</span></section>', 'span', 'flow-root');
    }

    #[TestWith(['<p>A<br style="display:inherit">B</p>'])]
    #[TestWith(['<wbr style="display:var(--type,inherit)">'])]
    #[TestWith(['<style>head {display:inherit}</style>A'])]
    #[TestWith(['<style>li::marker {display:inherit}</style><ol><li>A</li></ol>'])]
    #[TestWith(['<style>@page {@top-center {display:inherit}}</style>A'])]
    public function testGalleyRejectsUnsupportedInheritedDisplayValues(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }

    public function testBlockPropertiesDoNotApplyToInlineChildren(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('width');
        Pdf::html('<span><b style="display:inherit;width:12px">A</b></span>');
    }

    #[TestWith(['hidden'])]
    #[TestWith(['style="display:none"'])]
    public function testDescendantsStayHiddenWhenAnElementInheritsNone(string $attribute): void
    {
        $html = '<style>@page {size:1px} @page Cover:first {size:120px 60px;margin:10px}</style>'
            .'<div '.$attribute.'><section style="display:inherit;page:Note"><p style="display:block">X</p></section></div>'
            .'<p style="page:Cover">A</p>';
        $this->assertDisplay($html, 'section', 'none');
        self::assertEquals([new Paper(120, 60, 10)], Pdf::html($html)->papers);
        $this->assertPdfPages('', $html, ['A']);
    }

    public function testChildrenCanInheritDisplayFromAParentThatAlsoInheritsDisplay(): void
    {
        $html = '<style>span, b {display:inherit}</style><section style="display:flow-root"><span><b>A</b></span></section>';
        $this->assertDisplay($html, 'b', 'flow-root');
    }

    public function testInactiveRulesDoNotAffectDisplay(): void
    {
        $html = '<style>@media screen {br, span {display:inherit}} @page {display:inherit}</style>A<span>B</span><br>C';
        self::assertSame(Pdf::html('AB<br>C')->output(), Pdf::html($html)->output());
    }

    public function testChildMarginsStayInsideAnInheritedFlowRoot(): void
    {
        $css = 'div {display:flow-root} section {display:inherit;margin-top:8px} p {margin-top:12px}';
        $body = '<div><section><p>A</p></section></div>';
        self::assertSame(82, $this->pages($body, $css, '')[0][0]->baselinePx);
        self::assertSame(74, $this->pages($body, $css.'section {display:block}', '')[0][0]->baselinePx);
    }

    public function testAnInheritedBlockCanStartANewPage(): void
    {
        $css = '@page {size:144px 96px;margin:12px} @page Cover {size:120px 72px}'
            .'span {page:Cover;break-before:page;display:inherit}';
        $html = '<style>'.$css.'</style><p>A</p><span>B</span>';
        self::assertEquals([new Paper(144, 96, 12), new Paper(120, 72, 12)], Pdf::html($html)->papers);
    }

    #[TestWith(['<section><span>A</span></section>', 'span', 'block'])]
    #[TestWith(['<span><br></span>', 'br', 'inline'])]
    #[TestWith(['<span><wbr></span>', 'wbr', 'inline'])]
    #[TestWith(['<title>A</title>', 'title', 'none'])]
    #[TestWith(['<ol><li><span>A</span></li></ol>', 'span', 'list-item'])]
    #[TestWith(['<ol><li hidden><span>A</span></li></ol>', 'span', 'none'])]
    #[TestWith(['<details><summary hidden><span>A</span></summary></details>', 'span', 'none'])]
    #[TestWith(['<div hidden="until-found"><span>A</span></div>', 'span', 'block'])]
    public function testElementsCanInheritDefaultHtmlDisplayValues(string $body, string $tag, string $expected): void
    {
        $this->assertDisplay('<style>'.$tag.' {display:inherit}</style>'.$body, $tag, $expected);
    }

    public function testVariableFallbacksPreserveDisplayInheritance(): void
    {
        $css = 'span, span::after {display:var(--missing, inherit)} span::after {content:"C"}';
        $pages = $this->pages('<section>A<span>B</span></section>', $css, '');
        self::assertSame(['A', 'B', 'C'], array_column($pages[0], 'text'));
    }

    public function testInheritedDisplayCanBeOverridden(): void
    {
        $html = '<style>span, br {display:inherit} br, span {display:inline}</style>A<span>B</span><br>C';
        self::assertSame(Pdf::html('AB<br>C')->output(), Pdf::html($html)->output());
    }

    #[TestWith(['inherit block'])]
    #[TestWith(['inline inherit'])]
    #[TestWith(['list-item inherit'])]
    #[TestWith(['inherit inherit'])]
    #[TestWith(['var(--missing,inherit) flow'])]
    public function testInheritMustBeTheEntireDisplayValue(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<span style="display:'.$value.'">A</span>');
    }

    public function testAnInheritedListItemAffectsNumbering(): void
    {
        $this->assertPdfPages('span {display:inherit}', '<ol reversed><li>A<span>B</span></li><li>C</li></ol>', ['3.A2.B1.C']);
    }

    #[TestWith(['display:revert-layer', 'block'])]
    #[TestWith(['all:revert-layer', 'block'])]
    #[TestWith(['display:var(--type, revert-layer)', 'block'])]
    #[TestWith(['display:inline', 'inline'])]
    public function testInheritedDisplayFollowsCascadeLayerOrder(string $rule, string $expected): void
    {
        $css = '@layer a {span {display:inherit}} @layer b {span {'.$rule.'}}';
        $this->assertDisplay('<style>'.$css.'</style><span>A</span>', 'span', $expected);
    }

    public function testGalleyRejectsBlockPropertiesOnInlineGeneratedContent(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('padding-left');
        Pdf::html('<style>span::before {display:inherit;padding-left:6px;content:"A"}</style><span>B</span>');
    }

    public function testGalleyComputesDisplayBeforeValidatingBlockProperties(): void
    {
        $css = 'b {padding-left:6px} b {display:inherit} span {display:var(--type)}';
        $pages = $this->pages('<span style="--type:block"><b>A</b></span>', $css, '');
        self::assertSame(54, $pages[0][0]->leftPx);
    }

    private function assertDisplay(string $html, string $selector, string $expected): void
    {
        $document = Markup::parse($html);
        $element = $document->querySelector($selector);
        self::assertNotNull($element);
        $paper = new Paper();
        $styles = new Stylesheet($document, $paper);
        self::assertSame($expected, $styles->properties($element, $paper)['display']);
    }
}
