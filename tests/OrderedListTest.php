<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Layout\TextLine;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class OrderedListTest extends PaginationTestCase
{
    private function markers(string $html): array
    {
        $markers = [];
        foreach (TextLayout::pages(Flow::read($html, new Paper())) as $page) {
            foreach ($page as $line) {
                if ($line instanceof TextLine) {
                    $markers[] = implode(' ', array_column($line->markers, 'text'));
                }
            }
        }

        return $markers;
    }

    public function testListDefaultsAndIntegerHintsFromTheUpstreamStylesheet(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/html/rendering/non-replaced-elements/lists/lists-styles.html');
        self::assertIsString($html);
        self::assertStringContainsString('li { display: list-item;', $html);
        self::assertStringContainsString('ol, ul { padding-inline-start: 40px; }', $html);
        self::assertStringContainsString('ol, ul, menu { counter-reset: list-item; }', $html);
        self::assertStringContainsString('ol { list-style-type: decimal; }', $html);
        preg_match_all('/(li|ol)(\[reversed\])?\[(start|value)="(\d+[^"]*)"\]/', $html, $cases, PREG_SET_ORDER);
        self::assertCount(9, $cases);
        foreach ($cases as [, $tag, $reversed, $attribute, $value]) {
            $attr = $attribute.'="'.$value.'"';
            if ($tag === 'li') {
                self::assertSame(['1.', '10.', '11.'], $this->markers('<ol><li>A<li '.$attr.'>B<li>C</ol>'));
            } elseif ($reversed !== '') {
                self::assertSame(['20.', '19.'], $this->markers('<ol reversed '.$attr.'><li>A<li>B</ol>'));
            } else {
                self::assertSame(['10.', '11.'], $this->markers('<ol '.$attr.'><li>A<li>B</ol>'));
            }
        }
    }

    #[TestWith(['<ol><li>One<li>Two</ol>', ['1.', '2.']])]
    #[TestWith(['<ol reversed="false"><li>A<li hidden>B<li>C</ol>', ['2.', '1.']])]
    #[TestWith(['<ol reversed start="x"><li>A<li value="6">B<li>C</ol>', ['7.', '6.', '5.']])]
    #[TestWith(['<ol start="  +004.5"><li>A<li value=" -2xyz">B<li>C</ol>', ['4.', '-2.', '-1.']])]
    #[TestWith(['<ol start="--4"><li>A<li value="+">B<li>C</ol>', ['1.', '2.', '3.']])]
    #[TestWith(['<ol type="i" start="4"><li>A<li type="I">B<li type="1">C<li>D</ol>', ['iv.', 'V.', '6.', 'vii.']])]
    #[TestWith(['<ol type="A" start="26"><li>A<li>B<li type="a">C</ol>', ['Z.', 'AA.', 'ab.']])]
    #[TestWith(['<ol type="I" start="0"><li>A<li value="4000">B</ol>', ['0.', '4000.']])]
    #[TestWith(['<ol type="a"><li>A<li type="NONE">B<li>C</ol>', ['a.', '', 'c.']])]
    #[TestWith(['<ol><li><li> <li><span hidden>C</span><li>D</ol>', ['1.', '2.', '3.', '4.']])]
    #[TestWith(['<ol><li><ol reversed><li>A<li>B</ol><li>C</ol>', ['1. 2.', '1.', '2.']])]
    #[TestWith(['<ol reversed><li>A<ol><li>B<li>C</ol><li>D</ol><ol><li>E</ol>', ['2.', '1.', '2.', '1.', '1.']])]
    #[TestWith(['<ol reversed><li>A<li style="display:block">B<li hidden style="display:list-item">C</ol>', ['2.', '', '1.']])]
    #[TestWith(['<ol reversed><li>A<li style="list-style-type:none">B<li>C</ol>', ['3.', '', '1.']])]
    #[TestWith(['<ol start="4" style="counter-reset:reversed(list-item) 9"><li>A<li>B</ol>', ['8.', '7.']])]
    #[TestWith(['<ol reversed style="counter-reset:list-item 5"><li>A<li>B</ol>', ['6.', '7.']])]
    #[TestWith(['<ol type="i" style="list-style-type:upper-latin"><li>A<li type="1">B</ol>', ['A.', '2.']])]
    #[TestWith(['<ol><li style="counter-increment:none">A<li style="counter-increment:part">B</ol>', ['1.', '2.']])]
    #[TestWith(['<ol><li style="counter-increment:list-item 0">A<li style="counter-increment:list-item 3">B</ol>', ['0.', '3.']])]
    #[TestWith(['<ol><li value="10" style="counter-set:none">A<li value="2" style="counter-set:list-item 5">B</ol>', ['1.', '5.']])]
    #[TestWith(['<ol reversed><li style="counter-increment:list-item -2">A<li>B<li>C</ol>', ['3.', '2.', '1.']])]
    #[TestWith(['<ol start="-002147483648" style="padding-left:200px"><li>A<li>B</ol>', ['-2147483648.', '-2147483647.']])]
    #[TestWith(['<ol reversed start="+02147483647" style="padding-left:200px"><li>A<li>B</ol>', ['2147483647.', '2147483646.']])]
    #[TestWith(['<ol start="-2147483648"><li value="3">A<li>B</ol>', ['3.', '4.']])]
    #[TestWith(['<ol><li><ol start="1000" style="padding-left:60px"><li>A</ol></ol>', ['1. 1000.']])]
    #[TestWith(['<ol><li style="text-indent:-8px">A<li style="text-indent:-20px;text-align:right">B</ol>', ['1.', '2.']])]
    #[TestWith(['<ol><li style="padding-left:20px"><p style="text-indent:-20px">A</p></ol>', ['1.']])]
    public function testMarkers(string $html, array $expected): void
    {
        self::assertSame($expected, $this->markers($html));
    }

    public function testLongZeroPrefixesPreserveTheSignAndSignificantDigits(): void
    {
        $zeros = str_repeat('0', 1024);
        $html = '<ol start="+'.$zeros.'17xyz"><li>A<li value="-'.$zeros.'3">B<li>C</ol>';
        self::assertSame(['17.', '-3.', '-2.'], $this->markers($html));
    }

    public function testNestedListsAcrossSheets(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/ordered-list-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([
            [['Box', 50, 28], ['Send', 50, 52], ['Air', 90, 76]],
            [['Sea', 90, 28], ['Done', 50, 52]],
        ], $this->lines($pages));
        self::assertSame(['3.', '2.', 'A.', 'C.', '1.'], $this->markers($html));
        foreach (array_merge(...$pages) as $line) {
            self::assertFalse($line->spaceAfter);
            $marker = $line->markers[0];
            self::assertTrue($marker->spaceAfter);
            self::assertSame($line->leftPx - 36, $marker->leftPx);
            self::assertSame($line->baselinePx, $marker->baselinePx);
            self::assertSame($line->color, $marker->color);
        }
        $pdf = Pdf::html($html)->output();
        $item = ['LI', 'Lbl', ['LBody', 'P']];
        self::assertSame(['Document', ['L', $item,
            ['LI', 'Lbl', ['LBody', 'P', ['L', $item, $item]]],
            $item,
        ]], $this->structure($pdf, [6, 4]));
        self::assertStringContainsString('<432e20> Tj', $pdf);
    }

    public function testMarkerFollowsTheFirstLineOnlyAcrossPageWidths(): void
    {
        $rules = '@page {size:120px 80px; margin:10px} @page :first {size:140px 60px}';
        $body = '<ol><li>abc def ghi jkl mno pqr stu vwx yz<li>B</ol>';
        self::assertSame(['1.', '', '', '', '', '', '2.'], $this->markers('<style>'.$rules.'</style>'.$body));
        $this->assertPdfPages($rules, $body, ['1.abc defghi jkl', 'mnopqrstu', 'vwx yz2.B']);
        $item = ['LI', 'Lbl', ['LBody', 'P']];
        $pdf = Pdf::html('<style>'.$rules.'</style>'.$body)->output();
        self::assertSame(['Document', ['L', $item, $item]], $this->structure($pdf, [2, 1, 3]));
    }

    public function testItemStyleAndBorderDetermineTheMarkerPosition(): void
    {
        $body = '<ol style="padding-inline-start:50px"><li><p>One</p><p>Two</p></li></ol>';
        $pages = $this->pages($body, 'li {color:navy; font:bold 20px monospace; padding-left:5px; border-left:2px solid}'
            .'p {font:10px serif; color:red; text-align:right}', '@page {size:220px 120px; margin:10px}');
        $lines = array_values(array_filter($pages[0], static fn ($item) => $item instanceof TextLine));
        $marker = $lines[0]->markers[0];
        self::assertSame(24, $marker->leftPx);
        self::assertSame(28, $marker->baselinePx);
        self::assertSame($lines[0]->baselinePx, $marker->baselinePx);
        self::assertSame(Font::CourierBold, $marker->font);
        self::assertSame('000080', $marker->color);
        self::assertSame([], $lines[1]->markers);
    }

    public function testGeneratedContentAndLabelsReadTheSameCounterWithoutCopyingTheMarker(): void
    {
        $html = '<style>@page { @top-left { content:string(x) } } li {string-set:x counter(list-item) "/" content()}'
            .'li::before {content:counter(list-item); counter-increment:list-item 2}</style>'
            .'<ol><li>Book<li>Next</ol>';
        self::assertSame(['1.', '4.'], $this->markers($html));
        self::assertStringContainsString('<'.bin2hex('1/Book').'> Tj', Pdf::html($html)->output());
        $heading = Pdf::html('<ol><li><h1>Book</h1></li></ol>')->output();
        self::assertStringContainsString('/Title <'.bin2hex('Book').'>', $heading);
        self::assertSame(['Document', ['L', ['LI', 'Lbl', ['LBody', 'H1']]]], $this->structure($heading, [2]));
    }

    public function testLabelsStayInReadingOrderWithEmptyItemsAndInterveningBlocks(): void
    {
        $pdf = Pdf::html('<ol><li><span hidden>A</span><li hidden>B</li> <li><hr>C</li>'
            .'<p>Next</p><li style="list-style-type:none">D</ol>')->output();
        self::assertSame(['Document',
            ['L', ['LI', 'Lbl'], ['LI', 'Lbl', ['LBody', 'Figure', 'P']]],
            'P', ['L', ['LI', ['LBody', 'P']]],
        ], $this->structure($pdf, [6]));
    }

    public function testSharedFirstLineKeepsBothLabelsOutsideTheHeading(): void
    {
        $pdf = Pdf::html('<ol><li><ol><li><h2>Item</h2></ol></ol>')->output();
        self::assertSame(['Document', ['L', ['LI', 'Lbl', ['LBody',
            ['L', ['LI', 'Lbl', ['LBody', 'H2']]],
        ]]]], $this->structure($pdf, [3]));
        self::assertStringContainsString('/Title <'.bin2hex('Item').'>', $pdf);
    }

    public function testMarkerUsesItemSpacingAndCaseEvenWhenTheChildOverridesBoth(): void
    {
        $body = '<ol type="a"><li><p>abc</p></ol>';
        $css = 'ol {text-transform:uppercase; letter-spacing:5px; word-spacing:2px}'
            .'p {text-transform:none; letter-spacing:normal; word-spacing:normal}';
        $line = $this->pages($body, $css, '')[0][0];
        $marker = $line->markers[0];
        self::assertSame('abc', $line->text);
        self::assertSame('A.', $marker->text);
        self::assertSame('a.', $marker->original);
        self::assertSame(5.0, $marker->letterSpacingPx);
        self::assertSame(2.0, $marker->wordSpacingPx);
        self::assertEqualsWithDelta(40.8, $line->leftPx - $marker->leftPx, 0.001);
        $pdf = Pdf::html('<style>'.$css.'</style>'.$body)->output();
        self::assertStringContainsString('1.500000 Tw 3.750000 Tc /F2 12.00 Tf <41> Tj', $pdf);
        self::assertStringContainsString('<41> <5A> <0061>', $pdf);
    }

    #[TestWith(['<ol><li><ol start="1000"><li>A</ol></ol>'])]
    #[TestWith(['<ol><li style="text-indent:-20px">ABC</ol>'])]
    #[TestWith(['<ol><li><p style="text-indent:-20px">ABC</p></ol>'])]
    #[TestWith(['<ol><li><ol><li style="letter-spacing:12px">ABC</ol></ol>'])]
    public function testRejectsOverlappingMarkersAndText(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('list indentation');
        Pdf::html($html);
    }

    #[TestWith(['<ol style="list-style-type:lower-alpha"><li>abc</ol>'])]
    #[TestWith(['<ol style="list-style-type:lower-latin"><li>abc</ol>'])]
    #[TestWith(['<ol type="a"><li>abc</ol>'])]
    #[TestWith(['<ol><li type="a">abc</ol>'])]
    public function testRejectsAuthorDefinitionsUsedByMarkers(string $body): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('author-defined counter styles');
        Pdf::html('<style>@counter-style lower-alpha {system:cyclic; symbols:"X"}'
            .'li::before {content:counter(list-item, lower-alpha)}</style>'.$body);
    }

    public function testOnlyTheWinningVisibleMarkerStyleNeedsMarkerSupport(): void
    {
        $rule = '@counter-style lower-alpha {system:cyclic; symbols:"X"}';
        $this->assertPdfPages($rule.'li::before {content:counter(list-item, lower-alpha)}',
            '<ol type="a"><li hidden>A<li style="list-style-type:none">B</ol>', ['XB']);
        self::assertSame(['a.'], $this->markers('<style media="screen">'.$rule.'</style><ol type="a"><li>A</ol>'));
    }

    public function testCustomPrefixCanUseTheWholeNumberPath(): void
    {
        $css = 'ol {list-style-type:none} li::before {content:counters(list-item,".") " "}';
        $this->assertPdfPages($css, '<ol reversed><li>A<ol start=3><li>B<li>C</ol><li>D</ol>', ['2 A2.3 B2.4 C1 D']);
    }

    #[TestWith(['<li>Orphan</li>'])]
    #[TestWith(['<div hidden><li>Orphan</li></div>'])]
    #[TestWith(['<ol start=2147483648><li>A</ol>'])]
    #[TestWith(['<ol><li value=-2147483649>A</ol>'])]
    #[TestWith(['<ol style="list-style-type:unknown"><li>A</ol>'])]
    #[TestWith(['<ol><li style="display:inline">A</ol>'])]
    #[TestWith(['<p style="display:list-item">A</p>'])]
    #[TestWith(['<style>@page {margin:0}</style><ol style="padding:0"><li>A</ol>'])]
    #[TestWith(['<style>@page {margin:0}</style><ol><li style="word-spacing:12px">A</ol>'])]
    #[TestWith(['<html lang="tr"><ol type="i" style="text-transform:uppercase"><li>A</ol></html>'])]
    public function testRejectsUnsupportedLists(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }
}
