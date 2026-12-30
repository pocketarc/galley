<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class DescriptionListTest extends PaginationTestCase
{
    public function testBlocksAndIndentationMatchTheUpstreamListRules(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/html/rendering/non-replaced-elements/lists/lists-styles.html');
        self::assertIsString($html);
        self::assertSame(1, preg_match('/^([a-z, ]+) \{ display: block; \}/m', $html, $block));
        self::assertSame(['dd', 'dl', 'dt'], array_values(array_intersect(explode(', ', $block[1]), ['dl', 'dt', 'dd'])));
        self::assertStringContainsString('dd { margin-inline-start: 40px; }', $html);
        $body = 'Before<dl><dt>A<dt>B<dd>C<dd>D</dl>After';
        $pages = $this->pages($body, '', '@page {size:160px 140px; margin:10px}');
        self::assertSame([[
            ['Before', 10, 24], ['A', 10, 44], ['B', 10, 64], ['C', 50, 84], ['D', 50, 104], ['After', 10, 124],
        ]], $this->lines($pages));
        $full = 'Before<dl><dt>A</dt><dt>B</dt><dd>C</dd><dd>D</dd></dl>After';
        $pdf = Pdf::html($body)->output();
        self::assertSame(Pdf::html($full)->output(), $pdf);
        self::assertSame(['Document', 'P', ['L', ['LI', 'Lbl', 'Lbl', ['LBody', 'P'], ['LBody', 'P']]], 'P'],
            $this->structure($pdf, [6]));
    }

    public function testAGroupMovesToTheNextSheetWithBothDescriptions(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/description-list-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([
            [['Order', 10, 24], ['AB-17', 50, 44]],
            [['Stops', 10, 24], ['North Gate', 50, 44], ['South Pier', 50, 64]],
        ], $this->lines($pages));
        self::assertSame([Font::CourierBold, Font::Courier, Font::Courier], array_column($pages[1], 'font'));
        self::assertSame(['000080', '000000', '008000'], array_column($pages[1], 'color'));
        $pdf = Pdf::html($html)->output();
        $expected = ['Document', ['L',
            ['LI', 'Lbl', ['LBody', 'P']],
            ['LI', 'Lbl', ['LBody', 'P'], ['LBody', 'P']],
        ]];
        self::assertSame($expected, $this->structure($pdf, [2, 3]));
        self::assertStringNotContainsString('/Outlines', $pdf);
        $split = str_replace('break-inside: avoid', 'break-inside: auto', $html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($split, new Paper())));
        self::assertSame(['Order', 'AB-17', 'Stops'], array_column($pages[0], 'text'));
        self::assertSame(['North Gate', 'South Pier'], array_column($pages[1], 'text'));
        self::assertSame($expected, $this->structure(Pdf::html($split)->output(), [3, 2]));
    }

    public function testARewrappedDescriptionKeepsOneParagraphAcrossDifferentPageWidths(): void
    {
        $html = '<style>@page {size:112px 40px; margin:0} @page :first {size:70px 40px}</style>'
            .'<dl><dt>Term<dd>ABC DEFG HIJK</dl>';
        self::assertSame(['Document', ['L', ['LI', 'Lbl', ['LBody', 'P']]]],
            $this->structure(Pdf::html($html)->output(), [2, 1]));
    }

    public function testEmptyItemsAddNoTagsAndHiddenTermsStillSeparateItems(): void
    {
        $html = '<dl><dt> <dd hidden>Skip</dl><dl><dt>A<dd>B<dt hidden>C<dd>D</dl>';
        self::assertSame(['Document', ['L', ['LI', 'Lbl', ['LBody', 'P']], ['LI', ['LBody', 'P']]]],
            $this->structure(Pdf::html($html)->output(), [3]));
    }

    public function testBlocksInsideATermKeepTheirStructureUnderItsLabel(): void
    {
        $html = '<dl><dt><blockquote>Quote</blockquote></dt><dd>Source</dd></dl>';
        self::assertSame(['Document', ['L', ['LI', ['Lbl', ['BlockQuote', 'P']], ['LBody', 'P']]]],
            $this->structure(Pdf::html($html)->output(), [2]));
    }

    #[TestWith(['<p>Note</p>'])]
    #[TestWith(['Note'])]
    public function testTextOutsideEntriesStaysInReadingOrder(string $note): void
    {
        $html = '<dl><dt>A<dd>B</dd>'.$note.'<dt>C<dd>D</dl>';
        $list = ['L', ['LI', 'Lbl', ['LBody', 'P']]];
        self::assertSame(['Document', $list, 'P', $list], $this->structure(Pdf::html($html)->output(), [5]));
    }

    public function testLongListsKeepItemsDirectlyUnderListTags(): void
    {
        $html = '<style>html {font-size:1px}</style><dl>'.str_repeat('<dt>A<dd>B', 8192).'</dl>';
        $pdf = Pdf::html($html, new Paper(100, 16382, 0))->output();
        self::assertSame(2, preg_match_all('~/S /L /P 5 0 R /K \[([^\]]+)\]~', $pdf, $lists));
        self::assertSame(8191, substr_count($lists[1][0], ' 0 R'));
        self::assertSame(1, substr_count($lists[1][1], ' 0 R'));
        self::assertSame(8192, substr_count($pdf, '/S /LI '));
        self::assertStringNotContainsString('/S /Div ', $pdf);
    }

    private function structure(string $pdf, array $pageSizes): array
    {
        preg_match_all('~^(\d+) 0 obj\n(.+?)\nendobj~ms', $pdf, $matches);
        $objects = array_combine($matches[1], $matches[2]);
        self::assertSame(1, preg_match('~/Type /StructTreeRoot /K (\d+) 0 R /ParentTree (\d+) 0 R~', $pdf, $tree));
        $pages = [];
        $structure = $this->element($objects, $tree[1], $pages);
        self::assertSame($pageSizes, array_map('count', $pages));
        $pairs = [];
        foreach ($pages as $index => $references) {
            $pairs[] = $index.' ['.implode(' ', $references).']';
        }
        self::assertSame('<< /Nums ['.implode(' ', $pairs).'] >>', $objects[$tree[2]]);

        return $structure;
    }

    private function element(array $objects, string $id, array &$pages): array|string
    {
        self::assertSame(1, preg_match('~/S /(\w+) /P \d+ 0 R.* /K \[(.*)\]~', $objects[$id], $match));
        [, $role, $kids] = $match;
        if (preg_match_all('~/Type /MCR /Pg (\d+) 0 R /MCID (\d+)~', $kids, $fragments, PREG_SET_ORDER)) {
            foreach ($fragments as [, $page, $mcid]) {
                self::assertSame(1, preg_match('~/StructParents (\d+) ~', $objects[$page], $index));
                self::assertSame(sprintf('%d', count($pages[$index[1]] ?? [])), $mcid);
                self::assertSame(1, preg_match('~/Contents (\d+) 0 R~', $objects[$page], $stream));
                self::assertStringContainsString("/{$role} << /MCID {$mcid} >> BDC", $objects[$stream[1]]);
                $pages[$index[1]][] = $id.' 0 R';
            }

            return $role;
        }

        $children = [$role];
        preg_match_all('~(\d+) 0 R~', $kids, $refs);
        foreach ($refs[1] as $child) {
            self::assertStringContainsString("/P {$id} 0 R ", $objects[$child]);
            $children[] = $this->element($objects, $child, $pages);
        }

        return $children;
    }

    #[TestWith(['margin:0', 8])]
    #[TestWith(['margin-left:12px', 20])]
    #[TestWith(['margin-inline:25% 0', 32])]
    #[TestWith(['margin-inline-start:8px!important; margin:0', 16])]
    #[TestWith(['width:36px; margin:0 auto', 38])]
    public function testAuthorMarginsOverrideTheIndent(string $rule, int $left): void
    {
        $pages = $this->pages('<dl><dt>Term<dd>ABC</dl>', 'dd {'.$rule.'}');
        self::assertSame([[['Term', 8, 18], ['ABC', $left, 38]]], $this->lines($pages));
    }

    public function testNestedEntriesRetainTheirOwnLanguagesAndIndentation(): void
    {
        $html = '<dl lang="en"><dt>Trip</dt><dd><dl><dt>City</dt><dd lang="fr">Paris</dd></dl>'
            .'<p>Return</p></dd></dl>';
        $pages = $this->pages($html, '', '@page {size:200px 100px; margin:10px}');
        self::assertSame([[['Trip', 10, 24], ['City', 50, 44], ['Paris', 90, 64], ['Return', 50, 84]]],
            $this->lines($pages));
        $pdf = Pdf::html($html)->output();
        self::assertSame(['Document', ['L', ['LI', 'Lbl', ['LBody',
            ['L', ['LI', 'Lbl', ['LBody', 'P']]], 'P',
        ]]]], $this->structure($pdf, [4]));
        self::assertSame(3, substr_count($pdf, '/Lang (en)'));
        self::assertSame(1, substr_count($pdf, '/Lang (fr)'));
    }

    public function testHiddenDescriptionsCountForSelectorsAndAddNoLines(): void
    {
        $body = '<dl><dt>A<dd hidden>Skip<dd>B<dd hidden>C</dl>';
        $css = 'dl > dd:nth-of-type(2) {color:navy} dd:last-child {display:block}';
        $pages = $this->pages($body, $css, '@page {size:160px 80px; margin:10px}');
        self::assertSame([[['A', 10, 24], ['B', 50, 44], ['C', 50, 64]]], $this->lines($pages));
        self::assertSame('000080', $pages[0][1]->color);
    }

    #[TestWith(['<dl compact><dt>A<dd>B</dl>'])]
    #[TestWith(['<dl><dt style="display:inline">A<dd>B</dl>'])]
    #[TestWith(['<dl><dt>A<dd hidden value="1">B</dl>'])]
    #[TestWith(['<dl><dt>A<dd><li>B</li></dl>'])]
    public function testUnsupportedMarkupStillFails(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }
}
