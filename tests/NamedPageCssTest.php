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
            self::assertSame(['page' => $name], $styles->properties($element, new Paper()));
        }
        self::assertNull($styles->pageName($document->querySelector('head')));
    }

    public function testImportanceThenNameThenFirstCountThenSourceOrderDecideEachProperty(): void
    {
        $styles = $this->styles('@PAGE/**/Report { size: 240px 360px; margin: 8px }'
            .'@page Report/**/:FIRST:first { margin-left: 12px; margin-right: 13px }'
            .'@page Report:first:first { margin-left: 14px }'
            .'@page Report:first { margin-left: 16px; margin-top: 17px !important }'
            .'@page:first:first:first { size: 180px; margin: 18px; margin-top: 19px !important }'
            .'@page { margin: 20px; margin-right: 21px !important }');

        self::assertEquals(new Paper(240, 360, 0, 17, 21, 8, 14), $styles->paperFor('Report', true));
        self::assertEquals(new Paper(240, 360, 0, 8, 21, 8, 8), $styles->paperFor('Report', false));
        self::assertEquals(new Paper(180, 180, 0, 19, 21, 18, 18), $styles->paperFor('report', true));
        self::assertEquals(new Paper(200, 300, 0, 20, 21, 20, 20), $styles->paperFor('', false));
    }

    public function testSelectorListsUseTheMostSpecificMatchForEachSheet(): void
    {
        $styles = $this->styles('@page Report:first, :first, _Notes, -End2, none { margin: 10% }'
            .'@page Report { margin: 4px } @page :first { margin: 2px }'
            .'@page auto, AUTO:first { size: 1px !important }');

        $percent = new Paper(200, 300, 0, 30, 20, 30, 20);
        self::assertEquals($percent, $styles->paperFor('Report', true));
        self::assertEquals(new Paper(200, 300, 4), $styles->paperFor('Report', false));
        self::assertEquals(new Paper(200, 300, 2), $styles->paperFor('', true));
        foreach (['_Notes', '-End2', 'none'] as $name) {
            self::assertEquals($percent, $styles->paperFor($name, false));
            self::assertEquals($percent, $styles->paperFor($name, true));
        }
        self::assertSame($styles->paperFor('', false), $styles->paperFor('auto', false));
        self::assertSame($styles->paperFor('', true), $styles->paperFor('AUTO', true));
    }

    public function testOnlyWinningFirstRulesDistinguishCachedPapers(): void
    {
        $styles = $this->styles('@page :first { size: 120px } @page Report { size: 160px }'
            .'@page Cover:first { margin: 10px }');

        self::assertFalse($styles->hasFirstPageRules('Report'));
        self::assertTrue($styles->hasFirstPageRules('Cover'));
        self::assertTrue($styles->hasFirstPageRules(''));
        self::assertTrue($styles->hasFirstPageRules('Unknown'));
        self::assertSame($styles->paperFor('Report', true), $styles->paperFor('Report', false));
        self::assertSame($styles->paperFor('Cover', true), $styles->paperFor('Cover', true));
        self::assertSame($styles->paperFor('', false), $styles->paperFor('Cover', false));
        self::assertSame($styles->paperFor('', true), $styles->paperFor('Unknown', true));
        self::assertSame($styles->paperFor('', false), $styles->paperFor('Other', false));
    }

    public function testOnlyTheRequestedNameAndSheetResolveLengths(): void
    {
        $styles = $this->styles('@page { margin: 60% } @page Report { margin: 1em }'
            .'@page Report:first { margin: 0.1em } @page Cover:first { margin: 0 }'
            .'@page Unused { size: 1px } html { font-size: 12px }');

        self::assertTrue($styles->hasFirstPageRules('Report'));
        self::assertEquals(new Paper(200, 300, 12), $styles->paperFor('Report', false));
        self::assertEquals(new Paper(200, 300, 0), $styles->paperFor('Cover', true));
        $this->expectException(InvalidArgumentException::class);
        $styles->paperFor('Report', true);
    }

    public function testLosingNamedRulesReuseTheGenericPaper(): void
    {
        $styles = $this->styles('@page { margin: 5px !important }'
            .'@page Report { margin: 10px } @page Cover:first { margin: 12px }');

        $paper = $styles->paperFor('', false);
        self::assertFalse($styles->hasFirstPageRules('Cover'));
        self::assertSame($paper, $styles->paperFor('Cover', true));
        self::assertSame($paper, $styles->paperFor('Report', false));
    }

    public function testSizeDependentMediaSuppressOnlySizeAndScreenRulesDoNotApply(): void
    {
        $styles = $this->styles('@media print { @page Report { size: 400px 600px } }'
            .'@media (width: 200px) { @media print { @page Report:first { size: 50px !important; margin: 5% } } }'
            .'@media screen { @page Report { margin: 60% !important } @page Other:first { size: 40px } }');

        self::assertEquals(new Paper(400, 600, 0, 30, 20, 30, 20), $styles->paperFor('Report', true));
        self::assertEquals(new Paper(400, 600, 0), $styles->paperFor('Report', false));
        self::assertFalse($styles->hasFirstPageRules('Other'));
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
        $paper = $styles->paperFor('Wide', true);
        self::assertSame(['page' => 'Wide', 'height' => 2, 'width' => 20, 'border' => [4, 'ff0000']],
            $styles->properties($element, $paper));
        self::assertSame([1, 'ff0000'], $styles->properties($element, new Paper(100, 100, 0))['border']);
    }

    #[DataProvider('invalidRules')]
    public function testInvalidRulesFailEvenInInactiveMedia(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->styles('@media screen { '.$rule.' }');
    }

    public static function invalidRules(): iterable
    {
        foreach (['1Page', '-1', '-', 'A.B', 'A B', 'A/**/B', 'é', '"Report"', 'inherit', 'INITIAL',
            'unset', 'revert', 'Revert-layer', 'Default'] as $name) {
            yield ['@page '.$name.' { margin: 0 }'];
            yield ['p { page: '.$name.' }'];
        }
        foreach (['@pageReport', '@page-Report', '@page Report :first', '@page :first :first',
            '@page Report: first', '@page Report:fi/**/rst', '@page Report:verso', '@page Report,',
            '@page ,Report', '@page Report,,Cover', '@page Report, :recto'] as $selector) {
            yield [$selector.' { margin: 0 }'];
        }
        yield ['@page auto { page: Report }'];
        yield ['@page Report { display: none }'];
        yield ['@page Report { @top-left { margin: 0 } }'];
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
