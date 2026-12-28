<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Pdf;

final class MarginBreakTest extends PaginationTestCase
{
    private const string SHEET = '@page { size:100px 40px; margin:0 }';

    #[TestWith(['auto', 'auto', 21, 14])]
    #[TestWith(['auto', 'page', 21, 21])]
    #[TestWith(['keep', 'auto', 21, 21])]
    #[TestWith(['keep', 'page', 21, 21])]
    #[TestWith(['discard', 'auto', 14, 14])]
    #[TestWith(['discard', 'page', 14, 14])]
    public function testTopMarginsAtPageBreaks(string $value, string $break, int $first, int $second): void
    {
        $css = 'p{margin-block-start:7px;margin-break:'.$value.'}p+p{break-before:'.$break.'}';
        $pages = $this->pages('<p>A</p><p>B</p>', $css, self::SHEET);
        self::assertSame([[['A', 0, $first]], [['B', 0, $second]]], $this->lines($pages));
    }

    #[TestWith(['', 14])]
    #[TestWith(['padding-top:2px', 29])]
    #[TestWith(['display:flow-root', 27])]
    public function testOnlyAdjoiningMarginsDisappearOnTheFirstPage(string $outer, int $baseline): void
    {
        $css = 'div{margin-top:4px;margin-break:discard;'.$outer.'}p{margin-top:13%;margin-break:discard}';
        $pages = $this->pages('<div><p>A</p></div>', $css, self::SHEET);
        self::assertSame([[['A', 0, $baseline]]], $this->lines($pages));
    }

    #[TestWith(['auto', 'keep', 'auto', 19])]
    #[TestWith(['keep', 'keep', 'auto', 26])]
    #[TestWith(['keep', 'discard', 'auto', 26])]
    #[TestWith(['discard', 'auto', 'page', 19])]
    #[TestWith(['auto', 'discard', 'page', 26])]
    #[TestWith(['discard', 'discard', 'page', 14])]
    public function testOnlyTheLargestSurvivingMarginCounts(string $parent, string $child, string $break, int $baseline): void
    {
        $css = 'header{margin-bottom:20px}section{margin-top:12%;margin-break:'.$parent.'}'
            .'p{margin-top:5px;margin-break:'.$child.';break-before:'.$break.'}';
        $pages = $this->pages('<header>A</header><section><p>B</p></section>', $css, self::SHEET);
        self::assertSame([[['A', 0, 14]], [['B', 0, $baseline]]], $this->lines($pages));
    }

    #[TestWith(['keep'])]
    #[TestWith(['discard'])]
    public function testMarginsStillCollapseBetweenBlocksOnTheSamePage(string $value): void
    {
        $css = 'header{margin-bottom:11px}p{margin-top:8px;margin-break:'.$value.'}';
        $pages = $this->pages('<header>A</header><p>B</p>', $css, '@page{size:100px 51px;margin:0}');
        self::assertSame([[['A', 0, 14], ['B', 0, 45]]], $this->lines($pages));
    }

    #[TestWith(['17px', ''])]
    #[TestWith(['17%', ''])]
    #[TestWith(['17px', 'display:flow-root'])]
    #[TestWith(['17%', 'overflow:hidden'])]
    public function testAnEmptySiblingLeavesNoMarginOnTheNextPage(string $length, string $display): void
    {
        $css = 'div{margin-block:'.$length.';margin-break:keep;'.$display.'}p{margin-top:8px;margin-break:keep}';
        $html = 'A<div></div><p>B</p>';
        self::assertSame([[['A', 0, 14]], [['B', 0, 22]]], $this->lines($this->pages($html, $css, self::SHEET)));
        $tall = $this->pages($html, $css, '@page{size:100px 60px;margin:0}');
        self::assertSame([[['A', 0, 14], ['B', 0, 51]]], $this->lines($tall));
    }

    #[TestWith([''])]
    #[TestWith(['break-before:page'])]
    #[TestWith(['page:Next'])]
    public function testTheMarginUsesTheNewPageWidth(string $rule): void
    {
        $css = 'p{margin-top:calc(10% + 2px);margin-break:keep;'.$rule.'}';
        $pages = $this->pages('A<p>B</p>', $css, self::SHEET.'@page :first{width:50px}');
        self::assertSame([[['A', 0, 14]], [['B', 0, 26]]], $this->lines($pages));
    }

    public function testTheTopMarginCountsTowardThePageHeight(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not fit in the printable area');
        $this->pages('A<p>B</p>', 'p{margin-top:21px;margin-break:keep}', self::SHEET);
    }

    public function testTheMarginIsKeptOnlyOnTheFirstFragment(): void
    {
        $pages = $this->pages('A<p>B<br>C<br>D</p>', 'p{margin-top:8px;margin-break:keep}', self::SHEET);
        self::assertSame([[['A', 0, 14]], [['B', 0, 22]], [['C', 0, 14], ['D', 0, 34]]], $this->lines($pages));
    }

    #[TestWith(['', 14])]
    #[TestWith(['margin-break:inherit', 21])]
    public function testMarginBreakDoesNotInheritByDefault(string $rule, int $baseline): void
    {
        $css = 'body{margin-break:keep}p{margin-top:7px;'.$rule.'}';
        self::assertSame([[['A', 0, 14]], [['B', 0, $baseline]]], $this->lines($this->pages('A<p>B</p>', $css, self::SHEET)));
    }

    #[TestWith(['p{margin-break:initial}', 14])]
    #[TestWith(['p{margin-break:unset}', 14])]
    #[TestWith(['p{margin-break:revert}', 14])]
    #[TestWith(['p{margin-break:var(--missing)}', 14])]
    #[TestWith(['p{margin-break:var(--missing,KeEp)}', 21])]
    #[TestWith(['p{--m:keep;margin-break:var(--m)!important;margin-break:discard}', 21])]
    #[TestWith(['p{margin-break:discard}@supports (margin-break:keep){p{margin-break:keep}}', 21])]
    #[TestWith(['@layer base{p{margin-break:discard}}p{margin-break:revert-layer}', 14])]
    public function testTheCascadeSelectsTheMarginAtTheBreak(string $rule, int $baseline): void
    {
        $css = '@layer defaults{p{margin-break:keep}}p{margin-top:7px}'.$rule;
        $pages = $this->pages('A<p>B</p>', $css, self::SHEET);
        self::assertSame([[['A', 0, 14]], [['B', 0, $baseline]]], $this->lines($pages));
    }

    #[TestWith(['p{margin-break:keep discard}'])]
    #[TestWith(['p{margin-break:10px}'])]
    #[TestWith(['@media screen{p{margin-break:always}}'])]
    #[TestWith(['@page{margin-break:keep}'])]
    #[TestWith(['span{margin-break:keep}'])]
    public function testInvalidMarginBreakDeclarationsAreRejected(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->pages('<p><span>A</span></p>', $css, self::SHEET);
    }

    public function testThePageBreakKeepsTheBackgroundBelowTheMargin(): void
    {
        $css = 'section{margin-top:4%;padding-top:3%;margin-break:keep;background:yellow}'
            .'p{margin-top:10%;margin-break:discard;background:red}';
        $pages = $this->pages('A<section><p>B</p></section>', $css, self::SHEET);
        self::assertEquals(new Rectangle('ffff00', 0, 4, 100, 33), $pages[1][0]);
        self::assertEquals(new Rectangle('ff0000', 0, 17, 100, 20), $pages[1][1]);
        self::assertSame([[['A', 0, 14]], [['B', 0, 31]]], $this->lines($pages));
    }

    public function testGeneratedBlocksCanKeepTheirTopMargins(): void
    {
        $css = 'p{margin-break:keep}p::before{display:block;content:"B";margin-top:15%;margin-break:inherit}';
        $pages = $this->pages('A<p>C</p>', $css, self::SHEET);
        self::assertSame([[['A', 0, 14]], [['B', 0, 29]], [['C', 0, 14]]], $this->lines($pages));
    }

    public function testAForcedBreakRespectsTheEnclosingMinimumHeight(): void
    {
        $css = 'div{min-height:60px;background:yellow}p:first-child{margin-bottom:30px}'
            .'p+p{break-before:page;margin-top:5px;margin-break:discard}';
        $pages = $this->pages('<div><p>A</p><p>B</p></div>C', $css, '@page{size:100px 60px;margin:0}');
        self::assertEquals(new Rectangle('ffff00', 0, 0, 100, 40), $pages[1][0]);
        self::assertSame([[['A', 0, 14]], [['B', 0, 14], ['C', 0, 54]]], $this->lines($pages));
    }

    #[TestWith([48, [[['A', 0, 14]], [['B', 0, 22], ['C', 0, 42]]]])]
    #[TestWith([47, [[['A', 0, 14], ['B', 0, 42]], [['C', 0, 14]]]])]
    public function testAHeadingAndItsTextMoveTogetherWithTheirMargin(int $height, array $expected): void
    {
        $css = 'h2{margin-top:8px;margin-break:keep;break-after:avoid}';
        $rules = '@page{size:100px 60px;margin:0}@page :left{height:'.$height.'px}';
        self::assertSame($expected, $this->lines($this->pages('A<h2>B</h2><p>C</p>', $css, $rules)));
    }

    public function testTheMarginAffectsWhichSheetCanHoldTheBlock(): void
    {
        $css = 'div{height:35px;margin-top:10px;margin-break:keep}';
        $pages = $this->pages('A<br>B<br>C<div>D</div>', $css, self::TALL_RIGHT);
        self::assertSame([[['A', 0, 14], ['B', 0, 34]], [['C', 0, 14]], [['D', 0, 24]]], $this->lines($pages));
    }

    #[TestWith(['keep', 26])]
    #[TestWith(['discard', 14])]
    public function testBlankSheetsDoNotConsumeTheTopMargin(string $value, int $baseline): void
    {
        $css = 'p{margin-top:12px;break-before:right;margin-break:'.$value.'}';
        $pages = $this->pages('A<p>B</p>', $css, self::SHEET);
        self::assertSame([[['A', 0, 14]], [], [['B', 0, $baseline]]], $this->lines($pages));
    }

    public function testKeptMarginsMatchThePaddingReference(): void
    {
        $path = __DIR__.'/../proof/fixtures/margin-break-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
        $pages = $this->pages($html, '', '');
        self::assertSame([
            [['Orders', 0, 14], ['Packing', 0, 42]],
            [['Dispatch', 0, 22]],
            [['Receipt', 0, 14]],
        ], $this->lines($pages));
        self::assertEquals(new Rectangle('ffff00', 0, 8, 160, 20), $pages[1][0]);
    }

    public function testMarginBreakInheritanceUsesTheImmediateInlineParent(): void
    {
        $css = 'div{margin-break:keep}b{display:block;margin-top:7px;margin-break:inherit}';
        $pages = $this->pages('<div>A<span><b>B</b></span></div>', $css, self::SHEET);
        self::assertSame([[['A', 0, 14]], [['B', 0, 14]]], $this->lines($pages));
    }
}
