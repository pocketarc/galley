<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Containment;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Html\Markup;
use PocketArc\Galley\Layout\Clip;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class InlineSizeContainmentTest extends PaginationTestCase
{
    private const string SHEET = '@page {size:160px 120px;margin:10px}';
    private const string SECTION = 'section {contain:inline-size}';

    public function testAutomaticWidthsMatchTheAvailableSpaceOnEachSheet(): void
    {
        $paper = '@page :right {size:112px 48px;margin:4px 8px} @page :left {size:148px 96px;margin:8px 4px}';
        $css = self::SECTION.'section {background:red;contain-intrinsic-size:8px 70px}';
        $pages = $this->pages('<section>A<br>B<br>C</section>', $css, $paper);
        self::assertCount(2, $pages);
        self::assertEquals(new Rectangle('ff0000', 8, 4, 96, 40), $pages[0][0]);
        self::assertEquals(new Rectangle('ff0000', 4, 8, 140, 20), $pages[1][0]);
        self::assertSame([[['A', 8, 18], ['B', 8, 38]], [['C', 4, 22]]], $this->lines($pages));
    }

    public function testLinesWrapAtTheSpecifiedWidth(): void
    {
        $css = self::SECTION.'section {width:60px;background:red;contain-intrinsic-inline-size:20px}';
        [$page] = $this->pages('<section>Orders Fees</section>', $css, self::SHEET);
        self::assertEquals(new Rectangle('ff0000', 10, 10, 60, 40), $page[0]);
        self::assertSame([['Orders', 10, 24], ['Fees', 10, 44]], $this->lines([$page])[0]);
    }

    public function testChildMarginsCollapseWithInlineSizeContainment(): void
    {
        $css = self::SECTION.'section {margin:5px 0} p {margin:7px 0}';
        $pages = $this->pages('A<section><p>X</p></section>B', $css, self::SHEET);
        self::assertSame([[['A', 10, 24], ['X', 10, 51], ['B', 10, 78]]], $this->lines($pages));
    }

    public function testInlineSizeContainmentDoesNotClipContentsOrIsolateCounters(): void
    {
        $css = self::SECTION.'body {counter-reset:n} p {counter-increment:n} p::before {content:counters(n,".")}';
        $body = '<p>A</p><section><p>B</p></section><p>C</p>';
        $this->assertPdfPages($css, $body, ['1A2B3C']);
        self::assertNull($this->pages($body, $css, self::SHEET)[0][1]->clip);
    }

    public function testPageBreaksPropagateWithInlineSizeContainment(): void
    {
        $css = self::SECTION.'section {border-top:2px solid red} p {break-before:page}';
        $pages = $this->pages('<section><p>A</p></section>', $css, self::SHEET);
        self::assertCount(1, $pages);
        self::assertEquals(new Rectangle('ff0000', 10, 10, 140, 2), $pages[0][0]);
        self::assertSame([[['A', 10, 26]]], $this->lines($pages));
    }

    #[TestWith(['inline-size layout', true, false, false])]
    #[TestWith(['paint inline-size', false, false, true])]
    #[TestWith(['inline-size style', false, true, false])]
    #[TestWith(['style inline-size paint', false, true, true])]
    #[TestWith(['inline-size layout style', true, true, false])]
    #[TestWith(['paint inline-size layout', true, false, true])]
    #[TestWith(['INLINE-SIZE  paint STYLE layout', true, true, true])]
    #[TestWith(['style paint layout inline-size', true, true, true])]
    public function testInlineSizeContainmentCombinesWithOtherTypesInAnyOrder(
        string $value, bool $layout, bool $style, bool $paint,
    ): void {
        $css = 'body {counter-reset:n} p {counter-increment:n} p::before {content:counters(n,".")}'
            .'section {contain:'.$value.';border-top:2px solid red} section p {break-before:page}';
        $body = '<p>A</p><section><p>B</p></section><p>C</p>';
        $this->assertPdfPages($css, $body, ['1A', $style ? '1.1B2C' : '2B3C']);
        $pages = $this->pages($body, $css, self::SHEET);
        self::assertCount($layout ? 2 : 1, $pages[0]);
        $top = $layout ? 10 : 12;
        self::assertEquals($paint ? new Clip(10, $top, 150, $top + 20) : null, $pages[1][$layout ? 0 : 1]->clip);
    }

    public function testABlockCanInheritContainmentFromAnInlineBox(): void
    {
        $css = 'span {contain:inline-size paint} b {display:block;contain:inherit}';
        $page = $this->pages('<span>A<b>B</b>C</span>', $css, self::SHEET)[0];
        self::assertNull($page[0]->clip);
        self::assertEquals(new Clip(10, 30, 150, 50), $page[1]->clip);
        self::assertNull($page[2]->clip);
    }

    public function testChildrenCanInheritInlineSizeContainmentThroughDisclosureContent(): void
    {
        $doc = Markup::parse('<style>details::details-content {contain:inline-size style} p {contain:inherit}</style>'
            .'<details open><summary>A</summary><p>B</p></details>');
        $paper = new Paper();
        $p = $doc->querySelector('p');
        self::assertNotNull($p);
        $style = (new Stylesheet($doc, $paper))->properties($p, $paper);
        self::assertTrue($style['contain']->inlineSize);
        self::assertTrue($style['contain']->style);
        self::assertFalse($style['contain']->layout);
        self::assertFalse($style['contain']->paint);
    }

    #[TestWith(['html'])]
    #[TestWith(['body'])]
    public function testBodyBackgroundIsPaintedInsideTheBodyBoxWithInlineSizeContainment(string $tag): void
    {
        $css = $tag.' {contain:inline-size} body {background:red;width:60px}';
        [$page] = $this->pages('Orders', $css, self::SHEET);
        self::assertEquals(new Rectangle('ff0000', 10, 10, 60, 20), $page[0]);
        self::assertNull($page[1]->clip);
    }

    #[TestWith(['@supports (contain:inline-size) {body {contain:inline-size}}', null])]
    #[TestWith(['html {--v:inline-size} body {contain:var(--v)}', null])]
    #[TestWith(['body {contain:inline-size!important;contain:none}', null])]
    #[TestWith(['body {contain:inline-size;contain:initial}', 'ff0000'])]
    #[TestWith(['body {contain:inline-size;contain:revert}', 'ff0000'])]
    #[TestWith(['@layer a {body {contain:inline-size}} body {contain:revert-layer}', null])]
    #[TestWith(['@media screen {body {contain:inline-size}}', 'ff0000'])]
    public function testBodyBackgroundPaintingDependsOnTheWinningContainmentDeclaration(string $css, ?string $color): void
    {
        $html = '<style>body {background:red}'.$css.'</style>A';
        self::assertSame($color, Flow::read($html, new Paper())->background);
    }

    public function testInlineSizeContainmentAppliesWithAutomaticContentVisibility(): void
    {
        $doc = Markup::parse('<section style="content-visibility:auto;contain:inline-size"><p style="contain:inherit">A</p></section>');
        $paper = new Paper();
        $styles = new Stylesheet($doc, $paper);
        $p = $doc->querySelector('p');
        self::assertNotNull($p);
        $parent = $styles->properties($p->parentElement, $paper)['contain'];
        $child = $styles->properties($p, $paper)['contain'];
        self::assertTrue($parent->inlineSize && $parent->layout && $parent->style && $parent->paint);
        self::assertTrue($child->inlineSize);
        self::assertFalse($child->layout || $child->style || $child->paint);
        self::assertFalse(Containment::content()->inlineSize);
    }

    #[TestWith(['inline-size inline-size'])]
    #[TestWith(['inline-size style INLINE-SIZE'])]
    #[TestWith(['inline-size size'])]
    #[TestWith(['size inline-size'])]
    #[TestWith(['content inline-size'])]
    #[TestWith(['inline-size none'])]
    #[TestWith(['inherit inline-size'])]
    #[TestWith(['inline-size block-size'])]
    #[TestWith(['inline-size layout paint style paint'])]
    public function testInvalidContainmentCombinationsAreRejected(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {section {contain:'.$value.'}}</style><section>A</section>');
    }

    public function testWidthLimitsAndBoxSizingApplyWithInlineSizeContainment(): void
    {
        $css = self::SECTION.'section {background:red;width:80%;max-width:90px;box-sizing:border-box;padding:5px;margin:auto}';
        [$page] = $this->pages('<section>Orders</section>', $css, self::SHEET);
        self::assertEquals(new Rectangle('ff0000', 35, 10, 90, 30), $page[0]);
        self::assertSame([['Orders', 40, 29]], $this->lines([$page])[0]);
    }

    public function testHiddenContentsUseTheirFallbackHeight(): void
    {
        $css = self::SECTION.'section {contain-intrinsic-size:40px 32px;background:red}';
        [$page] = $this->pages('<section hidden=until-found>Fees</section>Total', $css, self::SHEET);
        self::assertEquals(new Rectangle('ff0000', 10, 10, 140, 32), $page[0]);
        self::assertSame([['Total', 10, 56]], $this->lines([$page])[0]);
    }
}
