<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Layout\Clip;
use PocketArc\Galley\Pdf;

final class PaintContainmentTest extends PaginationTestCase
{
    private const string SHEET = '@page {size:160px 120px;margin:10px}';

    public function testPaintContainmentMatchesAClippedFlowRoot(): void
    {
        $path = __DIR__.'/../proof/fixtures/paint-containment-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $page = $this->pages($html, '', '')[0];
        self::assertSame([[['Orders', 10, 24], ['Fees', 10, 54], ['X', 10, 88], ['Total', 10, 116]]],
            $this->lines([$page]));
        self::assertEquals(new Clip(10, 34, 190, 66), $page[2]->clip);
        self::assertEquals(new Clip(8, 72, 192, 96), $page[4]->clip);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['', [12, 12, 148, 40]])]
    #[TestWith(['overflow:visible', [12, 12, 148, 40]])]
    #[TestWith(['overflow-clip-margin:2px', [10, 10, 150, 42]])]
    #[TestWith(['overflow-clip-margin:content-box', [16, 16, 144, 36]])]
    #[TestWith(['overflow-clip-margin:border-box 2px', [8, 8, 152, 44]])]
    #[TestWith(['overflow-clip-margin:4px;overflow-y:scroll', [12, 12, 148, 40]])]
    public function testPaintUsesTheOverflowClipEdge(string $rules, array $edges): void
    {
        $css = 'div{contain:paint;padding:4px;border:2px solid;'.$rules.'}';
        $pages = $this->pages('<div>A</div>', $css, self::SHEET);
        self::assertEquals(new Clip(...$edges), $pages[0][4]->clip);
    }

    public function testChildMarginsStayInsideTheBlock(): void
    {
        $body = 'A<div><p>X</p></div>B';
        $css = 'div{margin:5px 0}p{margin:7px 0}';
        $pages = $this->pages($body, $css.'div{contain:paint}', self::SHEET);
        self::assertSame([[['A', 10, 24], ['X', 10, 56], ['B', 10, 88]]], $this->lines($pages));
        self::assertEquals(new Clip(10, 35, 150, 69), $pages[0][1]->clip);
        self::assertSame([[['A', 10, 24], ['X', 10, 51], ['B', 10, 78]]],
            $this->lines($this->pages($body, $css.'div{overflow:clip}', self::SHEET)));
    }

    public function testInlineBoxesPassOnContainmentWithoutClipping(): void
    {
        $css = 'span{contain:paint}b{display:block;contain:inherit}';
        $page = $this->pages('<p><span>A<b>X</b>B</span></p>', $css, self::SHEET)[0];
        self::assertNull($page[0]->clip);
        self::assertEquals(new Clip(10, 30, 150, 50), $page[1]->clip);
        self::assertNull($page[2]->clip);
    }

    public function testClippingFollowsTheBlockAcrossPageBreaks(): void
    {
        $css = '@page{size:120px 66px;margin:10px}@page :left{margin-left:14px;margin-right:6px}';
        $pages = $this->pages('<div>A<br>B<br>X<br>Y</div>', 'div{contain:paint;border:2px solid}', $css);
        self::assertCount(2, $pages);
        foreach ([3, 4] as $i) {
            self::assertEquals(new Clip(12, 12, 108, 52), $pages[0][$i]->clip);
            self::assertEquals(new Clip(16, 10, 112, 50), $pages[1][$i]->clip);
        }
    }

    #[TestWith(['paint style', '1A1.1X2B'])]
    #[TestWith(['STYLE   PAINT', '1A1.1X2B'])]
    #[TestWith(['paint', '1A2X3B'])]
    public function testPaintAndStyleCanShareABlock(string $value, string $expected): void
    {
        $css = 'body{counter-reset:n}p{counter-increment:n}p::before{content:counters(n,".")}'
            .'aside{contain:'.$value.'}';
        $body = '<p>A</p><aside><p>X</p></aside><p>B</p>';
        $this->assertPdfPages($css, $body, [$expected]);
        $page = $this->pages($body, $css, self::SHEET)[0];
        self::assertEquals(new Clip(10, 30, 150, 50), $page[1]->clip);
    }

    #[TestWith(['p{--c:paint;contain:var(--c)}', true])]
    #[TestWith(['p{contain:paint!important;contain:style}', true])]
    #[TestWith(['p{contain:paint;contain:revert}', false])]
    #[TestWith(['p{contain:paint;contain:initial}', false])]
    #[TestWith(['p{contain:paint;contain:none}', false])]
    #[TestWith(['@supports (contain:paint style){p{contain:paint}}', true])]
    #[TestWith(['@layer a{p{contain:paint}}@layer b{p{contain:none;contain:revert-layer}}', true])]
    #[TestWith(['@media screen{p{contain:paint}}', false])]
    #[TestWith(['html{contain:paint}', true])]
    #[TestWith(['body{contain:paint}', true])]
    public function testTheCascadeSelectsTheContainmentTypes(string $css, bool $clips): void
    {
        $page = $this->pages('<p>X</p>', $css, self::SHEET)[0];
        self::assertEquals($clips ? new Clip(10, 10, 150, 30) : null, $page[0]->clip);
    }

    #[TestWith(['overflow:hidden'])]
    #[TestWith(['overflow-x:scroll'])]
    #[TestWith(['overflow-y:auto'])]
    #[TestWith(['overflow:clip hidden'])]
    public function testExplicitOverflowStillApplies(string $overflow): void
    {
        $css = 'p{width:40px;white-space:nowrap;overflow-clip-margin:4px;'.$overflow.'}';
        $body = '<p>Orders</p>';
        self::assertSame(Pdf::html('<style>'.$css.'</style>'.$body)->output(),
            Pdf::html('<style>'.$css.'p{contain:paint}</style>'.$body)->output());
    }

    public function testClippedLinksKeepTheirVisibleArea(): void
    {
        $css = '@page{size:120px 60px;margin:0}p{white-space:nowrap;contain:paint;text-overflow:"..";width:40px}';
        $body = '<p><a href="#x">Orders</a></p><p id=x>X</p>';
        $pdf = Pdf::html('<style>'.$css.'</style>'.$body, internalLinks: true)->output();
        self::assertStringContainsString('/Rect [0.000000 30.000000 30.000000 45.000000]', $pdf);
        self::assertStringContainsString('/Contents <'.bin2hex('Orders').'>', $pdf);
        self::assertStringContainsString('<'.bin2hex('ders').'> Tj', $pdf);
    }

    public function testDisclosureContentsCanClipTheirChildren(): void
    {
        $css = 'details::details-content{contain:paint;padding:4px}p{contain:inherit}';
        $body = '<details open><summary>A</summary><p>B</p></details>';
        $page = $this->pages($body, $css, self::SHEET)[0];
        self::assertEquals(new Clip(14, 34, 146, 54), $page[array_key_last($page)]->clip);
    }

    #[TestWith(['paint paint'])]
    #[TestWith(['paint none'])]
    #[TestWith(['none style'])]
    #[TestWith(['style paint style'])]
    #[TestWith(['inherit paint'])]
    #[TestWith(['paint layout paint'])]
    public function testInvalidCombinationsAreRejected(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="contain:'.$value.'">A</p>');
    }
}
