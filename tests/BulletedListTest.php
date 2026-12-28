<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\ListSymbol;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Bullet;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Layout\TextLine;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class BulletedListTest extends PaginationTestCase
{
    private function bullets(array $page): array
    {
        $bullets = [];
        foreach ($page as $item) {
            if ($item instanceof Bullet) {
                $bounds = $item->bounds;
                $bullets[] = [$item->symbol->value, $bounds->leftPx, $bounds->topPx, $bounds->widthPx, $bounds->color];
            }
        }

        return $bullets;
    }

    public function testNestingAndPageBreaks(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/bulleted-list-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([
            [['Tools', 50, 24], ['Cut', 90, 44], ['Copy', 90, 64]],
            [['Text', 130, 24], ['Image', 130, 44], ['Help', 50, 64]],
        ], $this->lines($pages));
        self::assertSame([
            ['disc', 35, 16, 6, '000000'], ['circle', 75, 36, 6, '000080'], ['circle', 75, 56, 6, '000080'],
        ], $this->bullets($pages[0]));
        self::assertSame([
            ['square', 115, 16, 6, '008000'], ['square', 115, 36, 6, '008000'], ['disc', 35, 56, 6, '000000'],
        ], $this->bullets($pages[1]));
        $pdf = Pdf::html($html)->output();
        self::assertSame(6, substr_count($pdf, '/Artifact BMC'));
        self::assertSame(6, substr_count($pdf, '/S /P '));
        self::assertSame(4, substr_count($pdf, "f*\n"));
        self::assertSame(2, substr_count($pdf, " re f\n"));
        self::assertSame(6, substr_count($pdf, " c h\n"));
        self::assertSame(6, substr_count($pdf, " Tj\n"));
    }

    public function testDisclosureMarkersPointDownAndRight(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/disclosure-markers-print.html');
        self::assertIsString($html);
        $page = $this->pages($html, '', '')[0];
        self::assertSame([
            ['disclosure-open', 35, 16, 6, '000080'],
            ['disclosure-closed', 35, 36, 6, '008000'],
        ], $this->bullets($page));
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString("2.25 0 0 2.25 28.50 45.75 cm\n-1 1 m 0 -1 l 1 1 l h W n\n-1 -1 2 2 re\nf*", $pdf);
        self::assertStringContainsString("2.25 0 0 2.25 28.50 30.75 cm\n-1 1 m 1 0 l -1 -1 l h W n\n-1 -1 2 2 re\nf*", $pdf);
        self::assertSame(2, substr_count($pdf, '/Artifact BMC'));
    }

    public function testTrianglesInheritTheListStyleAndUseTheMarkerFontSize(): void
    {
        $css = 'section{--shape:DISCLOSURE-OPEN;list-style:inside var(--shape)}'
            .'p{display:list-item}p::marker{font-size:32px;color:navy}';
        $page = $this->pages('<section><p>Orders</p></section>', $css, '@page{size:200px 100px;margin:10px}')[0];
        self::assertSame([['disclosure-open', 12, 22, 12, '000080']], $this->bullets($page));
        self::assertSame([[['Orders', 42, 38]]], $this->lines([$page]));
    }

    #[TestWith(['disclosure-open'])]
    #[TestWith(['DISCLOSURE-CLOSED'])]
    public function testHtmlTypeHintsDoNotSelectDisclosureTriangles(string $type): void
    {
        $html = '<ul type="'.$type.'"><li>A</li><li type="'.$type.'">B</li></ul>';
        $page = $this->pages($html, '', '')[0];
        self::assertSame(['disc', 'disc'], array_column($this->bullets($page), 0));
    }

    public function testDisclosureTrianglesLeaveTextAndBookmarksUnchanged(): void
    {
        $html = '<style>@supports (list-style-type:disclosure-closed) {'
            .'h2 {display:list-item;list-style:d\69 sclosure-closed inside}}</style><h2>Returns</h2>';
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString('-1 1 m 1 0 l -1 -1 l h', $pdf);
        self::assertStringContainsString('/Title <'.bin2hex('Returns').'> /Parent', $pdf);
        self::assertSame(1, substr_count($pdf, " Tj\n"));
        self::assertStringContainsString('<'.bin2hex('Returns').'> Tj', $pdf);
    }

    public function testGeneratedListItemsCanUseDisclosureTriangles(): void
    {
        $css = 'ol::before{display:list-item;list-style:disclosure-closed;content:"Orders"}'
            .'ol::before::marker{color:green}';
        $page = $this->pages('<ol><li>Returns</li></ol>', $css, '')[0];
        self::assertSame([['disclosure-closed', 73, 54, 6, '008000']], $this->bullets($page));
        $lines = array_values(array_filter($page, static fn ($item) => $item instanceof TextLine));
        self::assertSame(['Orders', 'Returns'], array_column($lines, 'text'));
        self::assertSame('2.', $lines[1]->markers[0]->text);
    }

    public function testDisclosureMarkersRespectOverridesAndPageBreaks(): void
    {
        $css = 'ul{list-style-type:disclosure-open}li:first-child::marker{content:none}'
            .'li+li{break-before:page}li:last-child::marker{content:"X "}';
        $pages = $this->pages('<ul><li>A<li>B<li>C</ul>', $css);
        self::assertCount(3, $pages);
        self::assertSame([], $this->bullets($pages[0]));
        self::assertSame([['disclosure-open', 29, 14, 6, '000000']], $this->bullets($pages[1]));
        self::assertSame([], $this->bullets($pages[2]));
        self::assertSame('X', $pages[2][0]->markers[0]->text);
    }

    public function testUpstreamListTypeHints(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/html/rendering/non-replaced-elements/lists/lists-styles.html');
        self::assertIsString($html);
        preg_match_all('/<(ul|li) type="(none|disc|circle|square)">/i', $html, $cases, PREG_SET_ORDER);
        self::assertCount(16, $cases);
        foreach ($cases as [$open, $tag, $type]) {
            $list = $tag === 'ul' ? $open.'<li>X</ul>' : '<ol>'.$open.'X</ol>';
            $pages = $this->pages($list);
            $symbol = strtolower($type);
            self::assertSame($symbol === 'none' ? [] : [$symbol], array_column($this->bullets($pages[0]), 0));
            self::assertSame([[['X', 48, 18]]], $this->lines($pages));
        }
    }

    public function testOrderedAncestorsCountAndTheFourthLevelKeepsSquares(): void
    {
        $html = '<ol><li>A<div><menu><li>B<ul><li>C<ul><li>D</ul></ul></menu></div></ol>';
        $page = $this->pages($html, '', '@page {size:260px 100px;margin:10px}')[0];
        self::assertSame(['circle', 'square', 'square'], array_column($this->bullets($page), 0));
        self::assertSame('1.', $page[0]->markers[0]->text);
    }

    public function testStyleAndCounterOverrides(): void
    {
        $html = '<ul type="square"><li>A<li hidden>B<li type="circle">C<li>D<li>E</ul>';
        $css = 'ul {list-style-type:upper-alpha} li:nth-child(3) {list-style-type:DISC!important}'
            .'li:nth-child(4) {list-style-type:none} li::before {content:counter(list-item)}';
        $page = $this->pages($html, $css, '@page {size:200px 100px;margin:10px}')[0];
        $lines = array_values(array_filter($page, static fn ($item) => $item instanceof TextLine));
        self::assertSame(['1A', '2C', '3D', '4E'], array_column($lines, 'text'));
        self::assertSame(['disc'], array_column($this->bullets($page), 0));
        self::assertSame('A.', $lines[0]->markers[0]->text);
        self::assertSame([], $lines[2]->markers);
        self::assertSame('D.', $lines[3]->markers[0]->text);
    }

    public function testSingleBulletAcrossWrapsAndAnEmptyItem(): void
    {
        $pages = $this->pages('<menu><li>One two three four<li></menu>');
        self::assertSame([[['One', 48, 18], ['two', 48, 38]], [['three', 44, 22], ['four', 44, 42], ['', 44, 62]]],
            $this->lines($pages));
        self::assertSame([['disc', 33, 10, 6, '000000']], $this->bullets($pages[0]));
        self::assertSame([['disc', 29, 54, 6, '000000']], $this->bullets($pages[1]));
    }

    public function testTheMarkerUsesTheItemFontAndColorEvenWhenTheChildHasItsOwn(): void
    {
        $pages = $this->pages('<ul><li><p>Box</p></ul>',
            'li {font-size:32px; color:green} p {font-size:12px; color:red}',
            '@page {size:200px 100px;margin:10px}');
        self::assertSame([['disc', 20, 22, 12, '008000']], $this->bullets($pages[0]));
        self::assertSame([[['Box', 50, 38]]], $this->lines($pages));
    }

    public function testHidingAndRestoringTheList(): void
    {
        $html = '<ul hidden><li>One<li>Two</ul><menu><li>Three</menu>';
        $css = 'ul {display:block} menu {display:none} li:first-child {display:block}';
        $page = $this->pages($html, $css)[0];
        self::assertSame([['disc', 33, 30, 6, '000000']], $this->bullets($page));
        self::assertSame(['One', 'Two'], array_column($page, 'text'));
    }

    public function testBulletAtTheLeftEdgeOfTheSheet(): void
    {
        $pages = $this->pages('<ul><li>X</ul>', 'ul {padding-left:15px}', '@page {size:200px 100px;margin:0}');
        self::assertInstanceOf(Bullet::class, $pages[0][0]);
        self::assertSame(ListSymbol::Disc, $pages[0][0]->symbol);
        self::assertSame(0, $pages[0][0]->bounds->leftPx);
    }

    #[TestWith(['<ul start="4"><li>A</ul>'])]
    #[TestWith(['<menu reversed><li>A</menu>'])]
    #[TestWith(['<menu type="toolbar"><li>A</menu>'])]
    #[TestWith(['<ul><li style="list-style-type:triangle">A</ul>'])]
    #[TestWith(['<style>@page {margin:0}</style><ul style="padding-left:14px"><li>X</ul>'])]
    public function testInvalidLists(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }
}
