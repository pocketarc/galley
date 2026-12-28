<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Html\Markup;
use PocketArc\Galley\Layout\Clip;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class ScrollContainerTest extends PaginationTestCase
{
    private const string SHEET = '@page {size:160px 120px;margin:10px}';

    private static function axes(string $css): array
    {
        $doc = Markup::parse('<p style="'.$css.'">A</p>');
        $p = $doc->querySelector('p');
        self::assertNotNull($p);
        $paper = new Paper();
        $style = (new Stylesheet($doc, $paper))->properties($p, $paper);

        return [$style['overflow-x'] ?? 'visible', $style['overflow-y'] ?? 'visible'];
    }

    #[TestWith(['hidden'])]
    #[TestWith(['auto'])]
    #[TestWith(['scroll'])]
    #[TestWith(['overlay'])]
    #[TestWith(['clip auto'])]
    #[TestWith(['hidden clip'])]
    #[TestWith(['visible scroll'])]
    public function testScrollableValuesCreateAnIndependentFormattingContext(string $value): void
    {
        $body = '<div><p>A</p></div>B';
        $css = 'div{margin:4px 0;background:navy;overflow:'.$value.'}p{margin:8px 0}';
        $pages = $this->pages($body, $css, self::SHEET);
        self::assertEquals(new Rectangle('000080', 10, 14, 140, 36), $pages[0][0]);
        self::assertEquals(new Clip(10, 14, 150, 50), $pages[0][1]->clip);
        self::assertSame([[['A', 10, 36], ['B', 10, 68]]], $this->lines($pages));
    }

    public function testVisibleComputesToAutoBesideAScrollableAxis(): void
    {
        foreach (['hidden', 'auto', 'scroll'] as $value) {
            self::assertSame([$value, 'auto'], self::axes('overflow-x:'.$value));
            self::assertSame(['auto', $value], self::axes('overflow:visible '.$value));
            self::assertSame([$value, 'clip'], self::axes('overflow:'.$value.' clip'));
            self::assertSame(['clip', $value], self::axes('overflow:clip '.$value));
        }
        self::assertSame(['clip', 'visible'], self::axes('overflow:clip visible'));
        self::assertSame(['visible', 'clip'], self::axes('overflow:visible clip'));
    }

    #[TestWith(['-2px', [14, 14, 146, 38]])]
    #[TestWith(['content-box 3px', [13, 13, 147, 39]])]
    #[TestWith(['content-box 6px', [12, 12, 148, 40]])]
    #[TestWith(['padding-box 3px', [12, 12, 148, 40]])]
    #[TestWith(['border-box -4px', [12, 12, 148, 40]])]
    #[TestWith(['border-box 8px', [12, 12, 148, 40]])]
    public function testClipMarginsStayInsideThePaddingEdge(string $edge, array $expected): void
    {
        $css = 'p{overflow:hidden;padding:4px;border:2px solid;overflow-clip-margin:'.$edge.'}';
        [$page] = $this->pages('<p>A</p>', $css, self::SHEET);
        self::assertEquals(new Clip(...$expected), $page[4]->clip);
    }

    public function testScrollContainersKeepChildMarginsInside(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/scroll-containers-print.html');
        self::assertIsString($html);
        [$items] = $this->pages($html, '', '');
        self::assertEquals([
            new Rectangle('add8e6', 12, 12, 136, 40),
            new Rectangle('000080', 12, 20, 136, 24),
            new Rectangle('add8e6', 12, 52, 136, 40),
            new Rectangle('000080', 18, 58, 124, 28),
            new Rectangle('add8e6', 12, 92, 136, 40),
            new Rectangle('000080', 12, 92, 136, 40),
        ], $items);
    }

    public function testScrollContainersClipEachPageFragment(): void
    {
        $rules = '@page {size:120px 66px;margin:10px}@page :left {margin-left:14px;margin-right:6px}';
        $css = 'div{overflow:scroll;border:2px solid;overflow-clip-margin:20px}';
        $body = '<div>A<br>B<br>C<br>D</div>';
        $pages = $this->pages($body, $css, $rules);
        self::assertCount(2, $pages);
        foreach ([3, 4] as $i) {
            self::assertEquals(new Clip(12, 12, 108, 52), $pages[0][$i]->clip);
            self::assertEquals(new Clip(16, 10, 112, 50), $pages[1][$i]->clip);
        }
        $this->assertPdfPages($rules.$css, $body, ['AB', 'CD']);
    }

    public function testScrollContainersPreserveTextAndLinks(): void
    {
        $css = self::SHEET.'p{overflow:hidden;overflow-clip-margin:-3px}';
        $body = '<p><a href="#t">Fees</a></p><div id=t>A</div>';
        $pdf = Pdf::html('<style>'.$css.'</style>'.$body, internalLinks: true)->output();
        self::assertStringContainsString('/Rect [9.750000 69.750000 36.300000 80.250000]', $pdf);
        self::assertStringContainsString('/Contents <46656573>', $pdf);
        $this->assertPdfPages($css, $body, ['FeesA']);
    }

    #[TestWith(['overflow:hidden;height:19px'])]
    #[TestWith(['overflow:auto;max-height:19px'])]
    #[TestWith(['overflow:scroll;width:100%;padding:2px'])]
    public function testScrollContainersRespectBlockDimensions(string $style): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<div style="'.$style.'">Total 42</div>');
    }

    public function testGeneratedBlocksClipLikeOtherScrollContainers(): void
    {
        $css = 'p::before{content:"A";display:block;overflow-block:var(--mode,auto)}';
        [[$first, $second]] = $this->pages('<p>B</p>', $css, self::SHEET);
        self::assertEquals(new Clip(10, 10, 150, 30), $first->clip);
        self::assertNull($second->clip);
    }

    public function testLogicalAxesFollowTheCascade(): void
    {
        self::assertSame(['auto', 'hidden'], self::axes('overflow-block:hidden!important;overflow:visible'));
        self::assertSame(['scroll', 'auto'], self::axes('--x:scroll;overflow-inline:var(--x);overflow-y:initial'));
        self::assertSame(['visible', 'visible'], self::axes('overflow:hidden;overflow:revert'));
        self::assertSame(['hidden', 'clip'], self::axes('overflow:var(--x,hidden clip)'));
    }

    public function testTheOverlayAliasComputesToAuto(): void
    {
        self::assertSame(['auto', 'auto'], self::axes('overflow:OVERLAY'));
        self::assertSame(['clip', 'auto'], self::axes('overflow:clip overlay'));
        self::assertSame(['auto', 'scroll'], self::axes('overflow:scroll;overflow-inline:overlay'));
    }

    public function testFeatureQueriesRecognizeScrollableOverflow(): void
    {
        $css = '@supports (overflow:hidden) and (overflow-x:auto) and (overflow-block:scroll){p{color:green}}';
        self::assertSame(Pdf::html('<p style="color:green">A</p>')->output(), Pdf::html('<style>'.$css.'</style><p>A</p>')->output());
    }

    #[TestWith(['p{overflow:none}'])]
    #[TestWith(['p{overflow:visible clip auto}'])]
    #[TestWith(['p{overflow-block:hidden scroll}'])]
    #[TestWith(['p{overflow-inline:scroll auto}'])]
    #[TestWith(['p{overflow-y:clip hidden}'])]
    #[TestWith(['p{overflow-x:visible clip}'])]
    #[TestWith(['body{overflow:hidden}'])]
    #[TestWith(['@page{overflow:auto}'])]
    #[TestWith(['span{overflow:scroll}'])]
    public function testOnlySupportedOverflowValuesAndTargetsAreAccepted(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p><span>A</span></p>');
    }

    public function testOverflowClipStillAllowsMarginsToCollapse(): void
    {
        $css = 'div{overflow:clip;margin:4px 0;background:navy}p{margin:8px 0}';
        $pages = $this->pages('<div><p>A</p></div>B', $css, self::SHEET);
        self::assertEquals(new Rectangle('000080', 10, 18, 140, 20), $pages[0][0]);
        self::assertSame([[['A', 10, 32], ['B', 10, 60]]], $this->lines($pages));
    }

    public function testAnAncestorCanNarrowAScrollContainersClip(): void
    {
        $css = 'div{overflow:clip;overflow-clip-margin:-4px}p{overflow:hidden;overflow-clip-margin:20px}';
        [[$line]] = $this->pages('<div><p>A</p></div>', $css, self::SHEET);
        self::assertEquals(new Clip(14, 14, 146, 26), $line->clip);
    }

    #[TestWith(['overflow:clip visible', 'overflow:inherit', 'clip visible'])]
    #[TestWith(['overflow:visible clip', 'overflow:INHERIT', 'visible clip'])]
    #[TestWith(['overflow:hidden', 'overflow-inline:inherit', 'hidden auto'])]
    #[TestWith(['overflow-y:scroll', 'overflow-x:inherit;overflow-y:clip', 'auto clip'])]
    #[TestWith(['overflow-inline:overlay', 'overflow-block:inherit;overflow-x:clip', 'clip auto'])]
    #[TestWith(['overflow:clip hidden', 'overflow-x:inherit', 'clip visible'])]
    #[TestWith(['overflow:visible clip', 'overflow-y:inherit;overflow-x:scroll', 'scroll clip'])]
    #[TestWith(['overflow:scroll clip', 'overflow:var(--missing,inherit);overflow-block:visible', 'scroll auto'])]
    #[TestWith(['overflow:hidden clip', 'overflow:inherit!important;overflow-inline:visible', 'hidden clip'])]
    #[TestWith(['overflow:clip', 'overflow:inherit;overflow-block:unset', 'clip visible'])]
    #[TestWith(['contain:paint', 'overflow:inherit', 'visible visible'])]
    public function testChildInheritsBothComputedOverflowValues(string $parent, string $child, string $expected): void
    {
        $doc = Markup::parse('<div style="'.$parent.'"><p style="'.$child.'">A</p></div>');
        $p = $doc->querySelector('p');
        self::assertNotNull($p);
        $paper = new Paper();
        $sheet = new Stylesheet($doc, $paper);
        self::assertNotNull($p->parentElement);
        $outer = $sheet->properties($p->parentElement, $paper);
        $style = $sheet->properties($p, $paper, parentStyle: $outer);
        self::assertSame(explode(' ', $expected), [$style['overflow-x'] ?? 'visible', $style['overflow-y'] ?? 'visible']);
    }

    public function testChildInheritsOnlyTheParentsOverflowValues(): void
    {
        $css = 'div{contain:paint;padding:6px;overflow-clip-margin:2px}p{overflow:inherit;padding:4px}';
        [[$line]] = $this->pages('<div><p>X</p></div>', $css, self::SHEET);
        self::assertEquals(new Clip(8, 8, 152, 52), $line->clip);
    }

    public function testGeneratedBlocksCanInheritClipping(): void
    {
        $css = 'p{overflow:clip visible;overflow-clip-margin:-2px;padding:4px}'
            .'p::before{display:block;content:"A";overflow:inherit;overflow-clip-margin:inherit}';
        [[$prefix, $line]] = $this->pages('<p>B</p>', $css, self::SHEET);
        self::assertEquals(new Clip(16, 0, 144, 120), $prefix->clip);
        self::assertEquals(new Clip(12, 0, 148, 120), $line->clip);
    }

    public function testChildrenCanInheritClippingFromDisclosureContent(): void
    {
        $css = 'details{overflow:clip;overflow-clip-margin:-2px}details::details-content{padding:4px;'
            .'overflow:inherit;overflow-clip-margin:inherit}p{overflow:inherit;overflow-clip-margin:inherit}';
        $body = '<details open><summary>A</summary><p>B</p></details>';
        [$page] = $this->pages($body, $css, self::SHEET);
        self::assertEquals(new Clip(16, 36, 144, 52), $page[array_key_last($page)]->clip);
    }

    public function testInheritedClippingKeepsLinksWithinTheVisibleArea(): void
    {
        $css = self::SHEET.'div{overflow:hidden;padding:4px;overflow-clip-margin:-3px}'
            .'p{overflow:inherit;overflow-clip-margin:inherit}';
        $body = '<div><p><a href="#x">Fees</a></p></div><p id=x>X</p>';
        $pdf = Pdf::html('<style>'.$css.'</style>'.$body, internalLinks: true)->output();
        self::assertStringContainsString('/Rect [12.750000 66.750000 39.300000 77.250000]', $pdf);
        self::assertStringContainsString('/Contents <46656573>', $pdf);
    }

    public function testInheritedClippingAppliesToTheChildOnEachPage(): void
    {
        $rules = '@page{size:120px 66px;margin:10px}@page:left{margin-left:14px;margin-right:6px}';
        $css = 'div{overflow:clip visible}p{overflow:inherit;margin:0 4px}';
        $pages = $this->pages('<div><p>A<br>B<br>C<br>D</p></div>', $css, $rules);
        self::assertCount(2, $pages);
        self::assertEquals(new Clip(14, 0, 106, 66), $pages[0][0]->clip);
        self::assertEquals(new Clip(18, 0, 110, 66), $pages[1][0]->clip);
    }

    #[TestWith(['overflow:inherit clip'])]
    #[TestWith(['overflow:clip inherit'])]
    #[TestWith(['overflow-x:inherit inherit'])]
    #[TestWith(['overflow-block:inherit visible'])]
    #[TestWith(['overflow-clip-margin:inherit 2px'])]
    #[TestWith(['overflow-clip-margin:content-box inherit'])]
    public function testInvalidOverflowInheritanceIsRejected(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="'.$rule.'">A</p>');
    }
}
