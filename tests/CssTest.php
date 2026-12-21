<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class CssTest extends TestCase
{
    #[DataProvider('paginationCases')]
    public function testUpstreamPageGeometryAndContents(string $name, array $expected): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-page/basic-pagination-'.$name.'.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertEquals(new Paper(293, 293, 5), $pdf->paper);
        self::assertStringContainsString('/MediaBox [0 0 219.75 219.75]', $pdf->output());
        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $streams);
        self::assertCount(count($expected), $streams[1]);
        foreach ($expected as $index => $text) {
            $stream = $streams[1][$index];
            self::assertStringContainsString("/Artifact BMC\nq\n1.000000 1.000000 0.000000 rg\n", $stream);
            self::assertStringContainsString('3.75 3.75 212.25 212.25 re f', $stream);
            preg_match_all('/<([0-9a-f]*)> Tj/', $stream, $lines);
            self::assertSame($text, hex2bin(implode('', $lines[1])));
            if ($text !== '') {
                self::assertStringContainsString('3.75 205.50 Tm', $stream);
            }
        }
    }

    public static function paginationCases(): iterable
    {
        yield ['001-print', ['Page']];
        yield ['001-print-ref', ['Page']];
        yield ['002-print', ['Page one', 'Page two']];
        yield ['002-print-ref', ['Page one', 'Page two']];
        yield ['004-print', ['Page', '']];
        yield ['004-print-ref', ['Page']];
        yield ['005-print', ['', 'Page']];
    }

    public function testPageDeclarationsOverrideOnlyTheSpecifiedPaperDefaults(): void
    {
        $html = '<style>@page { size: 160px 100px !important } @page { size: 200px }</style>Test';
        $pdf = Pdf::html($html, new Paper(120, 90, 6));
        self::assertEquals(new Paper(160, 100, 6), $pdf->paper);
        self::assertStringContainsString('/MediaBox [0 0 120.00 75.00]', $pdf->output());
        self::assertStringContainsString('4.50 60.00 Tm', $pdf->output());
        self::assertEquals(new Paper(120, 90, 0), Pdf::html('<style>@page{margin:0}</style>Test', new Paper(120, 90, 6))->paper);
    }

    public function testDeclarationsCascadePerPropertyAcrossTheEntireDocument(): void
    {
        $html = '<style>#part { width: 48px; margin-left: 2px } p.note { margin-left: 9px !important }</style>'
            .'<p class="other note" id="part" style="margin-left: 1px; padding-left: 3px !important">123456</p>'
            .'<style>p { width: 120px } .note {margin-left: 5px !important} '
            .'p.note, div { margin-left: 10px !IMPORTANT; padding-left: 8px !important }</style>';
        $pages = $this->layout($html);
        self::assertSame(['12345', '6'], array_column($pages[0], 'text'));
        self::assertSame([13, 13], array_column($pages[0], 'leftPx'));
    }

    public function testBackgroundShorthandAndLonghandShareTheSamePriority(): void
    {
        $html = '<style>body {background: red; background-color: #3366CC !important}</style>'
            .'<body style="background: green">A<p style="break-before:page">B</p></body>';
        $pdf = Pdf::html($html)->output();
        self::assertSame(2, substr_count($pdf, "0.200000 0.400000 0.800000 rg\n"));
        self::assertSame(2, substr_count($pdf, "re f\nQ\nEMC\n/P "));
    }

    public function testInlinePrecedenceAndLaterDeclarationsCanCancelPageBreaks(): void
    {
        $html = '<style>p {break-before: page} #one {break-after: page}</style>'
            .'<p id="one" style="break-after:auto">A</p>'
            .'<p style="break-before:page; break-before: auto; break-after: page">B</p>'
            .'<p style="break-after: page">C</p>';
        $pages = $this->layout($html);
        self::assertCount(2, $pages);
        self::assertSame(['A', 'B'], array_column($pages[0], 'text'));
        self::assertSame(['C'], array_column($pages[1], 'text'));
    }

    public function testNestedWidthsRestoreTheParentAndSurvivePagination(): void
    {
        $html = '<div style="margin-left: 12px; padding-right: 12px">Start'
            .'<p style="padding-left: 24px; margin-right: 24px">one two three</p>1234567890</div>End';
        $pages = $this->layout($html, new Paper(120, 40, 0));
        self::assertSame([['Start', 'one'], ['two', 'three'], ['1234567890', 'End']],
            array_map(static fn (array $page) => array_column($page, 'text'), $pages));
        self::assertSame([12, 36, 36, 36, 12, 0], array_column(array_merge(...$pages), 'leftPx'));
        self::assertSame($pages[0][1]->paragraph, $pages[1][1]->paragraph);
    }

    public function testFixedAndMinimumHeightsReserveSpaceEvenWithoutText(): void
    {
        $html = '<div style="height: 27px">A</div><div style="min-height: 8px"></div>'
            .'<p>B</p><div style="min-height: 26px">C</div><p>D</p>';
        $pages = $this->layout($html, new Paper(120, 80, 0));
        self::assertSame([14, 49], array_column($pages[0], 'baselinePx'));
        self::assertSame([14, 40], array_column($pages[1], 'baselinePx'));
    }

    public function testTheFirstChildCanMoveASizedBlockToTheNextPage(): void
    {
        foreach (['height', 'min-height'] as $property) {
            $html = 'Intro<div style="'.$property.': 40px"><div><p style="break-before: page">Chapter</p></div></div>End';
            $pages = $this->layout($html);
            self::assertCount(2, $pages);
            self::assertSame(['Intro'], array_column($pages[0], 'text'));
            self::assertSame(['Chapter', 'End'], array_column($pages[1], 'text'));
            self::assertSame([14, 54], array_column($pages[1], 'baselinePx'));
        }
    }

    public function testAutomaticDimensionsCanReplaceFixedDimensions(): void
    {
        $html = "<style>p\f{\fwidth:48px; height:40px\f} p {width:auto; height:auto}</style><p>123456</p>End";
        $pages = $this->layout($html);
        self::assertSame(['123456', 'End'], array_column($pages[0], 'text'));
        self::assertSame([14, 34], array_column($pages[0], 'baselinePx'));
    }

    public function testMinimumHeightCountsContentOnBothSidesOfABreak(): void
    {
        $pages = $this->layout('<div style="min-height:60px">A<p style="break-before:page">B</p></div>End');
        self::assertSame(['A'], array_column($pages[0], 'text'));
        self::assertSame(['B', 'End'], array_column($pages[1], 'text'));
        self::assertSame([14, 54], array_column($pages[1], 'baselinePx'));
    }

    public function testCssCommentsAreNotTextOrMarkupAndSelectorsDoNotInsertWhitespace(): void
    {
        $html = '<style>/* <td> */ P { WIDTH: /* note */ 48PX }</style><p>12<span>34</span>56</p>';
        self::assertSame(['12345', '6'], array_column($this->layout($html)[0], 'text'));
    }

    public function testCommentsInCompoundSelectorsAreNotTreatedAsWhitespace(): void
    {
        $html = '<style>p/**/.note { width: 48px } p/*},*//**/./**/note/**/#item { margin-left: 4px }'
            .' p { width: 96px; margin-left: 0 }</style>'
            .'<p class=note id=item>123456</p><p>123456</p>';
        $pages = $this->layout($html);
        self::assertSame(['12345', '6', '123456'], array_column($pages[0], 'text'));
        self::assertSame([4, 4, 0], array_column($pages[0], 'leftPx'));
    }

    #[DataProvider('unsupportedStyles')]
    public function testUnsupportedStylesFailRatherThanChangingTheOutputSilently(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html, new Paper(120, 80, 0));
    }

    public static function unsupportedStyles(): iterable
    {
        yield ['<style>.missing { display: none }</style>Text'];
        yield ['<style>p { width: 20%; width: 40px }</style>Text'];
        yield ['<style>@media print { p { width: 40px } }</style>Text'];
        yield ['<style>p { width: 40px } junk</style>Text'];
        yield ['<style>p { height: 2px }</style><p>Text</p>'];
        yield ['<style>p { width: 40px }</style><td>Text</td>'];
        yield ['<style>p { width: 40px }'];
        yield ['<style>p, { width: 40px }</style>Text'];
        yield ['<style>div > p { width: 40px }</style>Text'];
        yield ['<style>p/**/ .note { width: 48px }</style>Text'];
        yield ['<style>p /**/.note { width: 48px }</style>Text'];
        yield ['<style>d/**/iv { width: 48px }</style>Text'];
        yield ['<style>.no/**/te { width: 48px }</style>Text'];
        yield ['<style>#/**/item { width: 48px }</style>Text'];
        yield ['<style>p { wid/**/th: 48px }</style>Text'];
        yield ['<p style="width: 48/**/px">Text</p>'];
        yield ['<style>.note { width: 40px }</style><span class=note>Text</span>'];
        yield ['<style>@page { size: 90px 70px; margin: 35px }</style>Text'];
        yield ['<style>@page { width: 20px }</style>Text'];
        yield ['<style>body { background: url(test.png) }</style>Text'];
        yield ['<style>p { margin-left: 5px !urgent }</style>Text'];
        yield ['<div style="height: 81px"></div>'];
        yield ['<div style="min-height: -1px"></div>'];
        yield ['<div style="width: 9px">Text</div>'];
        yield ['<div style="width: 120px; padding-left: 1px">Text</div>'];
        yield ['<div style="width: 48px"><p style="width: 49px">Text</p></div>'];
        yield ['<div style="height: 20px">A<br>B</div>'];
        yield ['<div style="height: 80px">A<p style="break-before:page">B</p></div>'];
        yield ['<style>@page {size: 19201px}</style>Text'];
        yield ['<style>body {background: #ff0}</style>Text'];
        yield ['<style>p {background-color: red}</style><p>Text</p>'];
    }

    private function layout(string $html, Paper $paper = new Paper(120, 80, 0)): array
    {
        return iterator_to_array(TextLayout::pages(Flow::read($html), $paper));
    }
}
