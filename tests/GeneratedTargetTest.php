<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Html\Markup;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class GeneratedTargetTest extends PaginationTestCase
{
    private const string REFERENCES = 'target-counter("#x",page) target-text("#x",first-letter)';
    private const string NEXT = '#x {break-before:page}';
    private const string FEES = '<div id=x>Fees</div>';

    private function needsMeasurement(string $css, string $body): bool
    {
        $document = Markup::parse('<style>'.$css.'</style>'.$body.self::FEES);

        return (new Stylesheet($document, new Paper()))->hasLayoutTargets();
    }

    public function testGalleyUsesFirstPassMeasurementsForReferencesUsedOnlyInLabels(): void
    {
        $html = '<style>h1 {bookmark-label:target-counter("#x",page) target-counter("#x",pages);'
            .'string-set:t target-text("#x",first-letter)}</style><h1>Index</h1><p id=x>Fees</p>';
        $styles = new Stylesheet(Markup::parse($html), new Paper());
        self::assertTrue($styles->hasLayoutTargets());
        self::assertFalse($styles->needsOnlyPageTotal());
        self::assertTrue($styles->acceptMeasurements([
            'pages' => ['id:x' => 7], 'initials' => ['id:x' => 'F'], 'total' => 3,
        ]));
    }

    #[TestWith(['target-counter("#x",page)', 1, 'F', true])]
    #[TestWith(['target-counter("#x",page)', 7, '', false])]
    #[TestWith(['target-text("#x",first-letter)', 7, '', true])]
    #[TestWith(['target-text("#x",first-letter)', 1, 'F', false])]
    public function testGalleyChecksOnlyTheDestinationPropertyUsedInGeneratedText(
        string $content, int $number, string $initial, bool $expected,
    ): void {
        $html = '<style>h1::after {content:'.$content.'} h1 {bookmark-label:target-counter("#x",page)'
            .' target-text("#x",first-letter); string-set:t target-counter("#x",pages)}</style>'
            .'<h1>Index</h1><p id=x>Fees</p>';
        $styles = new Stylesheet(Markup::parse($html), new Paper());
        self::assertSame($expected, $styles->acceptMeasurements([
            'pages' => ['id:x' => $number], 'initials' => ['id:x' => $initial], 'total' => 3,
        ]));
    }

    public function testGalleyChecksPageNumbersInListMarkersWhenTheItemIsAlsoABookmarkTarget(): void
    {
        $html = '<style>h1 {bookmark-label:target-counter("#x", page)} li::marker {content:counter(page)}</style>'
            .'<h1>Index</h1><ol><li id=x>Fees</li></ol>';
        $styles = new Stylesheet(Markup::parse($html), new Paper());
        self::assertFalse($styles->acceptMeasurements(['pages' => ['id:x' => 7], 'initials' => [], 'total' => 3]));
    }

    public function testGalleyUsesFirstPassMeasurementsForRunningTitlesOnHiddenElements(): void
    {
        $css = '@page {@top-center {content:string(t)}} section {display:none; string-set:t target-counter("#x",page)}'
            .'#x {break-before:page}';
        $body = '<section>A</section><p>Index</p><p id=x>Fees</p>';
        $styles = new Stylesheet(Markup::parse('<style>'.$css.'</style>'.$body), new Paper());
        self::assertTrue($styles->hasLayoutTargets());
        self::assertFalse($styles->needsOnlyPageTotal());
        self::assertTrue($styles->acceptMeasurements(['pages' => ['id:x' => 2], 'initials' => [], 'total' => 2]));
        $this->assertPdfPages($css, $body, ['Index2', 'Fees2']);
    }

    public function testGalleyReusesTheFirstLayoutWhenAllEstimatesMatch(): void
    {
        $html = '<style>a::after {content:counter(page) "/" target-counter(attr(href), page) "/" counter(pages)}</style>'
            .'<a href="#x">A</a><p id=x>Fees</p>';
        $styles = new Stylesheet(Markup::parse($html), new Paper());
        self::assertTrue($styles->acceptMeasurements([
            'pages' => ['generated:0' => 1, 'id:x' => 1], 'initials' => [], 'total' => 1,
        ]));
    }

    #[TestWith([[]])]
    #[TestWith([['id:x' => 1]])]
    #[TestWith([['id:x' => 0, 'id:y' => 1]])]
    #[TestWith([['id:x' => 1, 'id:y' => 7]])]
    public function testGalleyRepeatsLayoutWhenAPageMeasurementIsMissingOrDiffersFromItsEstimate(array $pages): void
    {
        $html = '<style>a::after {content:target-counter(attr(href), page)}</style>'
            .'<a href="#x">A</a><a href="#y">B</a><p id=x>X</p><p id=y>Y</p>';
        $styles = new Stylesheet(Markup::parse($html), new Paper());
        self::assertFalse($styles->acceptMeasurements(['pages' => $pages, 'initials' => [], 'total' => 1]));
    }

    #[TestWith(['target-counter("#x", page)', true])]
    #[TestWith(['target-counter("#x", pages)', false])]
    #[TestWith(['target-counter("#x", page) "/" counter(pages)', false])]
    public function testGalleyChecksTheTotalSheetCountOnlyWhenRequested(string $value, bool $expected): void
    {
        $html = '<style>p::after {content:'.$value.'}</style><p id=x>A</p>';
        $styles = new Stylesheet(Markup::parse($html), new Paper());
        self::assertSame($expected, $styles->acceptMeasurements(['pages' => ['id:x' => 1], 'initials' => [], 'total' => 3]));
    }

    #[TestWith(['target-counter("#x", pages)'])]
    #[TestWith(['target-counters("#x", pages, ".")'])]
    public function testDestinationPageNumbersDoNotAffectSheetCountReferences(string $reference): void
    {
        $css = '@page {counter-set:page 7} nav::after {content:'.$reference.'}';
        $body = '<nav>Index</nav><p id=x>Fees</p>';
        $html = '<style>'.$css.'</style>'.$body;
        $styles = new Stylesheet(Markup::parse($html), new Paper());
        self::assertTrue($styles->acceptMeasurements(['pages' => ['id:x' => 7], 'initials' => [], 'total' => 1]));
        $this->assertPdfPages($css, $body, ['Index1Fees']);
        $this->assertPdfPages($css, '<nav>Index</nav><p id=x hidden>Fees</p>', ['Index']);
    }

    #[TestWith([['id:x' => 7], [], false])]
    #[TestWith([[], ['id:x' => 0], false])]
    #[TestWith([[], [], true])]
    #[TestWith([['id:x' => 7], ['id:x' => 0], false])]
    public function testSheetCountReferencesChangeWhenDestinationsAppearOrDisappear(array $before, array $after, bool $expected): void
    {
        $html = '<style>nav::after {content:target-counter("#x", pages)}</style><nav>Index</nav><p id=x>Fees</p>';
        $previous = ['pages' => $before, 'initials' => [], 'total' => 1];
        $styles = new Stylesheet(Markup::parse($html), new Paper(), targetValues: $previous);
        self::assertSame($expected, $styles->acceptMeasurements(['pages' => $after, 'initials' => [], 'total' => 3]));
    }

    #[TestWith(['target-counter("#x", page) "/" target-counter("#x", pages)'])]
    #[TestWith(['target-counter("#x", pages) "/" target-counter("#x", page)'])]
    public function testGalleyChecksBothValuesForPageAndSheetCountReferences(string $value): void
    {
        $html = '<style>nav::after {content:'.$value.'}</style><nav>Index</nav><p id=x>Fees</p>';
        $styles = new Stylesheet(Markup::parse($html), new Paper());
        self::assertFalse($styles->acceptMeasurements(['pages' => ['id:x' => 7], 'initials' => [], 'total' => 1]));
        self::assertFalse($styles->acceptMeasurements(['pages' => ['id:x' => 1], 'initials' => [], 'total' => 3]));
    }

    public function testBookmarkPageNumbersDoNotAffectSheetCountReferences(): void
    {
        $html = '<style>@page {counter-set:page 7} h1 {bookmark-label:target-counter("#x", page)}'
            .'h1::after {content:target-counter("#x", pages)}</style><h1>Index</h1><p id=x>Fees</p>';
        $styles = new Stylesheet(Markup::parse($html), new Paper());
        self::assertTrue($styles->acceptMeasurements(['pages' => ['id:x' => 7], 'initials' => [], 'total' => 1]));
        self::assertStringContainsString('/Title <'.bin2hex('7').'>', Pdf::html($html)->output());
    }

    public function testAnEmptyInitialMatchesTheFirstEstimate(): void
    {
        $html = '<style>p::before {content:target-text("#x", first-letter)}</style><p>A</p><div id=x></div>';
        $styles = new Stylesheet(Markup::parse($html), new Paper());
        self::assertFalse($styles->acceptMeasurements(['pages' => [], 'initials' => ['id:x' => 'F'], 'total' => 1]));
        self::assertTrue($styles->acceptMeasurements(['pages' => [], 'initials' => ['id:x' => ''], 'total' => 1]));
    }

    public function testGalleyComparesMeasurementsFromConsecutiveLayoutPasses(): void
    {
        $html = '<style>p::before {content:target-counter("#x", pages) target-counter("#x", page)}</style><p id=x>A</p>';
        $previous = ['pages' => ['id:x' => 7], 'initials' => [], 'total' => 3];
        $styles = new Stylesheet(Markup::parse($html), new Paper(), targetValues: $previous);
        self::assertFalse($styles->acceptMeasurements(['total' => 1] + $previous));
        self::assertFalse($styles->acceptMeasurements(['pages' => ['id:x' => 1]] + $previous));
        self::assertTrue($styles->acceptMeasurements($previous));
    }

    #[TestWith(['', '<p hidden>A</p>'])]
    #[TestWith(['', '<p hidden=until-found>A</p>'])]
    #[TestWith(['p {display:none}', '<p>A</p>'])]
    #[TestWith(['p {content-visibility:hidden}', '<p>A</p>'])]
    #[TestWith(['', '<section hidden><p>A</p></section>'])]
    #[TestWith(['section {content-visibility:hidden}', '<section><p>A</p></section>'])]
    #[TestWith(['', '<details><summary>Orders</summary><p>A</p></details>'])]
    #[TestWith(['p::before,p::after {display:none}', '<p>A</p>'])]
    #[TestWith(['p::before,p::after {display:block;content-visibility:hidden}', '<p>A</p>'])]
    #[TestWith(['p::before,p::after {display:var(--box,none)}', '<p>A</p>'])]
    public function testNoExtraLayoutPassForHiddenPrefixesAndSuffixes(string $rule, string $body): void
    {
        $css = $rule.'p::before,p::after {content:'.self::REFERENCES.'}';
        self::assertFalse($this->needsMeasurement($css, $body));
        self::assertSame(Pdf::html('<style>'.$rule.'</style>'.$body.self::FEES)->output(),
            Pdf::html('<style>'.$css.'</style>'.$body.self::FEES)->output());
    }

    #[TestWith(['', '<p>A</p>'])]
    #[TestWith(['p {display:list-item;display:block}', '<p>A</p>'])]
    #[TestWith(['li {display:flow-root}', '<ol><li>A</li></ol>'])]
    #[TestWith(['li {content-visibility:hidden}', '<ol><li>A</li></ol>'])]
    #[TestWith(['', '<ol hidden><li>A</li></ol>'])]
    #[TestWith(['summary {display:block}', '<details><summary>A</summary></details>'])]
    public function testNoExtraLayoutPassForUnusedMarkers(string $rule, string $body): void
    {
        self::assertFalse($this->needsMeasurement($rule.'::marker {content:'.self::REFERENCES.'}', $body));
    }

    #[TestWith([''])]
    #[TestWith(['display:list-item'])]
    #[TestWith(['display:list-item;content:none'])]
    #[TestWith(['display:list-item;content:normal'])]
    #[TestWith(['display:none;content:"A"'])]
    #[TestWith(['display:block;content:"A"'])]
    #[TestWith(['display:list-item;content:attr(title raw-string)'])]
    #[TestWith(['display:list-item;content:attr(data-code,attr(title raw-string))'])]
    #[TestWith(['display:list-item;content:"A";content-visibility:hidden'])]
    public function testNoExtraLayoutPassForMissingGeneratedListItems(string $rule): void
    {
        $css = $rule === '' ? '' : 'p::before,p::after {'.$rule.'}';
        $css .= 'p::before::marker,p::after::marker {content:'.self::REFERENCES.'}';
        self::assertFalse($this->needsMeasurement($css, '<p>B</p>'));
    }

    #[TestWith(['p::after', '', '<p>A</p>'])]
    #[TestWith(['p::after', 'p {display:block}', '<p hidden>A</p>'])]
    #[TestWith(['p::after', 'p {content-visibility:auto}', '<p hidden=until-found>A</p>'])]
    #[TestWith(['p::before', '', '<details open><summary>Orders</summary><p>A</p></details>'])]
    #[TestWith(['p::after', 'details::details-content {content-visibility:visible}', '<details><p>A</p></details>'])]
    #[TestWith(['li::marker', '', '<ol><li>A</li></ol>'])]
    #[TestWith(['summary::marker', '', '<details><summary>A</summary></details>'])]
    #[TestWith(['p::marker', 'p {display:var(--d,list-item)}', '<p>A</p>'])]
    #[TestWith(['p::marker', 'p {display:flow-root list-item;list-style:none}', '<p>A</p>'])]
    #[TestWith(['p::before::marker', 'p::before {display:list-item;content:""}', '<p>A</p>'])]
    #[TestWith(['p::after::marker', 'p::after {display:list-item;content:attr(title raw-string)}', '<p title="">A</p>'])]
    #[TestWith(['q::before::marker', 'q::before {display:list-item}', '<q>A</q>'])]
    #[TestWith(['q::after::marker', 'q::after {display:list-item}', '<q>A</q>'])]
    public function testGalleyRequestsTargetsForPrintedReferences(string $side, string $rule, string $body): void
    {
        $css = self::NEXT.$rule.$side.' {content:'.self::REFERENCES.'}';
        self::assertTrue($this->needsMeasurement($css, $body));
        $html = '<style>'.$css.'</style>'.$body.self::FEES;
        self::assertSame(Pdf::html(str_replace(self::REFERENCES, '"2F"', $html))->output(), Pdf::html($html)->output());
    }

    public function testGalleyCanUseHiddenBoxesAsRunningTitles(): void
    {
        $css = self::NEXT.'@page {@top-center {content:string(t)}} section {display:none;'
            .'string-set:t "Top " target-counter("#x",page)} section::after {content:'.self::REFERENCES.'}';
        $body = '<section>A</section><p>Orders</p>';
        self::assertTrue($this->needsMeasurement($css, $body));
        $this->assertPdfPages($css, $body.self::FEES, ['OrdersTop 2', 'FeesTop 2']);
    }

    public function testMarkerTargetLookupDependsOnTheRequiredAttribute(): void
    {
        $css = 'p::before {display:list-item;content:attr(data-code,attr(title raw-string))}'
            .'p::before::marker {content:'.self::REFERENCES.'}';
        self::assertFalse($this->needsMeasurement($css, '<p>A</p>'));
        self::assertTrue($this->needsMeasurement($css, '<p title="B">A</p>'));
        self::assertTrue($this->needsMeasurement($css, '<p data-code="X">A</p>'));
    }

    public function testNoExtraLayoutPassForAnUnusedAttributeFallback(): void
    {
        $css = 'li::marker {content:attr(title,'.self::REFERENCES.')}';
        self::assertFalse($this->needsMeasurement($css, '<ol><li title="B">A</li></ol>'));
        self::assertTrue($this->needsMeasurement($css, '<ol><li>A</li></ol>'));
    }

    public function testCountersArePreservedForVisibleReferences(): void
    {
        $css = 'body {counter-reset:n 1} #x {counter-increment:n} p::after {content:target-counter("#x",n)}';
        $this->assertPdfPages($css, '<p hidden>B</p><p>A</p>'.self::FEES, ['A2Fees']);
    }

    #[TestWith(['p::before', '<p>A</p>', 'counter(pages)', '2'])]
    #[TestWith(['p::after', '<p>A</p>', 'counters(pages, ".", upper-roman)', 'II'])]
    #[TestWith(['p::after', '<p>A</p>', 'counter(\70 ages, decimal-leading-zero)', '02'])]
    #[TestWith(['p::before', '<p>A</p>', 'attr(title, counter(pages))', '2'])]
    #[TestWith(['p::before', '<p>A</p>', 'var(--total)', '2'])]
    #[TestWith(['li::marker', '<ol><li>A</li></ol>', 'counter(pages)', '2'])]
    #[TestWith(['li::marker', '<ol style="list-style-position:inside"><li>A</li></ol>', 'counter(pages)', '2'])]
    #[TestWith(['p::before::marker', '<p>A</p>', 'counter(pages)', '2'])]
    public function testGeneratedTextShowsTheSheetCountWithoutATarget(string $selector, string $body, string $value, string $expected): void
    {
        $base = 'div {break-before:page} :root {--total:counter(pages)}';
        if ($selector === 'p::before::marker') {
            $base .= 'p::before {display:list-item; content:"X"}';
        }
        $render = static fn (string $content) => Pdf::html('<style>'.$base.$selector.' {content:'.$content.'}</style>'
            .$body.'<div>Fees</div>');
        $pdf = $render($value);
        self::assertCount(2, $pdf->papers);
        self::assertSame($render('"'.$expected.'"')->output(), $pdf->output());
    }

    #[TestWith(['counter(pages)'])]
    #[TestWith(['counters(pages, ".")'])]
    #[TestWith(['counter(pages) attr(title, target-counter("#x", page))'])]
    public function testSheetCountsSkipUnusedPageTargetScans(string $value): void
    {
        $css = '@page:nth(3) {counter-set:page 7} p {break-before:right} nav::after {content:'.$value.'}';
        $body = '<nav title="">Index</nav><p id=x>Fees</p>';
        $styles = new Stylesheet(Markup::parse('<style>'.$css.'</style>'.$body), new Paper());
        self::assertTrue($styles->needsOnlyPageTotal());
        $this->assertPdfPages($css, $body, ['Index3', '', 'Fees']);
    }

    #[TestWith(['counter(page)', '1'])]
    #[TestWith(['target-counter("#x", page)', '7'])]
    #[TestWith(['target-counter("#x", pages)', '3'])]
    #[TestWith(['target-text("#x", first-letter)', 'F'])]
    public function testPageTargetsStillCollectDestinationsAndInitials(string $value, string $expected): void
    {
        $css = '@page:nth(3) {counter-set:page 7} p {break-before:right} nav::after {content:'.$value.' "/" counter(pages)}';
        $body = '<nav>Index</nav><p id=x>Fees</p>';
        $styles = new Stylesheet(Markup::parse('<style>'.$css.'</style>'.$body), new Paper());
        self::assertFalse($styles->needsOnlyPageTotal());
        $this->assertPdfPages($css, $body, ['Index'.$expected.'/3', '', 'Fees']);
    }

    public function testSheetCountIncludesBlankSheetsRegardlessOfCounterResets(): void
    {
        $css = '@page {counter-set:page 9; counter-increment:pages 7} @page :blank {counter-increment:page 0}'
            .'nav {counter-reset:reversed(pages)} nav::after {counter-set:pages 4; content:counter(pages)}'
            .'p {break-before:right} p::before {content:counters(pages, ".")}';
        $this->assertPdfPages($css, '<nav>A</nav><p>B</p>', ['A3', '', '3B']);
    }

    public function testSheetCountAndCrossReferencesStabilizeTogether(): void
    {
        $css = '@page:nth(3) {counter-set:page 7} p {break-before:right}'
            .'a::after {content:target-counter(attr(href), page) "/" counter(pages)}';
        $this->assertPdfPages($css, '<a href="#x">A</a><p id=x>X</p>', ['A7/3', '', 'X']);
    }

    public function testASecondDigitInTheSheetCountAddsASheetWithoutAnId(): void
    {
        $css = '@page {size:40px 20px; margin:0} nav::after {content:counter(pages)}';
        $body = '<nav>ABC</nav>'.str_repeat('<p>X</p>', 9);
        $this->assertPdfPages($css, $body, ['ABC1', '1', ...array_fill(0, 9, 'X')]);
    }

    public function testGalleyRejectsSheetCountsThatKeepChanging(): void
    {
        $css = '@page {size:10px 20px; margin:0} p::before {content:counter(pages, symbols(cyclic "AB" "A"))}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Some page references kept changing between layout passes.');
        Pdf::html('<style>'.$css.'</style><p></p>');
    }

    public function testGeneratedSheetCountsDoNotChangeElementCounterScope(): void
    {
        $css = 'body {counter-reset:Part PAGES 6} p {counter-increment:Part} p + p {break-before:page}'
            .'p::after {content:counter(Part) "/" counter(pages)} p::before {content:counter(PAGES)}';
        $base = '<style>p + p {break-before:page}</style>';
        self::assertSame(Pdf::html($base.'<p>6A1/2</p><p>6B2/2</p>')->output(),
            Pdf::html('<style>'.$css.'</style><p>A</p><p>B</p>')->output());
    }

    #[TestWith(['p::after {content:counter(pages)}', '<p hidden>A</p>', false])]
    #[TestWith(['p::after {display:none; content:counter(pages)}', '<p>A</p>', false])]
    #[TestWith(['p::after {display:block; content-visibility:hidden; content:counter(pages)}', '<p>A</p>', false])]
    #[TestWith(['p::after {content:attr(title, counter(pages))}', '<p title="">A</p>', false])]
    #[TestWith(['p::after {content:counter(pages) attr(title raw-string)}', '<p>A</p>', false])]
    #[TestWith(['p::marker {content:counter(pages)}', '<p>A</p>', false])]
    #[TestWith(['p::after {content:attr(title, counter(pages))}', '<p>A</p>', true])]
    #[TestWith(['li::marker {content:counter(pages)}', '<ol><li>A</li></ol>', true])]
    public function testGalleyMeasuresOnlyVisibleSheetCounts(string $rule, string $body, bool $expected): void
    {
        self::assertSame($expected, $this->needsMeasurement($rule, $body));
    }

    public function testRunningTitlesAndBookmarksCanIncludeTheSheetCount(): void
    {
        $base = '@page {margin:40px; @top-center {content:string(Title)}} p {break-before:page}'
            .'h1 {string-set:Title content(after); bookmark-label:content() content(after)}';
        $body = '<h1>A</h1><p>B</p>';
        $html = '<style>'.$base.'h1::after {content:counter(pages, upper-roman)}</style>'.$body;
        $fixed = '<style>'.$base.'h1::after {content:"II"}</style>'.$body;
        self::assertSame(Pdf::html($fixed)->output(), Pdf::html($html)->output());
        self::assertStringContainsString('/Title <'.bin2hex('AII').'>', Pdf::html($html)->output());
    }

    public function testOnlyTheFinalSheetCountMustHaveAPrintableSymbol(): void
    {
        $css = '@counter-style Code {system:cyclic; symbols:"一" "B"} p {break-before:page} nav::after {content:counter(pages, Code)}';
        $this->assertPdfPages($css, '<nav>A</nav><p>X</p>', ['AB', 'X']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A character in the page reference is missing');
        Pdf::html('<style>'.$css.'</style><nav>A</nav>');
    }

    #[TestWith(['counter(page)'])]
    #[TestWith(['counters(page, ".")'])]
    #[TestWith(['counter(\70 age)'])]
    #[TestWith(['attr(title, attr(data-code, counter(page)))'])]
    #[TestWith(['var(--number)'])]
    public function testPageNumberInGeneratedTextMatchesTheFirstPageOfThePseudoElement(string $value): void
    {
        $css = 'p {--number:counter(page); break-before:page} p::after {content:'.$value.'}';
        $this->assertPdfPages($css, '<p>A</p><p>B</p>', ['A1', 'B2']);
    }

    public function testSuffixCanStartOnADifferentSheetFromItsElement(): void
    {
        $css = '@page {size:40px 20px; margin:0} p::before, p::after {content:counter(page)}';
        $this->assertPdfPages($css, '<p>ABC</p>', ['1ABC', '2']);
        $this->assertPdfPages($css, '<p>AB</p>', ['1AB1']);
        $this->assertPdfPages($css, '<p>ABC<br>D</p>', ['1ABC', 'D2']);
    }

    public function testMultilineSuffixHasThePageNumberOfItsFirstLine(): void
    {
        $css = '@page {size:40px 20px; margin:0} p::after {content:"ABC" counter(page)}';
        $this->assertPdfPages($css, '<p>AB</p>', ['ABAB', 'C1']);
        $this->assertPdfPages($css, '<p>ABCD</p>', ['ABCD', 'ABC2']);
    }

    public function testPageNumbersAfterForcedBreaksInGeneratedBlocksReflectBlankSheetsAndResets(): void
    {
        $css = '@page:nth(3) {counter-set:page 7} p::after {display:block; break-before:right;'
            .'content:counter(page) "/" counter(pages)}';
        $this->assertPdfPages($css, '<p>A</p>', ['A', '', '7/3']);
    }

    public function testCrossReferencesAndGeneratedPageNumbersStabilizeTogether(): void
    {
        $css = '@page:nth(3) {counter-set:page 7} p {break-before:right} a::after {content:counter(page) "/"'
            .' target-counter(attr(href), page)} p::before {content:counter(page) "/" counter(pages)}';
        $this->assertPdfPages($css, '<a href="#東京">A</a><p id="東京">B</p>', ['A1/7', '', '7/3B']);
    }

    public function testRepeatedPageNumbersStayInOrderAcrossLayoutPasses(): void
    {
        $css = 'body {counter-reset:reversed(Part)} p {counter-increment:Part -1; break-before:page}'
            .'p::before {content:counter(page)} p::after {content:target-counter("#x", Part) "/" counter(page)}';
        $this->assertPdfPages($css, '<p>A</p><p>B</p><p id=x>C</p>', ['1A1/1', '2B1/2', '3C1/3']);
    }

    public function testGalleyRejectsPageNumbersThatKeepChanging(): void
    {
        $css = '@page {size:50px 20px; margin:0} @page:first {counter-set:page 10} @page:left {counter-set:page 2}'
            .'p::after {content:" " counter(page)}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Some page references kept changing between layout passes.');
        Pdf::html('<style>'.$css.'</style><p>ABC</p>');
    }

    public function testDeferredLabelsKeepTheirOwnPageNumbers(): void
    {
        $css = 'p {break-before:page} p::after {content:counter(page) target-text("#x", before)}'
            .'#x::before {content:counter(page)}';
        $this->assertPdfPages($css, '<p>A</p><p id=x>B</p>', ['A12', '2B22']);
    }

    public function testGalleyCanFormatGeneratedPageNumbersWithCustomSymbols(): void
    {
        $css = '@counter-style Code {system:cyclic; symbols:"一" "B"} p {break-before:page} p::before {content:counter(page, Code)}';
        $this->assertPdfPages($css, 'A<p>X</p>', ['A', 'BX']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A character in the page reference is missing');
        Pdf::html('<style>'.$css.'</style><p>X</p>');
    }

    public function testGalleyCanSkipMeasurementForUnusedPageNumbers(): void
    {
        $css = 'p::after {content:attr(title, counter(page))}';
        self::assertFalse($this->needsMeasurement($css, '<p title="">A</p>'));
        self::assertFalse($this->needsMeasurement($css, '<p hidden>A</p>'));
        self::assertTrue($this->needsMeasurement($css, '<p>A</p>'));
    }

    public function testGeneratedPageNumbersRemainCorrectAfterPageBreakAdjustments(): void
    {
        $css = '@page {size:40px 40px; margin:0} @page:nth(3) {counter-set:page 7} @page:nth(4) {height:60px}'
            .'@page:nth(5) {height:20px} p {break-inside:avoid} div {height:40px} p::before, div::after {content:counter(page)}';
        $this->assertPdfPages($css, 'A<br>B<br>C<br>D<br>E<p>X<br>Y</p><div>Z</div>', ['AB', 'CD', 'E7X', 'YZ8']);
    }

    public function testGalleyCanRenderBothPageCountersInGeneratedTextWithoutAnId(): void
    {
        $css = 'p {break-before:page} p::before {content:counter(page)} p::after {content:counter(page) "/" counter(pages)}';
        $this->assertPdfPages($css, '<p>A</p><p>B</p>', ['1A1/2', '2B2/2']);
    }

    public function testPageNumberCanAppearInBothAHeadingAndItsBookmark(): void
    {
        $rules = 'h1 {break-before:page; bookmark-label:content() content(after)}';
        $body = 'X<h1>A</h1>';
        $pdf = Pdf::html('<style>'.$rules.'h1::after {content:counter(page, upper-roman)}</style>'.$body);
        self::assertSame(Pdf::html('<style>'.$rules.'h1::after {content:"II"}</style>'.$body)->output(), $pdf->output());
        self::assertStringContainsString('/Title <'.bin2hex('AII').'>', $pdf->output());
    }

    public function testGalleyRejectsInvalidLeaderDeclarations(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>p::before {content:leader(dotted) '.self::REFERENCES.'}</style><p hidden>A</p>'.self::FEES);
    }

    public function testTheSameRuleCanMatchVisibleAndHiddenItems(): void
    {
        $css = self::NEXT.'p::after {content:'.self::REFERENCES.'}';
        $this->assertPdfPages($css, '<p hidden>X</p><p>A</p><p hidden=until-found>B</p>'.self::FEES, ['A2F', 'Fees']);
    }
}
