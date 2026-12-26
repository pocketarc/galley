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
        self::assertSame(Pdf::html($full)->output(), Pdf::html($body)->output());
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
        self::assertSame(5, substr_count($pdf, '/S /P '));
        self::assertStringNotContainsString('/Outlines', $pdf);
        $split = str_replace('break-inside: avoid', 'break-inside: auto', $html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($split, new Paper())));
        self::assertSame(['Order', 'AB-17', 'Stops'], array_column($pages[0], 'text'));
        self::assertSame(['North Gate', 'South Pier'], array_column($pages[1], 'text'));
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
