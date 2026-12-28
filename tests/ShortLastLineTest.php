<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Layout\LineBreaker;
use PocketArc\Galley\Pdf;

final class ShortLastLineTest extends PaginationTestCase
{
    private const string CSS = 'html{font:20px/24px Courier;text-wrap:avoid-short-last-line} p{width:14ch}';
    private const string BODY = '<p>Next stop Main St</p>';
    private const string LONG = '<p>Next stop Main St by the park Next stop Main St</p>';

    #[TestWith(['html{text-wrap:avoid-short-last-line}'])]
    #[TestWith(['body{text-wrap:wrap avoid-short-last-line}'])]
    #[TestWith(['p{text-wrap:avoid-short-last-line wrap}'])]
    #[TestWith(['p{text-wrap-style:AVOID-SHORT-LAST-LINE}'])]
    #[TestWith(['p{text-wrap:nowrap avoid-short-last-line;white-space:normal}'])]
    #[TestWith(['p{text-wrap:avoid-short-last-line nowrap;text-wrap-mode:wrap}'])]
    #[TestWith(['p{--s:avoid-short-last-line;text-wrap:var(--s)}'])]
    #[TestWith(['body{text-wrap-style:avoid-short-last-line} p{text-wrap-style:inherit}'])]
    #[TestWith(['body{text-wrap:avoid-short-last-line} p{text-wrap:unset}'])]
    #[TestWith(['@supports (text-wrap:avoid-short-last-line) {p{text-wrap-style:avoid-short-last-line}}'])]
    public function testAnEarlierBreakLengthensTheLastLine(string $rule): void
    {
        [$page] = $this->pages(self::BODY, 'html{font:20px Courier} p{width:14ch}'.$rule, '');
        self::assertSame(['Next stop', 'Main St'], array_column($page, 'text'));
    }

    #[TestWith(['St Pa', ['Next stop Main', 'St Pa']])]
    #[TestWith(['St A', ['Next stop', 'Main St A']])]
    public function testTheLastLineMustUseLessThanOneThirdOfAvailableWidth(string $ending, array $expected): void
    {
        [$page] = $this->pages('<p>Next stop Main '.$ending.'</p>', self::CSS.'p{width:15ch}', '');
        self::assertSame($expected, array_column($page, 'text'));
    }

    #[TestWith(['ABC DE GHIJK L', ['ABC DE', 'GHIJK L']])]
    #[TestWith(['ABC D EFGHIJ K', ['ABC D EFGHIJ', 'K']])]
    public function testThePreviousLineMustUseAtLeastHalfOfAvailableWidth(string $text, array $expected): void
    {
        [$page] = $this->pages('<p>'.$text.'</p>', self::CSS.'p{width:12ch}', '');
        self::assertSame($expected, array_column($page, 'text'));
    }

    public function testOnlyTheLastTwoLinesMayChange(): void
    {
        $prefix = str_repeat('Next stop Main ', 25);
        [$page] = $this->pages('<p>'.$prefix.'Next stop Main St</p>', self::CSS, '');
        self::assertSame([...array_fill(0, 25, 'Next stop Main'), 'Next stop', 'Main St'], array_column($page, 'text'));
    }

    public function testLineBreaksStartInSeparateGroups(): void
    {
        [$page] = $this->pages('<p>Next stop Main St<br>Next stop Main Rd</p>', self::CSS, '');
        self::assertSame(['Next stop', 'Main St', 'Next stop', 'Main Rd'], array_column($page, 'text'));
    }

    public function testTheLastTwoLinesRetainTheirInlineStyles(): void
    {
        $body = '<p>Next stop <b>Main St by the park Next stop Main</b> St</p>';
        [$page] = $this->pages($body, self::CSS, '');
        self::assertSame(['Next stop Main', 'St by the park', 'Next stop', 'Main St'], array_column($page, 'text'));
        self::assertSame(Font::CourierBold, $page[2]->font);
        self::assertSame(Font::CourierBold, $page[3]->font);
        self::assertSame([4 => Font::Courier], $page[3]->fontChanges);
    }

    public function testTheLastLineRetainsItsTabStops(): void
    {
        $body = '<p>Next stop Main&#9;St</p>';
        [$page] = $this->pages($body, self::CSS.'p{white-space:pre-wrap;tab-size:4}', '');
        self::assertSame(['Next stop ', 'Main St'], array_column($page, 'text'));
        self::assertSame([4 => 36], $page[1]->tabAdjustments);
    }

    public function testTheFirstLineWidthAccountsForAnIndent(): void
    {
        $pages = $this->pages(self::BODY, self::CSS.'p{width:16ch;text-indent:2ch}', '@page{margin:0}');
        self::assertSame([[['Next stop', 24, 18], ['Main St', 0, 42]]], $this->lines($pages));
    }

    public function testAnInsideMarkerCountsTowardTheFirstLineWidth(): void
    {
        $body = '<ol><li>Next stop Main St</li></ol>';
        $css = self::CSS.'ol{padding:0;list-style:"1 " inside} li{width:16ch}';
        $pages = $this->pages($body, $css, '@page{margin:0}');
        self::assertSame([[['Next stop', 24, 18], ['Main St', 0, 42]]], $this->lines($pages));
        [$page] = $this->pages($body, $css.'ol{list-style:"1234567 " inside} li{width:10ch}', '');
        self::assertSame(['', 'Next stop', 'Main St'], array_column($page, 'text'));
    }

    #[TestWith(['Next stop&#160;Main St'])]
    #[TestWith(['Next <span>stop Main</span> St'])]
    public function testTheNewBreakPreservesNonbreakingSpacesAndNoWrap(string $text): void
    {
        [$page] = $this->pages('<p>'.$text.'</p>', self::CSS.'span{white-space:nowrap}', '');
        self::assertSame(['Next stop Main', 'St'], array_column($page, 'text'));
    }

    public function testAWordThatFitsIsNotSplit(): void
    {
        [$page] = $this->pages('<p>ABCDEFGHIJKLMN Z</p>', self::CSS, '');
        self::assertSame(['ABCDEFGHIJKLMN', 'Z'], array_column($page, 'text'));
    }

    public function testForcedPageBreaksRemainWithShortLines(): void
    {
        $this->assertPdfPages(self::CSS.'p + p{break-before:page}', self::BODY.self::BODY,
            ['Next stopMain St', 'Next stopMain St']);
    }

    public function testTheLastLineCanMoveToANarrowerPage(): void
    {
        $css = 'html{font:20px/24px Courier;text-wrap:avoid-short-last-line}';
        $paper = '@page{size:72px 96px;margin:0} @page :first{size:168px 24px}';
        $pages = $this->pages(self::BODY, $css, $paper);
        self::assertSame([[['Next stop', 0, 18]], [['Main', 0, 18], ['St', 0, 42]]], $this->lines($pages));
    }

    public function testLongParagraphsAreStreamedBeforeTheFinalLinesAreChosen(): void
    {
        $text = str_repeat('ABC ', 100_000).'Z';
        $lines = (new LineBreaker(Font::Courier, 20))->wrap($text, 48, false, wrapStyle: 'avoid-short-last-line');
        memory_reset_peak_usage();
        $before = memory_get_usage();
        self::assertSame('ABC', $lines->current()[0]);
        self::assertLessThan(1024 * 1024, memory_get_peak_usage() - $before);
    }

    public function testAnErrorOnALaterLineLeavesEarlierLinesAvailable(): void
    {
        $css = 'html{font:20px/24px Courier;text-wrap:avoid-short-last-line} span{white-space:nowrap}';
        $paper = '@page{size:96px 72px;margin:0} @page :first{size:60px 24px}';
        $body = '<p>Next <span>Gate 12</span> <span>Row 5</span></p>';
        self::assertSame([[['Next', 0, 18]], [['Gate 12', 0, 18], ['Row 5', 0, 42]]],
            $this->lines($this->pages($body, $css, $paper)));
    }

    public function testShortFinalLinesMatchTheReference(): void
    {
        $path = __DIR__.'/../proof/fixtures/short-last-line-';
        $test = file_get_contents($path.'print.html');
        $ref = file_get_contents($path.'ref.html');
        self::assertIsString($test);
        self::assertIsString($ref);
        self::assertSame($this->lines($this->pages($ref, '', '')), $this->lines($this->pages($test, '', '')));
    }

    public function testPdfTextIsPreservedAcrossTheNewBreak(): void
    {
        $bytes = Pdf::html('<style>'.self::CSS.'</style>'.self::LONG)->output();
        preg_match_all('/<([0-9a-f]+)> Tj/', $bytes, $text);
        self::assertSame('Next stop Main St by the park Next stop Main St', hex2bin(implode('', $text[1])));
    }

    public function testNoUnnecessaryHyphenAppearsAtTheNewBreak(): void
    {
        [$page] = $this->pages('<p>Next stop Ma&shy;in St</p>', self::CSS, '');
        self::assertSame(['Next stop', 'Main St'], array_column($page, 'text'));
    }

    public function testTheOriginalBreakRemainsAfterClipping(): void
    {
        $html = '<style>p{font:20px Courier;width:14ch;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;text-wrap-style:';
        self::assertSame(Pdf::html($html.'auto}</style>'.self::BODY)->output(),
            Pdf::html($html.'avoid-short-last-line}</style>'.self::BODY)->output());
    }

    public function testGlyphWidthsAreUsedForProportionalFonts(): void
    {
        $css = self::CSS.'p{font:15px Helvetica;width:101px;text-align:right}';
        $pages = $this->pages(self::BODY, $css, '@page{margin:0}');
        self::assertSame([[['Next stop', 37.64, 13], ['Main St', 50.15, 32]]], $this->lines($pages));
    }

    public function testTextWrapStyleAloneLeavesNoWrapInForce(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('nowrap');
        Pdf::html('<style>p{font:20px Courier;width:14ch;text-wrap:nowrap;text-wrap-style:avoid-short-last-line}</style>'.self::BODY);
    }

    public function testTheLastTwoLinesStayWithinPageBreakLimits(): void
    {
        $pages = $this->pages(self::LONG, self::CSS.'p{widows:2;orphans:2}', '@page{size:200px 72px;margin:0}');
        self::assertSame(['Next stop Main', 'St by the park'], array_column($pages[0], 'text'));
        self::assertSame(['Next stop', 'Main St'], array_column($pages[1], 'text'));
    }

    public function testTheLeaderLabelStaysOnTheSameLine(): void
    {
        [$page] = $this->pages(self::BODY, self::CSS.'p::after{content:leader(dotted) "12"}', '');
        self::assertSame(['Next stop Main', 'St..........12'], array_column($page, 'text'));
    }

    public function testInheritedSpaceRulesApplyToTheLastLines(): void
    {
        [$page] = $this->pages(self::LONG, self::CSS.'body{white-space:pre-wrap}', '');
        self::assertSame(['Next stop Main ', 'St by the park ', 'Next stop ', 'Main St'], array_column($page, 'text'));
    }
}
