<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\InitialView;
use PocketArc\Galley\Pdf;

final class TargetPageTest extends PaginationTestCase
{
    private const string NARROW = '@page{size:60px 50px;margin:0}body{font:20px/25px Courier}';
    private const string LINK = 'a::after{content:" " target-counter(attr(href),page)}';

    public function testGalleyResolvesBookmarksAndRunningTitlesAcrossPagesWithoutReflowingBodyText(): void
    {
        $reference = 'target-counter("#東京",page) "/" target-counter("#東京",pages) "/" target-text("#東京",first-letter)';
        $html = '<style>@page {@top-center {content:string(t)}} @page Notes {counter-set:page 7}'
            .'h1 {bookmark-label:content() " " '.$reference.'; string-set:t '.$reference.'}'
            .'p {page:Notes; break-before:right}</style><h1>Index</h1><p id="東京">Fees</p>';
        $pdf = Pdf::html($html);
        self::assertCount(3, $pdf->papers);
        self::assertStringContainsString('/Title <'.bin2hex('Index 7/3/F').'>', $pdf->output());
        self::assertSame(Pdf::html(str_replace($reference, '"7/3/F"', $html))->output(), $pdf->output());
    }

    public function testGalleyUsesTheLastMeasuredValuesForLabelsAfterBodyTextReflows(): void
    {
        $reference = 'target-counter("#x",page) "/" target-counter("#x",pages) "/" target-text("#x",first-letter)';
        $html = '<style>@page {size:40px 20px; margin:0} h1 {bookmark-label:'.$reference.'}'
            .'h1::after {content:counter(pages)}</style><h1>ABC</h1>'.str_repeat('<p>X</p>', 8).'<p id=x>Fees</p>';
        $pdf = Pdf::html($html);
        self::assertCount(11, $pdf->papers);
        self::assertStringContainsString('/Title <'.bin2hex('11/11/F').'>', $pdf->output());
        self::assertSame(Pdf::html(str_replace($reference, '"11/11/F"', $html))->output(), $pdf->output());
    }

    public function testGalleyPreservesPageReferencesInRunningTitlesAndPdfBookmarksAfterMeasurement(): void
    {
        $rules = '@page {@top-center {content:string(t)}}'
            .'h1 {bookmark-label:content() " " target-counter("#x", page); string-set:t "Top " target-counter("#x", page)}'
            .'div {break-before:right}';
        $body = '<h1>Index</h1><p id=x>Fees</p><div>Terms</div>';
        $fixed = str_replace('target-counter("#x", page)', '"1"', $rules);
        $pdf = Pdf::html('<style>'.$rules.'</style>'.$body);
        self::assertCount(3, $pdf->papers);
        self::assertStringContainsString('/Title <'.bin2hex('Index 1').'>', $pdf->output());
        self::assertSame(Pdf::html('<style>'.$fixed.'</style>'.$body)->output(), $pdf->output());
    }

    public function testGalleyReusesCorrectFirstPageEstimatesForLinksAndNamedDestinations(): void
    {
        $body = '<a href="#東京">A</a><p id="東京">Fees</p>';
        $rules = 'a::after {content:counter(page) "/" target-counter(attr(href), page)}';
        $render = static fn (string $html) => Pdf::html($html, internalLinks: true, namedDestinations: ['東京'],
            initialView: new InitialView(target: '東京'));
        self::assertSame($render(str_replace('A</a>', 'A1/1</a>', $body))->output(),
            $render('<style>'.$rules.'</style>'.$body)->output());
    }

    #[TestWith(['counter(pages)'])]
    #[TestWith(['target-counter("#x", pages)'])]
    public function testGalleyChecksTheSheetCountEvenWhenTheTargetStartsOnPageOne(string $total): void
    {
        $css = 'p::after {content:target-counter("#x", page) "/" '.$total.'} div {break-before:right}';
        $this->assertPdfPages($css, '<p id=x>A</p><div>B</div>', ['A1/3', '', 'B']);
    }

    public function testContentsMatchThePrintedPageNumbers(): void
    {
        $input = file_get_contents(__DIR__.'/../proof/fixtures/target-pages-print.html');
        $reference = file_get_contents(__DIR__.'/../proof/fixtures/target-pages-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        $pdf = Pdf::html($input);
        self::assertCount(3, $pdf->papers);
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
    }

    #[TestWith(['', 'decimal', '2'])]
    #[TestWith(['@page:first{counter-reset:page 8}', 'lower-roman', 'x'])]
    #[TestWith(['@page:left{counter-set:page 0}', 'decimal', '0'])]
    #[TestWith(['@page:left{counter-increment:page -3}', 'decimal', '-2'])]
    #[TestWith(['@page:left{counter-increment:page 2}', 'upper-alpha', 'C'])]
    #[TestWith(['@page:first{counter-set:page 17}', 'decimal-leading-zero', '18'])]
    #[TestWith(['@page:left{counter-set:page 7}', 'symbols(cyclic "A" "B")', 'A'])]
    #[TestWith(['@counter-style Code {system:extends decimal;pad:3 "0"}', 'Code', '002'])]
    public function testNumbersUsePageResetsAndTheRequestedStyle(string $rule, string $style, string $expected): void
    {
        $css = '<style>p{break-before:page}'.$rule.'</style>';
        $after = '<style>a::after{content:target-counter(attr(href url),page,'.$style.')} </style>';
        $link = '<a href="#terms">';
        $body = '</a><p id=terms>Terms</p>';
        self::assertSame(Pdf::html($css.$link.$expected.$body)->output(), Pdf::html($css.$after.$link.$body)->output());
    }

    public function testAnotherDigitMovesTheTargetToTheNextSheet(): void
    {
        $rules = self::NARROW.'@page:first{counter-reset:page 9}';
        $html = '<a href="#terms">See</a><p id=terms>Terms</p>';
        $this->assertPdfPages($rules.self::LINK, $html, ['See11', 'Terms']);
        $this->assertPdfPages($rules, '<a href="#terms">See 1</a><p>Terms</p>', ['See 1Terms']);
    }

    public function testAlternatingPageNumbersFailInsteadOfPrintingAStaleNumber(): void
    {
        $rules = self::NARROW.'@page:first{counter-set:page 10}@page:left{counter-set:page 2}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Some page references kept changing between layout passes.');
        Pdf::html('<style>'.$rules.self::LINK.'</style><a href="#terms">See</a><p id=terms>Terms</p>');
    }

    #[TestWith(['<p>First <span id=t>Terms</span></p>', '3'])]
    #[TestWith(['<div id=t><p>First</p><p>Terms</p></div>', '2'])]
    #[TestWith(['<p><a id=t href>First Terms</a></p>', '2'])]
    #[TestWith(['<p>First<span id=t style="display:block">Terms</span></p>', '3'])]
    #[TestWith(['<p>First<wbr><b id=t>Terms</b></p>', '3'])]
    public function testInlineTargetsFollowWordsAcrossPageBreaks(string $body, string $number): void
    {
        $rules = self::NARROW.'@page{height:25px}nav::before{content:target-counter(url(#t),page)}';
        $this->assertPdfPages($rules, '<nav></nav>'.$body, [$number, 'First', 'Terms']);
    }

    #[TestWith(['<p>First</p><div id=t></div><p>Terms</p>'])]
    #[TestWith(['<p>First</p><p>Terms</p><div id=t></div>'])]
    #[TestWith(['<p>First</p><span id=t></span><p>Terms</p>'])]
    public function testEmptyTargetsFollowTheNextRow(string $body): void
    {
        $this->assertPdfPages(self::NARROW.'nav::after{content:target-counter("#t",page)}',
            '<nav></nav>'.$body, ['2First', 'Terms']);
    }

    public function testReferencesCanSetRunningTitlesBookmarksAndMarkers(): void
    {
        $page = '@page{margin:40px;@top-center{content:string(Title)}}h2{break-before:page}';
        $rules = 'h1{bookmark-label:"Page " target-counter("#fees",page);'
            .'string-set:Title target-text("#fees") " " target-counter("#fees",page)}'
            .'li::marker{content:target-counter(attr(data-ref),page,upper-roman) ". "}';
        $fixed = 'h1{bookmark-label:"Page 2";string-set:Title "Fees 2"}li::marker{content:"II. "}';
        $body = '<h1>Index</h1><ul style="list-style-position:inside"><li data-ref="#fees">Rates</li></ul>'
            .'<h2 id=fees>Fees</h2>';
        self::assertSame(Pdf::html('<style>'.$page.$fixed.'</style>'.$body)->output(),
            Pdf::html('<style>'.$page.$rules.'</style>'.$body)->output());
    }

    #[TestWith(['#hidden'])]
    #[TestWith(['#nested'])]
    #[TestWith(['#missing'])]
    #[TestWith(['#title'])]
    #[TestWith(['other.html#terms'])]
    public function testMissingAndHiddenPageTargetsGiveEmptyText(string $href): void
    {
        $body = '<title id=title>Index</title><section hidden id=hidden><p id=nested>Fees</p></section>'
            .'<p id=terms>Terms</p><a href="'.$href.'">See';
        $css = '<style>a::after{content:"[" target-counter(attr(href),page) "]"}</style>';
        self::assertSame(Pdf::html($body.'[]</a>')->output(), Pdf::html($css.$body.'</a>')->output());
    }

    #[TestWith(['target-counter(attr(href), pages)', '3'])]
    #[TestWith(['target-counter("#東京", \70 ages)', '3'])]
    #[TestWith(['target-counter(attr(href), p\61 ges, decimal-leading-zero)', '03'])]
    #[TestWith(['target-counters(attr(href), pages, ".", upper-roman)', 'III'])]
    #[TestWith(['target-counters(attr(href), page, ".", lower-roman)', 'ii'])]
    #[TestWith(['target-counters(attr(href), page, "") "/" target-counter(attr(href), pages)', '2/3'])]
    #[TestWith(['attr(title, target-counter(url("#東京"), pages, Code))', 'III'])]
    public function testEachPageCounterHasOneValueAtAVisibleDestination(string $value, string $expected): void
    {
        $rules = '@counter-style Code {system:extends upper-roman} p {break-before:page}';
        $body = '<a href="#東京"></a><p id="東京">Terms</p><p>Fees</p>';
        $this->assertPdfPages($rules.'a::after {content:'.$value.'}', $body, [$expected, 'Terms', 'Fees']);
    }

    public function testTheSheetCountIncludesBlankSheetsWhenPageNumberingRestarts(): void
    {
        $rules = 'p {break-before:right; page:Notes} @page Notes {counter-set:page 7}'
            .'@page :blank {counter-increment:page 0}'
            .'a:link::after {content:target-counter(attr(href), page) "/" target-counter(attr(href), pages)}';
        $this->assertPdfPages($rules, '<a href="#x"></a><p><a name=x>Terms</a></p>', ['7/3', '', 'Terms']);
    }

    public function testGalleyAddsASheetWhenTheTotalReachesTwoDigits(): void
    {
        $rules = '@page {size:40px 20px; margin:0} a::after {content:target-counter(attr(href), pages)}';
        $body = '<a href="#x">ABC</a>'.str_repeat('<br>X', 8).'<p id=x>Z</p>';
        $this->assertPdfPages($rules, $body, ['ABC1', '1', ...array_fill(0, 8, 'X'), 'Z']);
    }

    public function testGalleyRejectsAlternatingSheetCounts(): void
    {
        $rules = '@page {size:10px 20px; margin:0} p::before {content:target-counter("#x", pages, symbols(cyclic "AB" "A"))}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Some page references kept changing between layout passes.');
        Pdf::html('<style>'.$rules.'</style><p id=x></p>');
    }

    public function testTheFinalTotalAndEstimateCanUseDifferentSymbols(): void
    {
        $rules = '@counter-style Code {system:cyclic; symbols:"一" "B"} p {break-before:page}'
            .'a::after {content:target-counter(attr(href), pages, Code)}';
        $this->assertPdfPages($rules, '<a href="#x">A</a><p id=x>X</p>', ['AB', 'X']);
    }

    public function testGalleyRejectsAnUnprintableFinalTotal(): void
    {
        $rules = '@counter-style Code {system:cyclic; symbols:"A" "一"} p {break-before:page}'
            .'a::after {content:target-counters(attr(href), pages, ".", Code)}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A character in the page reference is missing');
        Pdf::html('<style>'.$rules.'</style><a href="#x">A</a><p id=x>X</p>');
    }

    #[TestWith(['#hidden'])]
    #[TestWith(['#missing'])]
    #[TestWith(['#'])]
    #[TestWith(['other.html#x'])]
    public function testMissingAndHiddenDestinationsHaveNoPageTotal(string $href): void
    {
        $rules = 'p {break-before:page} a::after {content:"[" target-counter(attr(href), pages) "]" target-counter("#x", pages)}';
        $body = '<a href="'.$href.'"></a><p hidden id=hidden>Fees</p><p id=x>Terms</p>';
        $this->assertPdfPages($rules, $body, ['[]2', 'Terms']);
    }

    public function testPageTotalsAppearInMarkersAndRunningTitles(): void
    {
        $base = '@page {margin:40px; @top-center {content:string(Part)}} p {break-before:page}';
        $css = 'nav {string-set:Part target-counter("#x", pages)} li::marker {content:target-counters(attr(data-ref), pages, ".")}';
        $fixed = 'nav {string-set:Part "3"} li::marker {content:"3"}';
        $body = '<nav>Index</nav><ol style="list-style-position:inside"><li data-ref="#x">A</li></ol>'
            .'<p id=x>Terms</p><p>Fees</p>';
        self::assertSame(Pdf::html('<style>'.$base.$fixed.'</style>'.$body)->output(),
            Pdf::html('<style>'.$base.$css.'</style>'.$body)->output());
    }

    public function testPageReferencesPreserveElementCounters(): void
    {
        $style = '<style>ol{break-before:page}li{break-before:page}li::before{content:open-quote}li::after{content:close-quote}</style>';
        $rules = '<style>nav::before{content:target-counter("#first",list-item) "/" target-counter("#first",page)'
            .' " " target-counter("#next",list-item) "/" target-counter("#next",page)}</style>';
        $body = '<ol reversed><li id=first>First</li><li id=next>Second</li></ol>';
        self::assertSame(Pdf::html($style.'<nav>2/2 1/3</nav>'.$body)->output(),
            Pdf::html($style.$rules.'<nav></nav>'.$body)->output());
    }

    public function testPageTargetsFollowTheFirstMatchingId(): void
    {
        $rules = 'p {break-before:page} nav::after{content:target-counter("#%74erms",page)}';
        $this->assertPdfPages($rules, '<nav></nav><p id=terms>First</p><p id=terms>Second</p>', ['2', 'First', 'Second']);
    }
}
