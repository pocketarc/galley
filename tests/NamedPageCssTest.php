<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\HTMLDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Paper;

final class NamedPageCssTest extends TestCase
{
    public function testEscapedPageNamesKeepTheirCaseAndPunctuation(): void
    {
        $styles = $this->styles('@page \52 eport\:left:first, \30, a\,b { margin: 5px }'
            .'@page Report:left { margin: 10px } @page \72 eport\:left { margin: 15px }'
            .'@page \41 uto { margin: 20px } @page \7ae0:left { margin: 25px }');
        self::assertEquals(new Paper(200, 300, 5), $styles->paperFor('Report:left', 0));
        self::assertEquals(new Paper(200, 300, 0), $styles->paperFor('Report:left', 1));
        self::assertEquals(new Paper(200, 300, 10), $styles->paperFor('Report', 1));
        self::assertEquals(new Paper(200, 300, 15), $styles->paperFor('report:left', 1));
        self::assertEquals(new Paper(200, 300, 5), $styles->paperFor('0', 1));
        self::assertEquals(new Paper(200, 300, 5), $styles->paperFor('a,b', 1));
        self::assertEquals(new Paper(200, 300, 0), $styles->paperFor('Auto', 1));
        self::assertEquals(new Paper(200, 300, 25), $styles->paperFor('章', 1));
    }

    public function testPageNamesFollowTheElementCascadeAndPreserveCase(): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><style>'
            .':root { PAGE: _Root2 } body { page: -Body } div { page: none }'
            .'p { page: Fallback } #report { page: Report_2-A !important }'
            .'</style><div><p id="report" style="page: report_2-a"></p>'
            .'<p id="reset" style="page: AuTo"></p><div id="custom" style="page: --Part"></div></div>');
        $styles = new Stylesheet($document, new Paper());

        foreach (['html' => '_Root2', 'body' => '-Body', 'div' => 'none', '#report' => 'Report_2-A',
            '#reset' => null, '#custom' => '--Part'] as $selector => $name) {
            $element = $document->querySelector($selector);
            self::assertSame($name, $styles->pageName($element));
            self::assertSame(['page' => $name, 'color' => '000000'], $styles->properties($element, new Paper()));
        }
        self::assertNull($styles->pageName($document->querySelector('head')));
    }

    public function testPageInheritsTheComputedValueFromTheImmediateParent(): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><style>'
            .'html{page:inherit}body{page:Report}section{page:\49 nherit}div{page:auto}p{page:INHERIT}'
            .'</style><section><p id="direct">A</p><div><p id="nested">B</p></div></section>');
        $styles = new Stylesheet($document, new Paper());

        foreach (['html' => null, 'section' => 'Report', '#direct' => 'Report', '#nested' => null] as $selector => $name) {
            $element = $document->querySelector($selector);
            self::assertSame($name, $styles->pageName($element));
            self::assertSame($name, $styles->properties($element, new Paper())['page']);
        }
    }

    public function testImportanceThenNameThenFirstCountThenSourceOrderDecideEachProperty(): void
    {
        $styles = $this->styles('@PAGE/**/Report { size: 240px 360px; margin: 8px }'
            .'@page Report/**/:FIRST:first { margin-left: 12px; margin-right: 13px }'
            .'@page Report:first:first { margin-left: 14px }'
            .'@page Report:first { margin-left: 16px; margin-top: 17px !important }'
            .'@page:first:first:first { size: 180px; margin: 18px; margin-top: 19px !important }'
            .'@page { margin: 20px; margin-right: 21px !important }');

        self::assertEquals(new Paper(240, 360, 0, 17, 21, 8, 14), $styles->paperFor('Report', 0));
        self::assertEquals(new Paper(240, 360, 0, 8, 21, 8, 8), $styles->paperFor('Report', 1));
        self::assertEquals(new Paper(180, 180, 0, 19, 21, 18, 18), $styles->paperFor('report', 0));
        self::assertEquals(new Paper(200, 300, 0, 20, 21, 20, 20), $styles->paperFor('', 1));
    }

    public function testPageNamesKeepTheirCaseAndSpelling(): void
    {
        $styles = $this->styles('@page État, -章2 { margin: 5px } @page état { margin: 10px }'
            .'@page -章2:left { margin: 15px } @page --📄 { margin: 20px }');
        foreach (['État' => 5, 'état' => 10, '-章2' => 15, '--📄' => 20, "E\u{301}tat" => 0] as $name => $margin) {
            self::assertEquals(new Paper(200, 300, $margin), $styles->paperFor($name, 1));
        }
        self::assertEquals(new Paper(200, 300, 5), $styles->paperFor('-章2', 0));
    }

    public function testNamesOutrankFirstAndFirstOutranksRepeatedSides(): void
    {
        $styles = $this->styles('@page Report:right:first { margin: 2px }'
            .'@page Report:first { margin: 4px }'
            .'@page Report, Notes { margin: 6px }'
            .'@page :first { margin: 8px }'
            .'@page :right:right:right { margin: 10px }'
            .'@page :left { margin: 12px }');

        self::assertEquals(new Paper(200, 300, 2), $styles->paperFor('Report', 0));
        self::assertEquals(new Paper(200, 300, 6), $styles->paperFor('Report', 1));
        self::assertEquals(new Paper(200, 300, 6), $styles->paperFor('Report', 2));
        self::assertEquals(new Paper(200, 300, 6), $styles->paperFor('Notes', 0));
        self::assertEquals(new Paper(200, 300, 8), $styles->paperFor('', 0));
        self::assertEquals(new Paper(200, 300, 12), $styles->paperFor('', 1));
        self::assertEquals(new Paper(200, 300, 10), $styles->paperFor('', 2));
    }

    public function testImportantSideRulesOutrankFirstAndBreakTiesByRepetitionThenSourceOrder(): void
    {
        $styles = $this->styles('@page :right:right { margin: 10px !important }'
            .'@page :RIGHT:right { margin-left: 14px !important }'
            .'@page :right { margin: 8px !important }'
            .'@page Report:first:right { margin: 4px }');

        $right = $styles->paperFor('Report', 0);
        self::assertEquals(new Paper(200, 300, 0, 10, 10, 10, 14), $right);
        self::assertEquals(new Paper(200, 300, 0), $styles->paperFor('Report', 1));
        self::assertSame($right, $styles->paperFor('Report', 2));
        self::assertSame($right, $styles->paperFor('', 0));
    }

    public function testSelectorListsUseTheMostSpecificMatchForEachSheet(): void
    {
        $styles = $this->styles('@page Report:first, :first, _Notes, -End2, none { margin: 10% }'
            .'@page Report { margin: 4px } @page :first { margin: 2px }'
            .'@page auto, AUTO:first { size: 1px !important }');

        $percent = new Paper(200, 300, 0, 30, 20, 30, 20);
        self::assertEquals($percent, $styles->paperFor('Report', 0));
        self::assertEquals(new Paper(200, 300, 4), $styles->paperFor('Report', 1));
        self::assertEquals(new Paper(200, 300, 2), $styles->paperFor('', 0));
        foreach (['_Notes', '-End2', 'none'] as $name) {
            self::assertEquals($percent, $styles->paperFor($name, 1));
            self::assertEquals($percent, $styles->paperFor($name, 0));
        }
        self::assertSame($styles->paperFor('', 1), $styles->paperFor('auto', 1));
        self::assertSame($styles->paperFor('', 0), $styles->paperFor('AUTO', 0));
    }

    public function testAListOfNamesAndSidesUsesOnlyTheMatchingSelectors(): void
    {
        $styles = $this->styles('@page Report, :right { margin: 12px }'
            .'@page :right { margin-left: 8px }');

        foreach ([0, 1, 2] as $index) {
            self::assertEquals(new Paper(200, 300, 12), $styles->paperFor('Report', $index));
        }
        self::assertEquals(new Paper(200, 300, 0), $styles->paperFor('', 1));
        self::assertEquals(new Paper(200, 300, 0, 12, 12, 12, 8), $styles->paperFor('', 2));
    }

    public function testFirstRightWidthAppliesOnlyToTheNamedFirstSheet(): void
    {
        $styles = $this->styles('@page { width: 160px } @page Report:first:right { width: auto }');

        $general = $styles->paperFor('', 0);
        self::assertEquals(new Paper(160, 300, 0), $general);
        self::assertEquals(new Paper(200, 300, 0), $styles->paperFor('Report', 0));
        self::assertSame($general, $styles->paperFor('Report', 2));
    }

    public function testTheDefaultFirstPageIgnoresLeftPageRules(): void
    {
        $styles = $this->styles('@page :left:right { height: 20px }'
            .'@page :first:left { margin: 12px } @page Report:left:first { size: 100px }');

        $paper = $styles->paperFor('', 0);
        self::assertEquals(new Paper(200, 300, 0), $paper);
        foreach ([0, 1, 2] as $index) {
            self::assertSame($paper, $styles->paperFor('Report', $index));
        }
    }

    public function testOnlyWinningFirstRulesDistinguishCachedPapers(): void
    {
        $styles = $this->styles('@page :first { size: 120px } @page Report { size: 160px }'
            .'@page Cover:first { margin: 10px }');

        self::assertEquals(new Paper(120, 120, 0), $styles->paperFor('', 0));
        self::assertEquals(new Paper(120, 120, 10), $styles->paperFor('Cover', 0));
        self::assertSame($styles->paperFor('Report', 0), $styles->paperFor('Report', 1));
        self::assertSame($styles->paperFor('Cover', 0), $styles->paperFor('Cover', 0));
        self::assertSame($styles->paperFor('', 1), $styles->paperFor('Cover', 1));
        self::assertSame($styles->paperFor('', 0), $styles->paperFor('Unknown', 0));
        self::assertSame($styles->paperFor('', 1), $styles->paperFor('Other', 1));
    }

    public function testFirstSheetAndEachSideHaveSeparateCachedPapers(): void
    {
        $styles = $this->styles('@page :left { size: 240px 360px }'
            .'@page :right { size: 400px 600px }'
            .'@page Report:first { margin: 5% }');

        $right = $styles->paperFor('Report', 2);
        $left = $styles->paperFor('Report', 1);
        $first = $styles->paperFor('Report', 0);
        self::assertEquals(new Paper(400, 600, 0), $right);
        self::assertEquals(new Paper(240, 360, 0), $left);
        self::assertEquals(new Paper(400, 600, 0, 30, 20, 30, 20), $first);
        self::assertSame($right, $styles->paperFor('', 0));
        self::assertSame($left, $styles->paperFor('Report', 3));
        self::assertSame($right, $styles->paperFor('Report', 4));
        self::assertSame($first, $styles->paperFor('Report', 0));
    }

    #[DataProvider('invalidSheetDimensions')]
    public function testOnlyTheRequestedSheetResolvesInvalidDimensions(string $css, int $invalidIndex): void
    {
        $styles = $this->styles($css);

        foreach ([0, 1, 2] as $index) {
            if ($index !== $invalidIndex) {
                self::assertEquals(new Paper(200, 300, 0), $styles->paperFor('', $index));
            }
        }
        $this->expectException(InvalidArgumentException::class);
        $styles->paperFor('', $invalidIndex);
    }

    public static function invalidSheetDimensions(): iterable
    {
        yield ['@page :first:right { size: 20px; margin: 12px }', 0];
        yield ['@page :left { size: 20px; margin: 12px }', 1];
        yield ['@page :right { size: 20px; margin: 12px } @page :first { size: 200px 300px; margin: 0 }', 2];
    }

    public function testGalleySelectsTheSheetBeforeResolvingPercentagesOnNamedPages(): void
    {
        $styles = $this->styles('@page { margin: .1%; padding: 10% }'
            .'@page Report { size: 205px 105px } @page Report:first { size: 105px 205px }');

        self::assertEquals(new Paper(105, 205, 0, paddingTopPx: 21, paddingRightPx: 11,
            paddingBottomPx: 21, paddingLeftPx: 11), $styles->paperFor('Report', 0));
        self::assertEquals(new Paper(205, 105, 0, paddingTopPx: 11, paddingRightPx: 21,
            paddingBottomPx: 11, paddingLeftPx: 21), $styles->paperFor('Report', 1));
    }

    public function testOnlyTheRequestedNameAndSheetResolveLengths(): void
    {
        $styles = $this->styles('@page { margin: 60% } @page Report { margin: 1em }'
            .'@page Report:first { margin: 50.1% } @page Cover:first { margin: 0 }'
            .'@page Unused { size: 1px } html { font-size: 12px }');

        self::assertEquals(new Paper(200, 300, 12), $styles->paperFor('Report', 1));
        self::assertEquals(new Paper(200, 300, 0), $styles->paperFor('Cover', 0));
        $this->expectException(InvalidArgumentException::class);
        $styles->paperFor('Report', 0);
    }

    public function testLosingNamedRulesReuseTheGenericPaper(): void
    {
        $styles = $this->styles('@page { margin: 5px !important }'
            .'@page Report { margin: 10px } @page Cover:first { margin: 12px }');

        $paper = $styles->paperFor('', 1);
        self::assertSame($paper, $styles->paperFor('Cover', 0));
        self::assertSame($paper, $styles->paperFor('Report', 1));
    }

    public function testSizeDependentMediaSuppressOnlySizeAndScreenRulesDoNotApply(): void
    {
        $styles = $this->styles('@media print { @page Report { size: 400px 600px } }'
            .'@media (width: 200px) { @media print { @page Report:first { size: 50px !important; margin: 5% } } }'
            .'@media screen { @page Report { margin: 60% !important } @page Other:first { size: 40px } }');

        self::assertEquals(new Paper(400, 600, 0, 30, 20, 30, 20), $styles->paperFor('Report', 0));
        self::assertEquals(new Paper(400, 600, 0), $styles->paperFor('Report', 1));
        self::assertSame($styles->paperFor('', 0), $styles->paperFor('Other', 0));
    }

    public function testWidthMediaQueriesSuppressSideSizesButKeepMargins(): void
    {
        $styles = $this->styles('@media print { @page :right { size: 400px 600px } }'
            .'@media (width: 200px) { @page :right { size: 100px } }'
            .'@media (width: 200px) { @page :first:right { size: 50px !important }'
            .'@page :right { margin: 5% } @page :left { size: 80px; margin: 10px } }');

        self::assertEquals(new Paper(400, 600, 0, 30, 20, 30, 20), $styles->paperFor('', 0));
        self::assertEquals(new Paper(200, 300, 10), $styles->paperFor('', 1));
        self::assertSame($styles->paperFor('', 0), $styles->paperFor('', 2));
    }

    public function testSpaceReservationUsesRawWinningLengthsBeforeViewportResolution(): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><style>'
            .'@page Wide:first { size: 420px 220px; margin: 10px }'
            .'#empty { height: auto !important; min-height: 0vh; border: 0vw solid red }'
            .'</style><div id="empty" style="height: 10px; width: 1vw"></div>'
            .'<p style="page: Wide; height: 1vh; width: 5vw; border: 1vw solid red"></p>'
            .'<div id="height" style="height: 1vh"></div><div id="min" style="min-height: 1vw"></div>'
            .'<div id="border" style="border: 1vh solid blue"></div>');
        $styles = new Stylesheet($document, new Paper(101, 103, 0));

        self::assertFalse($styles->reservesSpace($document->querySelector('#empty')));
        foreach (['#height', '#min', '#border'] as $selector) {
            self::assertTrue($styles->reservesSpace($document->querySelector($selector)));
        }
        $element = $document->querySelector('p');
        self::assertSame('Wide', $styles->pageName($element));
        $paper = $styles->paperFor('Wide', 0);
        $expected = static fn (int $unit) => [
            'page' => 'Wide', 'height' => 2, 'width' => 5 * $unit,
            'border-top-width' => $unit, 'border-right-width' => $unit,
            'border-bottom-width' => $unit, 'border-left-width' => $unit,
            'border-top-style' => 'solid', 'border-right-style' => 'solid',
            'border-bottom-style' => 'solid', 'border-left-style' => 'solid',
            'border-top-color' => 'ff0000', 'border-right-color' => 'ff0000',
            'border-bottom-color' => 'ff0000', 'border-left-color' => 'ff0000', 'color' => '000000',
        ];
        self::assertSame($expected(4), $styles->properties($element, $paper));
        self::assertSame($expected(1), $styles->properties($element, new Paper(100, 200, 0)));
    }

    #[DataProvider('invalidRules')]
    public function testInvalidRulesFailEvenInInactiveMedia(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->styles('@media screen { '.$rule.' }');
    }

    public static function invalidRules(): iterable
    {
        foreach (['1Page', '-1', '-', 'A.B', 'A B', 'A/**/B', "é\u{a0}B", "A\u{202e}", '"Report"',
            'Default', '\64 efault', 'a\ b c'] as $name) {
            yield ['@page '.$name.' { margin: 0 }'];
            yield ['p { page: '.$name.' }'];
        }
        foreach (['INITIAL', 'inherit', '\49 nherit', 'unset', 'in\69 tial', 'revert', 'Revert-layer'] as $keyword) {
            yield ['@page '.$keyword.' { margin: 0 }'];
        }
        foreach (['@pageReport', '@page-Report', '@page Report :first', '@page :first :first',
            '@page Report: first', '@page Report:fi/**/rst', '@page Report:verso', '@page Report,',
            '@page ,Report', '@page Report,,Cover', '@page Report, :recto'] as $selector) {
            yield [$selector.' { margin: 0 }'];
        }
        yield ['@page auto { page: Report }'];
        yield ['@page Report { display: grid }'];
        yield ['@page Report { @top-left { margin: 1vvw } }'];
        yield ['p { page: Report, Cover }'];
    }

    public function testUnsupportedElementsRejectPage(): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><span style="page: Report"></span>');
        $this->expectException(InvalidArgumentException::class);
        new Stylesheet($document, new Paper());
    }

    private function styles(string $css): Stylesheet
    {
        $document = HTMLDocument::createFromString('<!doctype html><style>'.$css.'</style>', overrideEncoding: 'UTF-8');

        return new Stylesheet($document, new Paper(200, 300, 0));
    }
}
