<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Selector;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class GeneratedListItemTest extends PaginationTestCase
{
    private const string SIDES = 'ol::before, ol::after {display:list-item} ol::before {content:"A"} ol::after {content:"C"}';

    #[TestWith(['', '1.A2.B3.C'])]
    #[TestWith([' start="8"', '8.A9.B10.C'])]
    #[TestWith([' reversed', '3.A2.B1.C'])]
    #[TestWith([' reversed start="8"', '8.A7.B6.C'])]
    #[TestWith([' type="A"', 'A.AB.BC.C'])]
    public function testGeneratedItemsShareNumberingWithTheirSiblings(string $attributes, string $result): void
    {
        $this->assertPdfPages(self::SIDES, '<ol'.$attributes.'><li>B</ol>', [$result]);
    }

    #[TestWith(['ol::before {display:none}', '2.B1.C'])]
    #[TestWith(['ol::after {content:normal}', '2.A1.B'])]
    #[TestWith(['ol::before {content:attr(data-x raw-string)}', '2.B1.C'])]
    #[TestWith(['ol::after {content:none}', '2.A1.B'])]
    #[TestWith(['ol::before {content:""}', '3.2.B1.C'])]
    #[TestWith(['ol::before {display:block}', 'A2.B1.C'])]
    #[TestWith(['ol::after::marker {content:none}', '3.A2.BC'])]
    public function testOnlyVisibleItemsCountInReverse(string $rule, string $result): void
    {
        $this->assertPdfPages(self::SIDES.$rule, '<ol reversed><li hidden>X<li>B</ol>', [$result]);
    }

    public function testGeneratedItemsShareTheListInThePdf(): void
    {
        $pdf = Pdf::html('<style>'.self::SIDES.'</style><ol><li>B</ol>')->output();
        $item = ['LI', 'Lbl', ['LBody', 'P']];
        self::assertSame(['Document', ['L', $item, $item, $item]], $this->structure($pdf, [6]));
    }

    public function testGeneratedItemsWithoutHtmlListsUseTheFinalDisplayAndInheritedStyle(): void
    {
        $css = '::before::marker {color:red} p {list-style:decimal inside}'
            .'p::before {content:"A";padding-top:2px} p::before,p::after {display:list-item}'
            .'p::after {content:"C";display:block} @media screen {p::after {display:list-item;padding:2px}}';
        $this->assertPdfPages($css, '<p>B</p>', ['1.ABC']);
    }

    public function testAnEmptyGeneratedItemWithAnInsideMarkerSelectsTheFirstPage(): void
    {
        $css = '@page {size:144px 96px;margin:12px} @page Label {size:168px 72px}'
            .'p::before {content:"";display:flow-root list-item;page:Label;list-style:decimal inside}'
            .'p::before::marker {content:attr(data-code)}';
        $pdf = Pdf::html('<style>'.$css.'</style><p data-code="A">Order</p>');
        self::assertEquals([new Paper(168, 72, 12), new Paper(144, 96, 12)], $pdf->papers);
        self::assertSame(['Document', ['L', ['LI', 'Lbl']], 'P'], $this->structure($pdf->output(), [1, 1]));
        $withoutMarker = Pdf::html('<style>'.$css.'</style><p>Order</p>');
        self::assertEquals([new Paper(144, 96, 12)], $withoutMarker->papers);
    }

    public function testGeneratedMarkersUseTheirOwnSelectors(): void
    {
        $css = self::SIDES.'::marker {content:"!"} ol::before::marker {content:"+";color:red}'
            .'ol::after::marker {font-weight:bold} ol:BEFORE::MARKER {color:navy!important}';
        $lines = $this->pages('<ol><li>B</ol>', $css, '@page {size:180px 80px; margin:0}')[0];
        $markers = array_merge(...array_column($lines, 'markers'));
        self::assertSame(['+', '!', '3.'], array_column($markers, 'text'));
        self::assertSame(['000080', '000000', '000000'], array_column($markers, 'color'));
        self::assertSame([Font::Courier, Font::Courier, Font::CourierBold], array_column($markers, 'font'));
    }

    public function testGeneratedMarkersInheritTheLanguageOfTheInlineElement(): void
    {
        $css = 'em {text-transform:capitalize} em::before {content:"ijs";display:list-item;list-style-position:inside}'
            .'em::before::marker {content:"ijzer "}';
        $body = '<p><em lang=nl>B</em></p>';
        [$first] = $this->pages($body, $css, '')[0];
        self::assertSame('IJs', $first->text);
        self::assertSame('IJzer', $first->markers[0]->text);
        $pdf = Pdf::html('<html lang=en><style>'.$css.'</style>'.$body)->output();
        self::assertMatchesRegularExpression('~/S /Lbl /P \d+ 0 R /Lang \(nl\) /K ~', $pdf);
    }

    public function testGeneratedMarkersCanReadTheOriginatingElement(): void
    {
        $css = self::SIDES.'ol::before::marker {content:attr(data-step) counter(list-item) " "}'
            .'ol::after::marker {content:attr(data-end raw-string)}';
        $this->assertPdfPages($css, '<ol data-step="Q"><li>B</ol>', ['Q1A2.B3.C']);
    }

    public function testGeneratedItemsMatchExplicitListItemsAcrossPages(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/generated-list-items-print.html');
        self::assertIsString($html);
        $pages = $this->pages($html, '', '');
        self::assertSame([[['Pick', 46, 28], ['Pack', 46, 52]], [['Seal', 46, 28], ['Send', 46, 52]]], $this->lines($pages));
        $markers = array_merge(...array_column(array_merge(...$pages), 'markers'));
        self::assertSame(['4.', '3.', '2.', '1)'], array_column($markers, 'text'));
        self::assertSame(['000080', '000000', '000000', '008000'], array_column($markers, 'color'));
        $this->assertPdfPages('', $html, ['4.Pick3.Pack', '2.Seal1)Send']);
    }

    public function testGeneratedMarkersFollowCounterChangesAndPrecedeQuotes(): void
    {
        $css = self::SIDES.'ol::before {quotes:"[" "]"; counter-increment:list-item 4; content:counter(list-item) close-quote}'
            .'ol::before::marker {content:open-quote counter(list-item)} ol::after {counter-set:list-item 9}';
        $this->assertPdfPages($css, '<ol><li>B</ol>', ['[44]5.B9.C']);
    }

    #[TestWith(['ol::before::marker', [0, 0, 0, 3]])]
    #[TestWith(['ol > li:first-child:after::MARKER', [0, 0, 1, 4]])]
    #[TestWith(['::before::marker', [0, 0, 0, 2]])]
    #[TestWith(['#x:after::marker', [0, 1, 0, 2]])]
    public function testMarkerSpecificity(string $selector, array $expected): void
    {
        self::assertSame($expected, Selector::parse($selector)->specificity);
    }

    #[TestWith(['ol::before:marker {color:red}'])]
    #[TestWith(['ol::after::marker::marker {color:red}'])]
    #[TestWith(['ol::marker::after {color:red}'])]
    #[TestWith(['ol::after::marker {display:block}'])]
    #[TestWith(['ol::before::marker {counter-increment:list-item}'])]
    #[TestWith(['ol::before::marker {list-style:none}'])]
    #[TestWith(['ol::after::marker {padding:1px}'])]
    #[TestWith(['ol::after::marker {content:counter(page)}'])]
    #[TestWith(['ol:has(::before::marker) {color:green}'])]
    public function testUnsupportedMarkerCombinations(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.self::SIDES.$css.'</style><ol><li>B</ol>');
    }

    public function testGeneratedItemsKeepTheHeadingBookmark(): void
    {
        $html = '<style>h2::before {display:list-item;list-style:decimal inside;content:"Step"}</style><h2>Ship</h2>';
        $pdf = Pdf::html($html)->output();
        self::assertSame(['Document', ['H2', ['L', ['LI', 'Lbl', ['LBody', 'P']]], 'P']], $this->structure($pdf, [3]));
        self::assertSame(1, substr_count($pdf, '/Title <'));
        self::assertStringContainsString('/Title <'.bin2hex('Ship').'>', $pdf);
    }

    public function testMarkerContentAndListStyles(): void
    {
        $css = self::SIDES.'ol::before {list-style:upper-roman inside} ol::after {list-style-type:none}'
            .'ol::after::marker {content:"OK "}';
        $this->assertPdfPages($css, '<ol start="4"><li>B</ol>', ['IV.A5.BOKC']);
    }

    public function testCounterScopeEndsAfterTheLastGeneratedItem(): void
    {
        $css = self::SIDES.'ol::before {counter-reset:list-item 5} ol::after {content:counters(list-item, ".")}';
        $this->assertPdfPages($css, '<ol><li>B</ol><ol><li>B</ol>', ['6.A7.B8.0.86.A7.B8.0.8']);
    }

    public function testGeneratedMarkersUseTheirOwnSelectorsInTheUpstreamExample(): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-lists/nested-marker-styling';
        $documents = [];
        foreach (['', '-ref'] as $suffix) {
            $html = file_get_contents($path.$suffix.'.html');
            self::assertIsString($html);
            $documents[] = str_replace([
                '<link rel="stylesheet" type="text/css" href="/fonts/ahem.css" />', "* {\n  font-family: Ahem;\n}",
            ], '', $html);
        }
        $actual = $this->pages($documents[0], '', '@page {size:250px 60px; margin:0}')[0];
        $reference = $this->pages($documents[1], '', '@page {size:250px 60px; margin:0}')[0];
        self::assertCount(2, $actual);
        self::assertCount(2, $reference);
        foreach ($actual as $index => $line) {
            [$marker] = $line->markers;
            self::assertSame($reference[$index]->text, $marker->text.$line->text);
            self::assertSame($reference[$index]->leftPx, $marker->leftPx);
            self::assertSame($reference[$index]->baselinePx, $marker->baselinePx);
            self::assertSame($marker->baselinePx, $line->baselinePx);
            self::assertEqualsWithDelta(strlen($marker->text) * 9.6, $line->leftPx, 0.001);
        }
    }
}
