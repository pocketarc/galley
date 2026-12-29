<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Pdf;

final class GeneratedLeaderTest extends PaginationTestCase
{
    private const string PAGE = '@page {size:120px 150px; margin:0} body {font:20px/25px Courier}';
    private const string ENTRY = 'target-text(attr(href)) leader(dotted) target-counter(attr(href), page)';
    private const string BODY = '<nav><a href="#x"></a></nav><p id=x>Fees</p>';

    public function testGeneratedEntriesMatchFixedText(): void
    {
        $input = file_get_contents(__DIR__.'/../proof/fixtures/generated-leaders-print.html');
        $reference = file_get_contents(__DIR__.'/../proof/fixtures/leaders-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        $pdf = Pdf::html($input, internalLinks: true);
        self::assertCount(3, $pdf->papers);
        self::assertSame(2, substr_count($pdf->output(), '/Subtype /Link'));
        self::assertSame(Pdf::html($reference, internalLinks: true)->output(), $pdf->output());
    }

    #[TestWith([self::ENTRY])]
    #[TestWith(['var(--entry)'])]
    #[TestWith(['target-text(attr(href)) var(--dots) target-counter(attr(href), page)'])]
    public function testOneRuleCanGenerateTheTitleLeaderAndPageNumber(string $entry): void
    {
        $css = self::PAGE.':root {--entry:'.self::ENTRY.'; --dots:leader(dotted)} a::after {content:'.$entry.'}'
            .'p {break-before:page} @page :left {counter-set:page 12}';
        $this->assertPdfPages($css, self::BODY, ['Fees....12', 'Fees']);
    }

    #[TestWith(['', 'Fees.....1'])]
    #[TestWith(['title="Rates"', 'Rates....1'])]
    #[TestWith(['title=""', '1'])]
    public function testLeadersMatchTheSelectedAttributeFallback(string $attribute, string $expected): void
    {
        $css = self::PAGE.'a::after {content:attr(title, attr(data-title, target-text(attr(href)))) leader(dotted) counter(page)}';
        $body = '<nav><a href="#x" '.$attribute.'></a></nav><p id=x>Fees</p>';
        $this->assertPdfPages($css, $body, [$expected.'Fees']);
    }

    public function testQuoteDepthAndCountersStayIntactAcrossLeaders(): void
    {
        $css = self::PAGE.'p {counter-reset:Part 2} p::after {quotes:"[" "]";'
            .'content:open-quote counter(Part) leader(solid) counter(Part) close-quote}';
        $this->assertPdfPages($css, '<p></p>', ['[2______2]']);
    }

    public function testReferencesToGeneratedEntriesExcludeThePattern(): void
    {
        $css = self::PAGE.'h2 {bookmark-label:content(after); string-set:Title content(after)}'
            .'h2::after {content:"Fees" leader(dotted) "12"} p::before {content:target-text("#x", after)}'
            .'@page {margin-top:30px; @top-center {content:string(Title)}}';
        $body = '<h2 id=x></h2><p>X</p>';
        $this->assertPdfPages($css, $body, ['Fees....12Fees12XFees12']);
        $pdf = Pdf::html('<style>'.$css.'</style>'.$body);
        self::assertStringContainsString('/Title <'.bin2hex('Fees12').'>', $pdf->output());
    }

    #[TestWith([self::ENTRY, 'X'])]
    #[TestWith(['"Fees" leader(dotted) target-counter(attr(href), page)', 'XFees'])]
    #[TestWith(['"Fees" leader(dotted) ""', 'XFees'])]
    public function testNoDotsAppearForMissingDestinations(string $content, string $expected): void
    {
        $this->assertPdfPages(self::PAGE.'a::after {content:'.$content.'}', '<a href="#x">X</a>', [$expected]);
    }

    public function testGeneratedTitlesWrapBeforeTheLeader(): void
    {
        $css = 'p::after {content:"Contents Terms" leader(dotted) "12"}';
        [$page] = $this->pages('<p></p>', $css, self::PAGE);
        self::assertSame(['Contents', 'Terms...12'], array_column($page, 'text'));
    }

    public function testLinksAndStylesApplyToTheEntireEntryIncludingTheLeader(): void
    {
        $html = '<style>'.self::PAGE.'a::after {color:red; text-decoration:underline; content:'.self::ENTRY.'}'
            .'p {break-before:page}</style>'.self::BODY;
        $reference = str_replace(self::ENTRY, '"Fees.....2"', $html);
        self::assertSame(Pdf::html($reference, internalLinks: true)->output(), Pdf::html($html, internalLinks: true)->output());
    }

    public function testTheLabelCanReferToAnotherGeneratedEntry(): void
    {
        $css = self::PAGE.'a::after {content:"See" leader(dotted) target-text(attr(href), after)}'
            .'p::after {content:"A" leader(solid) "B"}';
        $this->assertPdfPages($css, self::BODY, ['See.....ABFeesA____B']);
    }

    #[TestWith(['p::after {content:"A" leader(dotted)}'])]
    #[TestWith(['p::after {content:"A" leader(dotted) "B" leader(solid) "X"}'])]
    #[TestWith(['p::after {content:attr(title, "A" leader(dotted) "B")}'])]
    #[TestWith(['p::before {content:"A" leader(dotted) "B"}'])]
    #[TestWith(['p::after {display:block; content:"A" leader(dotted) "B"}'])]
    #[TestWith(['li::marker {content:"A" leader(dotted) "B"}'])]
    #[TestWith(['p {string-set:Title "A" leader(dotted) "B"}'])]
    #[TestWith(['p {bookmark-label:"A" leader(dotted) "B"}'])]
    public function testInvalidLeaderPositionsFail(string $rules): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$rules.'</style><p>A</p><ol><li>B</li></ol>');
    }

    public function testTheTextLimitAppliesToBothSidesOfTheLeaderCombined(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('65,535');
        $css = 'a::after {content:attr(title) leader(dotted) target-text(attr(href), after)} p::after {content:"AB"}';
        Pdf::html('<style>'.$css.'</style><a title="'.str_repeat('X', 65534).'" href="#x"></a><p id=x></p>');
    }

    public function testLeaderPositionIsCorrectForDeferredTitles(): void
    {
        $css = self::PAGE.'a::after {content:target-text(attr(href), before) leader(dotted) target-counter(attr(href), page)}'
            .'p::before {content:"Café"} p {break-before:page}';
        $html = '<style>'.$css.'</style>'.self::BODY;
        $reference = str_replace('target-text(attr(href), before) leader(dotted) target-counter(attr(href), page)', '"Café.....2"', $html);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    public function testForcedBreaksRemainInGeneratedTitlesWithLeaders(): void
    {
        $css = 'p::after {white-space:pre; content:"ABC\A Terms" leader(dotted) "12"}';
        [$page] = $this->pages('<p></p>', $css, self::PAGE);
        self::assertSame(['ABC', 'Terms...12'], array_column($page, 'text'));
    }

    public function testCircularReferencesAreDetectedEvenWithALeader(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('refers to itself');
        Pdf::html('<style>p::after {content:target-text("#x", after) leader(dotted) "12"}</style><p id=x>X</p>');
    }

    public function testGeneratedPageNumberIsAtItsMeasuredPosition(): void
    {
        $css = '@page {size:141px 120px; margin:0} body {font:18px/24px Times; word-spacing:2px}'
            .'p::after {content:"Terms" leader(space) "12"}';
        $pdf = Pdf::html('<style>'.$css.'</style><p></p>')->output();
        self::assertMatchesRegularExpression('/1 0 0 1 92\.25 [\d.]+ Tm\n<3132> Tj/', $pdf);
    }

    public function testGeneratedEntriesUseTheWidthOfEachSheet(): void
    {
        $css = self::PAGE.'@page {height:25px} @page :right {width:72px} @page :first {counter-set:page 10}'
            .'a::after {content:'.self::ENTRY.'}';
        $body = '<nav><a href="#x"></a></nav><p id=x>First Fees</p>';
        $this->assertPdfPages($css, $body, ['First', 'Fees....12', 'First', 'Fees']);
    }
}
