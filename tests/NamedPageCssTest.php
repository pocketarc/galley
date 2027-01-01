<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\HTMLDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\FirstPageHeight;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\PageGeometry;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Html\FirstPageResolver;
use PocketArc\Galley\Html\HeightResolver;
use PocketArc\Galley\Html\ViewportValidator;
use PocketArc\Galley\Paper;
use WeakMap;
use WeakReference;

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
            self::assertSame(['page' => $name, 'color' => '000000'], $styles->properties($element, new Paper()));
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

        self::assertEquals(new Paper(240, 360, 0, 17, 21, 8, 14), $styles->paperFor('Report', 0));
        self::assertEquals(new Paper(240, 360, 0, 8, 21, 8, 8), $styles->paperFor('Report', 1));
        self::assertEquals(new Paper(180, 180, 0, 19, 21, 18, 18), $styles->paperFor('report', 0));
        self::assertEquals(new Paper(200, 300, 0, 20, 21, 20, 20), $styles->paperFor('', 1));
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

    public function testContradictorySidesAndFirstLeftNeverAffectThePaper(): void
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

    public function testOnlyTheRequestedNameAndSheetResolveLengths(): void
    {
        $styles = $this->styles('@page { margin: 60% } @page Report { margin: 1em }'
            .'@page Report:first { margin: 0.1em } @page Cover:first { margin: 0 }'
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

    #[TestWith([1, '1%', 100])]
    #[TestWith([10001, '99.999999%', 10001])]
    public function testNestedPercentagesKeepAPositiveBoundWithinTheInitialHeight(
        int $height, string $percentage, int $padding,
    ): void {
        $error = new InvalidArgumentException();
        $parent = new FirstPageHeight($height, deferredError: $error);
        $style = ['height' => Length::parse($percentage, percentage: true), 'box-sizing' => 'border-box'];
        $inset = ['height' => Length::parse('100%', percentage: true), 'box-sizing' => 'border-box', 'padding-top' => $padding];
        for ($depth = 0; $depth < 84; ++$depth) {
            $parent = FirstPageHeight::forBlock($style, $parent, [], false);
            self::assertSame($error, $parent->deferredError);
            $child = FirstPageHeight::forBlock($inset, $parent, [], false);
            self::assertSame(0, $child->height);
            self::assertNull($child->deferredError);
        }
    }

    public function testCombinedViewportTermsCanExceedTheLimitForOneTerm(): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><style>div {height:5000px;box-sizing:border-box;'
            .'border-top:solid calc(100vmin + 100vmax - 100vh + 100vw - 19200px)}</style><div></div>');
        $paper = new Paper(12000, 100, 0);
        $styles = new Stylesheet($document, $paper);
        $div = $document->querySelector('div');
        [$height] = new FirstPageResolver($styles)->firstPageContext($div, null);
        self::assertSame(4800, $styles->properties($div, $paper)['border-top-width']);
        self::assertSame(200, $height('')->height);
    }

    public function testPercentageHeightsReuseBothSheetsForTheSameParent(): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><style>@page Label {size:120px 100px}'
            .'div {height:10vh;box-sizing:border-box;padding-block:4px;border-top:solid calc(10vw - 10px)}'
            .'section {height:100%}</style><div><section></section></div>');
        $styles = new Stylesheet($document, new Paper(120, 120, 0));
        $resolver = new FirstPageResolver($styles);
        [$parent] = $resolver->firstPageContext($document->querySelector('div'), null);
        [$height] = $resolver->firstPageContext($document->querySelector('section'), $parent);
        $candidate = $height('Label');
        $replacement = $height('');
        self::assertSame([0, 2], [$candidate->height, $replacement->height]);
        self::assertSame($candidate, $height('Label'));
        self::assertSame($replacement, $height(''));
    }

    public function testEmptySiblingsShareTheDecisionForEachPairOfSheets(): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><style>@page Label {size:120px 100px}'
            .'@page Narrow {size:100px} div {height:10vh;box-sizing:border-box;padding-block:4px;'
            .'border-top:solid calc(10vw - 10px)} p {min-height:100%}</style><div>'.str_repeat('<p></p>', 64).'</div>');
        $styles = new Stylesheet($document, new Paper(120, 120, 0));
        $resolver = new FirstPageResolver($styles);
        [$parent] = $resolver->firstPageContext($document->querySelector('div'), null);
        $calls = [];
        $height = new HeightResolver($parent->axes, static function (string $name) use ($parent, &$calls): FirstPageHeight {
            $calls[] = $name;

            return $parent($name);
        });
        $first = $document->querySelector('p');
        self::assertFalse($resolver->reservesSpace($first, parentHeight: $height, pageName: 'Label'));
        $calls = [];
        foreach ($document->querySelectorAll('p') as $child) {
            self::assertFalse($resolver->reservesSpace($child, parentHeight: $height, pageName: 'Label', firstPage: ''));
        }
        self::assertSame(['Label', ''], $calls);
        self::assertTrue($resolver->reservesSpace($first, parentHeight: $height, pageName: 'Label', firstPage: 'Narrow'));
        self::assertFalse($resolver->reservesSpace($first, parentHeight: $height, pageName: 'Label', firstPage: ''));
    }

    #[TestWith([['101px'], true])]
    #[TestWith([['101px', '101px'], true])]
    #[TestWith([['101px', '103px', '107px'], true])]
    #[TestWith([['110px', '110px'], true, '5vw + 5vw - 10px'])]
    #[TestWith([['160px', '160px'], false])]
    #[TestWith([['160px', '180px', '200px'], false])]
    public function testNestedBlocksReuseEachCandidateHeightAndTheReplacement(
        array $widths, bool $fractional, string $border = '10vw - 10px',
    ): void {
        $pages = '';
        $calls = ['' => 0];
        foreach ($widths as $index => $width) {
            $pages .= '@page Cover'.$index.' {size:'.$width.' 100px}';
            $calls['Cover'.$index] = 0;
        }
        $insets = $fractional ? 'padding-block:7px;border-top:solid calc('.$border.')'
            : 'padding-block:5vw;border-top:solid calc(5vw - 10px)';
        $document = HTMLDocument::createFromString('<!doctype html><style>'.$pages
            .'section {height:16px;box-sizing:border-box;'.$insets.'}'
            .'div, p {height:100%}</style><section>'.str_repeat('<div>', 32).'<p></p>'.str_repeat('</div>', 32).'</section>');
        $styles = new Stylesheet($document, new Paper(120, 100, 0));
        $resolver = new FirstPageResolver($styles);
        [$height] = $resolver->firstPageContext($document->querySelector('section'), null);
        $heights = [];
        foreach ($document->querySelectorAll('div') as $block) {
            $parent = new HeightResolver($height->axes, static function (string $name) use ($height, &$calls): FirstPageHeight {
                ++$calls[$name];

                return $height->upperBound($name);
            }, $height->viewportValidators);
            [$height] = $resolver->firstPageContext($block, $parent);
            $heights[] = $height;
        }
        $child = $document->querySelector('p');
        foreach ([null, ''] as $first) {
            foreach (array_reverse($heights) as $index => $parentHeight) {
                self::assertFalse($resolver->reservesSpace($child, parentHeight: $parentHeight,
                    pageName: 'Cover'.($index % count($widths)), firstPage: $first));
            }
        }
        self::assertSame(32, $calls['']);
        foreach ($widths as $index => $width) {
            $firstUse = array_search($width, $widths, true) === $index;
            self::assertSame($firstUse ? 32 - $index : 0, $calls['Cover'.$index]);
        }
        if ($fractional) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('whole number of pixels');
            $height('Cover0');
        } else {
            self::assertSame(0, $height('Cover0')->height);
        }
    }

    #[TestWith(['5vw - 5vw + 10vh - 9px', '10vh - 10px'])]
    #[TestWith(['10vh - 9px', '5vw - 5vw'])]
    #[TestWith(['5vw - 5vw + 1px', '5vi - 5vw'])]
    public function testSheetsSharingAHeightValidateTheirOwnBorderTerms(string $outer, string $inner): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><style>'
            .'@page Bad {size:110px 100px} @page Good {size:140px 100px}'
            .'section {height:16px;box-sizing:border-box;padding-block:7px;border-top:solid calc('.$outer.')}'
            .'div {height:100%;box-sizing:border-box;border-bottom:solid calc('.$inner.')}'
            .'p {height:100%;box-sizing:border-box;padding-top:1px}</style><section><div><p></p></div></section>');
        $resolver = new FirstPageResolver(new Stylesheet($document, new Paper(120, 100, 0)));
        [$parent] = $resolver->firstPageContext($document->querySelector('section'), null);
        [$height] = $resolver->firstPageContext($document->querySelector('div'), $parent);
        [$empty] = $resolver->firstPageContext($document->querySelector('p'), $height);
        $shared = $height('');
        self::assertSame(1, $shared->height);
        self::assertSame(0, $empty('Bad')->height);
        foreach (['Bad', 'Good', 'Bad', ''] as $name) {
            self::assertSame($shared, $height->upperBound($name));
            if ($name !== 'Bad') {
                self::assertSame($shared, $height($name));
                continue;
            }
            try {
                $height($name);
                self::fail();
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('whole number of pixels', $error->getMessage());
            }
        }
    }

    #[TestWith(['110px 100px', '110px 140px', '5vw - 5vw'])]
    #[TestWith(['100px 110px', '140px 110px', '5vh - 5vh'])]
    public function testUnrelatedDimensionsDoNotRepeatBorderValidation(string $a, string $b, string $width): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><style>'
            .'@page A {size:'.$a.'} @page B {size:'.$b.'}'
            .'section {height:16px} div {height:100%;box-sizing:border-box;border-top:solid calc('.$width.')}'
            .'</style><section>'.str_repeat('<div>', 32).str_repeat('</div>', 32).'</section>');
        $resolver = new FirstPageResolver(new Stylesheet($document, new Paper(120, 120, 0)));
        [$height] = $resolver->firstPageContext($document->querySelector('section'), null);
        foreach ($document->querySelectorAll('div') as $block) {
            [$height] = $resolver->firstPageContext($block, $height);
        }
        $errors = [];
        foreach (['A', 'B'] as $name) {
            try {
                $height($name);
                self::fail();
            } catch (InvalidArgumentException $error) {
                $errors[] = $error;
            }
            self::assertSame(16, $height('')->height);
        }
        self::assertSame($errors[0], $errors[1]);
    }

    #[TestWith([1])]
    #[TestWith([17])]
    #[TestWith([32])]
    public function testEachDistinctBorderIsCheckedOncePerSheetSize(int $distinct): void
    {
        $lookups = $checks = 0;
        $keys = [];
        $sheetKey = static function (string $name) use (&$lookups, &$keys): object {
            ++$lookups;

            return $keys[$name] ??= new Paper();
        };
        $check = static function (string $name) use (&$checks): void {
            ++$checks;
        };
        $validator = null;
        for ($i = 0; $i < 128; ++$i) {
            $validator = ViewportValidator::extend($validator, 'width'.($i % $distinct), $sheetKey, $check);
        }
        for ($i = 0; $i < 64; ++$i) {
            $validator('Cover'.$i);
            $validator('Cover'.$i);
        }
        self::assertSame(128, $lookups);
        self::assertSame(64 * $distinct, $checks);
    }

    #[TestWith(['', 'font-size'])]
    #[TestWith([' - 1em', 'font-size'])]
    #[TestWith([' - 1lh', 'line-height'])]
    #[TestWith([' + 1em - 1em', 'line-height'])]
    #[TestWith([' + 1ic - 1ic', 'line-height'])]
    #[TestWith([' + 1lh - 1lh', 'font-size'])]
    #[TestWith([' + 1em - 1em', 'font-size'])]
    #[TestWith([' + 1lh - 1lh', 'line-height'])]
    #[TestWith([' + 1em - 1em + 1lh - 1lh', 'line-height'])]
    public function testRepeatedFractionalBorderTermsShareOneCheckAcrossAncestors(
        string $terms, string $property,
    ): void {
        $pages = $blocks = '';
        for ($i = 0; $i < 64; ++$i) {
            $pages .= '@page Cover'.$i.' {size:140px '.(101 + 2 * $i).'px}';
            $blocks .= '<div style="'.$property.':'.(16 + $i).'px">';
        }
        $document = HTMLDocument::createFromString('<!doctype html><style>'.$pages
            .'section {height:16px;box-sizing:border-box;padding-top:10vw}'
            .'div {height:100%;box-sizing:border-box;font-size:16px;line-height:20px;'
            .'border-top:solid calc(50vh - 50vh'.$terms.')}'
            .'div div {border-bottom:solid calc(50dvb - 50svh'.$terms.')} p {height:100%}'
            .'</style><section>'.$blocks.'<p></p>'.str_repeat('</div>', 64).'</section>');
        $resolver = new FirstPageResolver(new Stylesheet($document, new Paper(160, 100, 0)));
        [$height, $font] = $resolver->firstPageContext($document->querySelector('section'), null);
        $validators = [];
        foreach ($document->querySelectorAll('div') as $block) {
            [$height, $font] = $resolver->firstPageContext($block, $height, $font);
            $bounds = $height->upperBound('Cover0');
            self::assertSame(2, $bounds->height);
            $validators[] = $height->viewportValidators[Length::VIEWPORT_HEIGHT];
        }
        self::assertCount(1, array_unique(array_map(spl_object_id(...), $validators)));
        $child = $document->querySelector('p');
        foreach ([null, ''] as $first) {
            for ($i = 0; $i < 64; ++$i) {
                self::assertFalse($resolver->reservesSpace($child, parentHeight: $height,
                    pageName: 'Cover'.$i, firstPage: $first));
            }
        }
    }

    #[TestWith(['font-size:10px', 'font-size:11px', '0.5em'])]
    #[TestWith(['line-height:10px', 'line-height:11px', '0.5lh'])]
    #[TestWith(['font-size:10px', 'font-size:11px', '0.5em - 0.5em', 16])]
    #[TestWith(['line-height:10px', 'line-height:11px', '0.5lh - 0.5lh', 16])]
    #[TestWith(['font-size:10px', 'font-size:11px', '-19190px - 1em', 16, 'between -19200 and 19200'])]
    #[TestWith(['font-size:10px', 'font-size:11px', '-19090px - 1em - 100vh', 16, 'between -19200 and 19200'])]
    public function testBorderChecksDependOnTheFontMetricsUsedByTheTerms(
        string $outer, string $inner, string $length, int $expected = 11, string $message = 'whole number of pixels',
    ): void {
        $document = HTMLDocument::createFromString('<!doctype html><style>'
            .'section, div {box-sizing:border-box;border-top:solid calc(10vh - 10vh + '.$length.')}'
            .'section {height:16px;'.$outer.'} div {height:100%;'.$inner.'}</style><section><div></div></section>');
        $styles = new Stylesheet($document, new Paper(160, 100, 0));
        $resolver = new FirstPageResolver($styles);
        [$parent, $font] = $resolver->firstPageContext($document->querySelector('section'), null, $styles->rootFont);
        [$height] = $resolver->firstPageContext($document->querySelector('div'), $parent, $font);
        self::assertSame($expected, $parent('')->height);
        self::assertNotSame($parent->viewportValidators[Length::VIEWPORT_HEIGHT], $height->viewportValidators[Length::VIEWPORT_HEIGHT]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        $height('');
    }

    #[TestWith([1])]
    #[TestWith([3])]
    #[TestWith([128])]
    #[TestWith([128, 'height:16px;min-height:0%'])]
    #[TestWith([128, 'height:0%;min-height:16px'])]
    #[TestWith([128, 'height:100%;max-height:0%;min-height:16px'])]
    #[TestWith([128, 'height:16px;min-height:16px;max-height:100%'])]
    #[TestWith([128, 'height:8px;min-height:1em;max-height:100%'])]
    #[TestWith([128, 'font-size:8px;height:1rem;min-height:2em;max-height:100%'])]
    #[TestWith([128, 'height:100%;min-height:16px;max-height:12pt'])]
    #[TestWith([128, 'height:100%;min-height:1rem;max-height:12px'])]
    #[TestWith([128, 'height:16px;min-height:16px;max-height:100vh'])]
    #[TestWith([128, 'height:10vw;max-height:15vmax', 0])]
    #[TestWith([128, 'height:15vmax;max-height:10vw', 0])]
    #[TestWith([128, 'height:10vw;min-height:5vmin', 0])]
    #[TestWith([128, 'height:16px', 4, '100vh - 100vh'])]
    #[TestWith([128, 'height:16px', 4, '100vh - 100vb + 5vw - 10px'])]
    #[TestWith([128, 'height:16px', 4, '50vh + 50svh - 100vh'])]
    #[TestWith([128, 'height:16px', 4, '100vh / 2 + -50dvh'])]
    #[TestWith([128, 'height:16px', 4, '12.5vmin * 2 - 25lvmin + 100vmax - 100vmax'])]
    #[TestWith([128, 'height:16px', 3, '100vmin + 100vmax - 100vh - 100vw + 1px'])]
    #[TestWith([128, 'height:16px', 4, '100vmin + 100vmax - 100vh - 95vw - 10px'])]
    #[TestWith([128, 'height:16px', 4, '-100vh'])]
    #[TestWith([128, 'height:16px', 4, '0px - 100vb - 1em'])]
    #[TestWith([128, 'height:16px', 4, '100vh - 200dvh'])]
    #[TestWith([128, 'height:16px', 4, '100vmin - 100vh'])]
    #[TestWith([128, 'height:16px', 4, '1px - 100vh'])]
    #[TestWith([128, 'height:16px', 4, '100vh - 100vmax + 1em - 16px'])]
    public function testSingleUsePageNamesResolveEachAncestorOncePerSize(
        int $sizes, string $heightRule = 'height:16px', int $defaultHeight = 4,
        string $border = '5vw - 10px',
    ): void {
        $rules = $children = '';
        for ($i = 0; $i < 128; ++$i) {
            $rules .= '@page Cover'.$i.' {size:160px '.(100 + $i % $sizes).'px}';
            $children .= '<p style="page:Cover'.$i.'"></p>';
        }
        $document = HTMLDocument::createFromString('<!doctype html><style>'.$rules
            .'section {'.$heightRule.';box-sizing:border-box;padding-block:5vw;border-top:solid calc('.$border.')}'
            .'html, body, div, p {height:100%}</style><section>'.str_repeat('<div>', 32)
            .$children.str_repeat('</div>', 32).'</section>');
        $styles = new Stylesheet($document, new Paper(120, 100, 0));
        $resolver = new FirstPageResolver($styles);
        $basis = new HeightResolver(Length::VIEWPORT_HEIGHT, $styles->firstPageHeight(...));
        [$root, $font] = $resolver->firstPageContext($document->documentElement, $basis);
        [$body, $font] = $resolver->firstPageContext($document->body, $root, $font);
        [$height] = $resolver->firstPageContext($document->querySelector('section'), $body, $font);
        self::assertSame($defaultHeight, $height('')->height);
        self::assertSame(0, $height('Cover0')->height);
        $calls = 0;
        foreach ($document->querySelectorAll('div') as $block) {
            $parent = new HeightResolver($height->axes, static function (string $name) use ($height, &$calls): FirstPageHeight {
                ++$calls;

                return $height($name);
            });
            [$height] = $resolver->firstPageContext($block, $parent);
        }
        foreach ($document->querySelectorAll('p') as $child) {
            $name = $styles->pageName($child);
            self::assertFalse($resolver->reservesSpace($child, parentHeight: $height, pageName: $name, firstPage: ''));
        }
        self::assertSame($defaultHeight, $height('')->height);
        self::assertSame(64, $calls);
    }

    #[TestWith(['height:50%', [60, 60, 80, 60, 40], 3])]
    #[TestWith(['height:50%;min-height:0%', [60, 60, 80, 60, 40], 3])]
    #[TestWith(['height:0%;min-height:50%', [60, 60, 80, 60, 40], 3])]
    #[TestWith(['height:100px;max-height:0%;min-height:50%', [60, 60, 80, 60, 40], 3])]
    #[TestWith(['height:100px;min-height:0%;max-height:50%', [60, 60, 80, 60, 40], 3])]
    #[TestWith(['height:16px;min-height:10px;max-height:10%', [12, 12, 16, 12, 10], 3])]
    #[TestWith(['height:10%;min-height:10px;max-height:16px', [12, 12, 16, 12, 10], 3])]
    #[TestWith(['height:10vw;min-height:10vw;max-height:100%', [12, 16, 12, 8, 12], 3])]
    #[TestWith(['height:10vmin;min-height:10vw;max-height:100%', [12, 16, 12, 8, 12], 3])]
    #[TestWith(['height:10vh;min-height:10vw;max-height:100%', [12, 16, 16, 12, 12], 5])]
    #[TestWith(['height:100%;min-height:12.5vw;max-height:12.50vi', [15, 20, 15, 10, 15], 3])]
    #[TestWith(['height:100%;min-height:10vw;max-height:5vw', [12, 16, 12, 8, 12], 3])]
    #[TestWith(['height:10%;min-height:20%;max-height:10vw', [24, 24, 32, 24, 16], 3])]
    #[TestWith(['height:10vw;max-height:15vmax', [12, 16, 12, 8, 12], 3])]
    #[TestWith(['height:15vmax;max-height:10vw', [12, 16, 12, 8, 12], 3])]
    #[TestWith(['height:10vw;min-height:5vmin', [12, 16, 12, 8, 12], 3])]
    #[TestWith(['height:10vw;max-height:10vh;min-height:5vmin', [12, 12, 12, 8, 8], 5])]
    #[TestWith(['height:10vw;max-height:10vh;min-height:7.5vw', [12, 12, 12, 8, 9], 5])]
    #[TestWith(['height:20vw;max-height:10vh;min-height:10px', [12, 12, 16, 12, 10], 5])]
    #[TestWith(['height:10vh', [12, 12, 16, 12, 8], 3])]
    #[TestWith(['height:10vw;border-top-width:calc(5vh)', [12, 16, 12, 8, 12], 3])]
    #[TestWith(['height:10vmin', [12, 12, 12, 8, 8], 5])]
    #[TestWith(['height:10vmax', [12, 16, 16, 12, 12], 5])]
    #[TestWith(['height:50%;padding-top:10vw', [48, 44, 68, 52, 28], 5])]
    #[TestWith(['height:150px;border-top:solid calc(5vw + 10vh)', [132, 130, 128, 134, 136], 5])]
    #[TestWith(['height:150px;border-top:solid calc(0vw + 10vh)', [138, 138, 134, 138, 142], 3])]
    #[TestWith(['height:150px;border-bottom:solid calc(5vw + 10vh - 10vb)', [144, 142, 144, 146, 144], 3])]
    #[TestWith(['height:150px;border-top:solid calc(10vmax - 10vmin)', [150, 146, 146, 146, 146], 5])]
    #[TestWith(['height:150px;border-top:solid calc(10vmin + 10vmax - 10vw)', [138, 138, 134, 138, 142], 3])]
    #[TestWith(['height:150px;border-top:solid calc(25vh / 2 - 12.5vh + 1em)', [134, 134, 134, 134, 134], 1])]
    #[TestWith(['height:150px;border-top:solid calc(16px - 10vh)', [146, 146, 150, 146, 142], 3])]
    #[TestWith(['height:150px;border-bottom:solid calc(0px - -10vh)', [138, 138, 134, 138, 142], 3])]
    #[TestWith(['height:150px;border-bottom:solid calc(10vmin - 10vh)', [150, 150, 150, 150, 150], 1])]
    public function testPercentageDescendantsReuseOnlyTheDimensionsTheirAncestorsNeed(
        string $style, array $expected, int $distinct,
    ): void {
        $document = HTMLDocument::createFromString('<!doctype html><style>'
            .'@page Wide {size:160px 120px} @page Tall {size:120px 160px}'
            .'@page Narrow {size:80px 120px} @page Short {size:120px 80px}'
            .'section {box-sizing:border-box;'.$style.'} div {height:100%}</style><section><div></div></section>');
        $styles = new Stylesheet($document, new Paper(120, 120, 0));
        $resolver = new FirstPageResolver($styles);
        $basis = new HeightResolver(Length::VIEWPORT_HEIGHT, $styles->firstPageHeight(...));
        [$parent] = $resolver->firstPageContext($document->querySelector('section'), $basis);
        [$height] = $resolver->firstPageContext($document->querySelector('div'), $parent);
        $heights = array_map($height, ['', 'Wide', 'Tall', 'Narrow', 'Short']);
        self::assertSame($expected, array_column($heights, 'height'));
        self::assertCount($distinct, array_unique(array_map(spl_object_id(...), $heights)));
    }

    #[TestWith(['size:160px 100px'])]
    #[TestWith(['size:161px 100px'])]
    #[TestWith(['size:160px 100px;margin:90px'])]
    public function testTheStylesheetDoesNotRetainTheFirstPageResolver(string $rule): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><style>@page Label {'.$rule.'}'
            .'section {height:16px;box-sizing:border-box;padding-block:8px;border-top:solid calc(5vw - 10px)}'
            .'div, p {height:100%} p {page:Label}</style><section><div><p></p></div></section>');
        $styles = new Stylesheet($document, new Paper(120, 100, 0));
        $resolver = new FirstPageResolver($styles);
        self::assertSame('', $resolver->resolve($document->documentElement, $document->body, ''));
        $reference = WeakReference::create($resolver);
        unset($resolver);
        self::assertNull($reference->get());
        self::assertSame(120, $styles->paperFor('', 0)->printableWidthPx);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testManyLivePageNamesKeepABoundedNumberOfAncestorHeights(bool $varySize): void
    {
        $pages = $children = '';
        for ($i = 0; $i < 128; ++$i) {
            $pages .= '@page Cover'.$i.' {size:'.($varySize ? 160 + 20 * $i : 160).'px 100px}';
            $children .= '<p style="page:Cover'.$i.'"></p>';
        }
        $document = HTMLDocument::createFromString('<!doctype html><style>'.$pages
            .'section {height:16px;box-sizing:border-box;padding-block:5vw;border-top:solid calc(5vw - 10px)}'
            .'div, p {height:100%}</style><section>'.str_repeat('<div>', 32)
            .$children.$children.str_repeat('</div>', 32).'</section>');
        $styles = new Stylesheet($document, new Paper(120, 100, 0));
        $resolver = new FirstPageResolver($styles);
        [$height] = $resolver->firstPageContext($document->querySelector('section'), null);
        foreach ($document->querySelectorAll('div') as $block) {
            [$height] = $resolver->firstPageContext($block, $height);
        }
        $heights = new WeakMap();
        foreach ($document->querySelectorAll('p') as $child) {
            $heights[$height($styles->pageName($child))] = true;
            self::assertLessThanOrEqual($varySize ? 8 : 1, count($heights));
        }
        self::assertCount($varySize ? 8 : 1, $heights);
        unset($height);
        self::assertCount(0, $heights);
    }

    public function testSheetsWithTheSamePrintableSizeCanRespondDifferentlyToABorder(): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><style>'
            .'@page Fixed {size:100px 90px;width:80px;border-inline:solid calc(10px)}'
            .'@page Limited {size:100px 90px;max-width:90px;border-inline:solid calc(10px)}'
            .'div {height:10vw;box-sizing:border-box;padding-top:10vh} p {min-height:100%}'
            .'</style><div><p></p></div>');
        $styles = new Stylesheet($document, new Paper(100, 80, 0));
        $resolver = new FirstPageResolver($styles);
        [$height] = $resolver->firstPageContext($document->querySelector('div'), null);
        self::assertSame($height('Fixed'), $height('Limited'));
        $child = $document->querySelector('p');
        self::assertFalse($resolver->reservesSpace($child, parentHeight: $height, pageName: 'Fixed', firstPage: ''));
        self::assertTrue($resolver->reservesSpace($child, parentHeight: $height, pageName: 'Limited', firstPage: ''));
    }

    public function testUsingAnotherNameForASizeKeepsItsHeightInTheCache(): void
    {
        $pages = '@page A {size:100px} @page B {size:120px} @page Alias {size:100px}';
        for ($i = 0; $i < 7; ++$i) {
            $pages .= '@page Other'.$i.' {size:'.(130 + 10 * $i).'px}';
        }
        $document = HTMLDocument::createFromString('<!doctype html><style>'.$pages.'div {height:10vw}</style><div></div>');
        $styles = new Stylesheet($document, new Paper(140, 100, 0));
        $resolver = new FirstPageResolver($styles);
        [$height] = $resolver->firstPageContext($document->querySelector('div'), null);
        $first = WeakReference::create($height('A'));
        $second = WeakReference::create($height('B'));
        for ($i = 0; $i < 7; ++$i) {
            self::assertSame($first->get(), $height('Alias'));
            $height('Other'.$i);
        }
        self::assertNull($second->get());
        self::assertSame(10, $first->get()?->height);
        unset($height);
        self::assertNull($first->get());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testNestedBlocksProjectEachHeightOnceInEachDirection(bool $varyHeight): void
    {
        $calls = 0;
        $fixed = static function () use (&$calls): int {
            ++$calls;

            return 0;
        };
        $page = new PageGeometry(new Paper(120, 90, 0), $fixed, $fixed);
        $replacement = new PageGeometry(new Paper(120, 90, 0, borderLeftPx: 20), $fixed, $fixed);
        $candidate = new FirstPageHeight(6);
        $other = new FirstPageHeight(10);
        $style = ['height' => Length::parse('200%', percentage: true), 'box-sizing' => 'border-box'];
        $viewport = ['padding-top' => Length::parse('10vw', viewport: true)];
        $pairs = [];
        for ($i = 0; $i < 32; ++$i) {
            $candidate = FirstPageHeight::forBlock($style + ['padding-top' => 12], $candidate, $viewport, false);
            $other = FirstPageHeight::forBlock($style + ['padding-top' => 10], $other, $viewport, false);
            $pairs[] = [$candidate, $other];
        }
        foreach (array_reverse($pairs) as $index => [$candidate, $other]) {
            if ($varyHeight) {
                $page = new PageGeometry(new Paper(120, 90 + $index, 0, borderTopPx: 1), $fixed, $fixed);
            }
            self::assertFalse($candidate->rowDependsOnBorders($other, $page, $replacement));
        }
        $keyLookups = 2 * count($pairs);
        self::assertSame(2 * count($pairs), $calls - $keyLookups);

        [$candidate, $other] = $pairs[0];
        $flexible = new PageGeometry($page->paper, static fn (int $width) => -$width, $fixed);
        $wider = new PageGeometry($replacement->paper, static fn (int $width) => 20 - $width, $fixed);
        self::assertTrue($candidate->rowDependsOnBorders($other, $flexible, $wider));
    }

    public function testNestedBlocksReuseAlternatingProjectionsOfTheSamePrintableSize(): void
    {
        $calls = 0;
        $fixed = static function () use (&$calls): int {
            ++$calls;

            return 0;
        };
        $flexible = static function (int $width) use (&$calls): int {
            ++$calls;

            return 20 - $width;
        };
        $paper = new Paper(180, 100, 0, borderRightPx: 10, borderLeftPx: 10);
        $pages = [new PageGeometry($paper, $fixed, $fixed), new PageGeometry($paper, $flexible, $fixed)];
        $replacement = new PageGeometry(new Paper(120, 100, 0), $fixed, $fixed);
        $candidate = new FirstPageHeight(4);
        $other = new FirstPageHeight(6);
        $style = ['height' => Length::parse('200%', percentage: true), 'box-sizing' => 'border-box'];
        $viewport = ['padding-top' => Length::parse('5vw', viewport: true)];
        $pairs = [];
        for ($i = 0; $i < 32; ++$i) {
            $candidate = FirstPageHeight::forBlock($style + ['padding-top' => 8], $candidate, $viewport, false);
            $other = FirstPageHeight::forBlock($style + ['padding-top' => 6], $other, $viewport, false);
            $pairs[] = [$candidate, $other];
        }
        foreach (array_reverse($pairs) as $index => [$candidate, $other]) {
            self::assertFalse($candidate->rowDependsOnBorders($other, $pages[$index % 2], $replacement));
        }
        $keyLookups = 2 * count($pairs);
        $forward = count($pairs) + count($pairs) - 1;
        $reverse = count($pairs);
        self::assertSame($forward + $reverse, $calls - $keyLookups);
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
        $resolver = new FirstPageResolver($styles);

        self::assertFalse($resolver->reservesSpace($document->querySelector('#empty')));
        foreach (['#height', '#min', '#border'] as $selector) {
            self::assertTrue($resolver->reservesSpace($document->querySelector($selector)));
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
        yield ['@page Report { display: grid }'];
        yield ['@page Report { @top-left { margin: 1vw } }'];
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
