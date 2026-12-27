<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class RootSizingTest extends PaginationTestCase
{
    private const string SHEET = '@page {size:120px 100px; margin:0}';

    public function testCalculatedHeightsUseEachParentsContentBox(): void
    {
        $path = __DIR__.'/../proof/fixtures/calculated-heights-';
        $html = file_get_contents($path.'print.html');
        $ref = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($ref);
        self::assertSame(Pdf::html($ref)->output(), Pdf::html($html)->output());
        $pages = $this->pages($html, '', '');
        self::assertSame([[['Paper', 20, 54], ['Labels', 20, 102]]], $this->lines($pages));
        self::assertContainsEquals(new Rectangle('add8e6', 20, 30, 200, 100), $pages[0]);
        self::assertContainsEquals(new Rectangle('ffff00', 20, 40, 200, 48), $pages[0]);
        self::assertContainsEquals(new Rectangle('90ee90', 20, 88, 200, 32), $pages[0]);
    }

    public function testCalculatedHeightsUseTheFirstPrintableHeight(): void
    {
        $rules = '@page {size:200px; margin:10px} @page Cover:first {size:120px 100px}';
        $css = 'html {height:calc(100% - 1lh)} body {height:calc(100% - 10vh)}'
            .'p {page:Cover; background:red; block-size:calc(50% + .5em)}';
        [$items] = $this->pages('<p>A</p>', $css, $rules);
        self::assertContainsEquals(new Rectangle('ff0000', 10, 10, 100, 34), $items);
    }

    #[TestWith(['height:min(30px, 50vh)', [80, 120]])]
    #[TestWith(['height:max(0px, 10vh - 20px)', [120]])]
    #[TestWith(['height:calc(100vh - 20px)', [80, 120]])]
    #[TestWith(['min-height:calc(1lh - 1em)', [80, 120]])]
    #[TestWith(['height:calc(1em - 16px)', [120]])]
    #[TestWith(['height:calc(10vh - 20px)', [120]])]
    #[TestWith(['height:20px; max-height:calc(1lh - 20px)', [120]])]
    #[TestWith(['height:20px; max-height:calc(1lh - 20px); min-height:calc(2em - 12px)', [80, 120]])]
    public function testAnEmptyCoverUsesTheCalculatedHeightAfterLimits(string $rule, array $widths): void
    {
        $html = '<style>'.self::SHEET.'@page Cover:first {size:80px 60px}</style>'
            .'<div style="page:Cover; background:red; '.$rule.'"></div>A';
        self::assertSame($widths, array_column(Pdf::html($html)->papers, 'widthPx'));
    }

    #[TestWith(['', 'height:calc(10vh - 6px)'])]
    #[TestWith(['', 'height:60px; max-height:calc(10vh - 6px)'])]
    #[TestWith(['html {height:100%} body {height:calc(100% - 20px)}', 'min-height:calc(50% - 20px)'])]
    public function testCalculatedHeightsCannotChangeTheirOwnViewport(string $css, string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Selecting the first sheet changes the empty block's size.");
        Pdf::html('<style>'.self::SHEET.'@page Cover:first {size:80px 60px}'.$css.'</style>'
            .'<div style="page:Cover; '.$rule.'"></div>A');
    }

    #[TestWith(['height:80px; box-sizing:border-box; padding-block:6px; border:4px solid'])]
    #[TestWith(['height:80px; max-height:calc(2lh + 20px)'])]
    #[TestWith(['height:calc(100vh - 20px); max-height:60px'])]
    #[TestWith(['height:calc(5lh - 20px); box-sizing:border-box; padding-block:calc(.5lh)'])]
    public function testTheFirstSheetAccountsForTheParentsPaddingAndBorders(string $parent): void
    {
        $html = '<style>'.self::SHEET.'@page Cover:first {size:80px 60px} body {'.$parent.'}'
            .'div {page:Cover; height:calc(50% - 30px)}</style><div></div>A';
        self::assertEquals([new Paper(120, 100, 0)], Pdf::html($html)->papers);
    }

    #[TestWith(['height:max(0%, 40px)'])]
    #[TestWith(['height:clamp(40px, 100% - 100%, 60px)'])]
    #[TestWith(['height:calc(0% + 40px)'])]
    #[TestWith(['min-block-size:calc(50% + 20px)'])]
    #[TestWith(['height:calc(100% - 100% + 40px)'])]
    public function testTheFirstSheetSkipsAnEmptyBlockWithAnIndefiniteHeight(string $rule): void
    {
        $html = '<style>'.self::SHEET.'@page Cover {size:80px 60px} p {page:Cover}</style>'
            .'<div style="page:Blank; '.$rule.'"></div><p>A</p>';
        self::assertEquals([new Paper(80, 60, 0)], Pdf::html($html)->papers);
    }

    public function testPercentageHeightUsesTheContentBox(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/root-sizing-print.html');
        self::assertIsString($html);
        $pages = $this->pages($html, '', '');
        self::assertSame([[['Receipt', 20, 34], ['Total 42', 20, 70]]], $this->lines($pages));
        self::assertEquals(new Rectangle('000080', 10, 148, 220, 2), $pages[0][1]);
        self::assertEquals(new Rectangle('add8e6', 20, 20, 200, 36), $pages[0][4]);
        self::assertEquals(new Rectangle('90ee90', 20, 56, 200, 54), $pages[0][6]);
        $this->assertPdfPages('', $html, ['ReceiptTotal 42']);
    }

    #[TestWith(['height:min(120px, 4lh)', 'block-size:clamp(20px, 75%, 50px)', 50])]
    #[TestWith(['height:max(80px, 1em)', 'min-block-size:max(1lh, 50% + 1em)', 56])]
    #[TestWith(['height:80px', 'height:100%; max-height:min(50%, 3lh)', 40])]
    #[TestWith(['height:calc(5lh - 20px)', 'height:calc(50% + 8px)', 48])]
    #[TestWith(['height:80px', 'block-size:calc(0% + 1lh + 8px)', 28])]
    #[TestWith(['height:80px', 'height:calc(100% - 100% + 30px)', 30])]
    #[TestWith(['height:80px; padding:10px; box-sizing:border-box', 'height:calc(50% + .5em)', 38])]
    #[TestWith(['height:calc(20px - 30px);min-height:80px', 'min-block-size:calc(75% - 10px)', 50])]
    #[TestWith(['height:80px', 'height:25%', 20])]
    #[TestWith(['height:40px; min-height:80px', 'height:50%', 40])]
    #[TestWith(['height:80px; padding:10px; box-sizing:border-box', 'height:50%', 30])]
    #[TestWith(['height:80px; border:5px solid; box-sizing:border-box', 'height:50%', 35])]
    #[TestWith(['block-size:80px', 'min-block-size:62.5%;height:25%', 50])]
    #[TestWith(['height:80px', 'height:50%;padding:5px;box-sizing:border-box', 40])]
    #[TestWith(['height:80px', 'height:50%;padding:5px;box-sizing:content-box', 50])]
    #[TestWith(['height:80px', 'min-height:70%;min-block-size:auto;block-size:30%', 24])]
    #[TestWith(['height:80px', 'block-size:50%!important;height:20px', 40])]
    #[TestWith(['height:80px', 'height:0%;height:auto', 20])]
    public function testHeightLimitsAndCascade(string $parent, string $child, int $expected): void
    {
        $css = 'div {'.$parent.'} p {background:yellow;'.$child.'}';
        [$items] = $this->pages('<div><p>A</p></div>', $css, self::SHEET);
        $fills = array_filter($items, static fn ($item) => $item instanceof Rectangle && $item->color === 'ffff00');
        self::assertSame([$expected], array_column($fills, 'heightPx'));
    }

    #[TestWith(['height:auto', 'height:max(0%, 48px)'])]
    #[TestWith(['height:clamp(30px, 50%, 80px)', 'min-height:100%'])]
    #[TestWith(['height:auto', 'height:calc(50% + 8px)'])]
    #[TestWith(['height:auto', 'block-size:calc(0% + 50px)'])]
    #[TestWith(['height:calc(0% + 70px)', 'height:calc(50% + 8px)'])]
    #[TestWith(['height:auto', 'min-height:calc(0% + 40px);max-height:calc(50% + 8px)'])]
    #[TestWith(['height:auto', 'height:calc(100% - 100% + 50px)'])]
    #[TestWith(['height:0%', 'height:0%'])]
    #[TestWith(['height:auto', 'height:50%'])]
    #[TestWith(['min-height:80px', 'height:75%'])]
    #[TestWith(['height:100%;min-height:80%', 'min-height:200%'])]
    #[TestWith(['min-height:40px', 'height:30%;min-height:20px'])]
    public function testAutomaticHeightLeavesPercentagesIndefinite(string $parent, string $child): void
    {
        $css = 'div {'.$parent.'} p {background:yellow;'.$child.'}';
        [$items] = $this->pages('<div><p>A</p>B</div>', $css, self::SHEET);
        self::assertEquals(new Rectangle('ffff00', 0, 0, 120, 20), $items[0]);
        self::assertSame([[['A', 0, 14], ['B', 0, 34]]], $this->lines([$items]));
    }

    public function testRootSizingUsesTheFirstPrintableArea(): void
    {
        $rules = '@page {size:200px; margin:10px} @page Cover:first {size:120px 100px}';
        $css = ':root {width:90%;max-inline-size:80px;margin-inline:auto;height:100%;box-sizing:border-box;'
            .'border-block:4px solid; padding-block:6px} body {height:50%;padding:0} p {page:Cover; background:red; height:100%}';
        $pages = $this->pages('<p>A</p>', $css, $rules);
        self::assertCount(1, $pages);
        self::assertEquals(new Rectangle('000000', 20, 10, 80, 4), $pages[0][0]);
        self::assertEquals(new Rectangle('000000', 20, 86, 80, 4), $pages[0][1]);
        self::assertEquals(new Rectangle('ff0000', 20, 20, 80, 30), $pages[0][2]);
        self::assertSame([[['A', 20, 34]]], $this->lines($pages));
    }

    public function testTheRootBoxKeepsMarginsSeparate(): void
    {
        $pages = $this->pages('A', 'html {margin:7px 0} body {margin-block:11px}', self::SHEET);
        self::assertSame([[['A', 0, 32]]], $this->lines($pages));
    }

    public function testTheRootBorderContinuesAcrossPages(): void
    {
        $pages = $this->pages('A<br>B<br>C', 'html {border:2px solid navy}', '@page {size:112px 44px; margin:0}');
        self::assertSame([[['A', 2, 16], ['B', 2, 36]], [['C', 2, 14]]], $this->lines($pages));
        self::assertEquals(new Rectangle('000080', 0, 0, 112, 2), $pages[0][0]);
        self::assertEquals(new Rectangle('000080', 0, 20, 112, 2), $pages[1][0]);
        self::assertCount(5, $pages[0]);
        self::assertCount(4, $pages[1]);
    }

    public function testPercentageHeightOnGeneratedBlocks(): void
    {
        $css = 'html {height:100%} body {height:80%} p {height:100%}'
            .'p::before {display:block;height:50%;background:navy;content:"A"}';
        $pages = $this->pages('<p>B</p>', $css, self::SHEET);
        self::assertEquals(new Rectangle('000080', 0, 0, 120, 40), $pages[0][0]);
        self::assertSame([[['A', 0, 14], ['B', 0, 54]]], $this->lines($pages));
    }

    #[TestWith(['height'])]
    #[TestWith(['min-height'])]
    public function testFirstPageNameSkipsAnIndefiniteEmptyBlock(string $property): void
    {
        $rules = '@page {size:200px; margin:0} @page Cover {size:120px 100px}';
        $html = '<style>'.$rules.'div {page:Blank;'.$property.':50%} p {page:Cover}</style><div></div><p>X</p>';
        self::assertEquals([new Paper(120, 100, 0)], Pdf::html($html)->papers);
    }

    #[TestWith(['html {height:calc(100% + 1px)}'])]
    #[TestWith(['html {height:calc(10px - 25%)}'])]
    #[TestWith(['body {height:99px} p {height:calc(50% + 1em)}'])]
    #[TestWith(['p {block-size:calc(1em/**/+ 2px)}'])]
    #[TestWith(['p {min-height:calc(1em +/**/2px)}'])]
    #[TestWith(['@page {max-block-size:calc(1vh + 20px)}'])]
    #[TestWith(['html {height:100%;border:1px solid}'])]
    #[TestWith(['html {height:0%}'])]
    #[TestWith(['html {height:100%; padding:1px}'])]
    #[TestWith(['html {min-height:101%}'])]
    #[TestWith(['html {height:99px} body {height:50%}'])]
    #[TestWith(['html {width:100%; margin-left:1px}'])]
    #[TestWith(['html {background:red}'])]
    #[TestWith(['html, body {height:100%} p {height:0%}'])]
    #[TestWith(['body {height:50px} p {min-height:110%}'])]
    #[TestWith(['body {height:90px} p {height:22.5%}'])]
    #[TestWith(['html {height:100%} p {break-before:page}'])]
    public function testUnusableRootAndPercentageSizes(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.self::SHEET.$css.'</style>A<p>B</p>');
    }
}
