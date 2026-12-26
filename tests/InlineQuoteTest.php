<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class InlineQuoteTest extends TestCase
{
    public function testUpstreamQuotePairs(): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-content/';
        $streams = [];
        foreach (['quotes-003.html', 'reference/quotes-003-ref.html'] as $file) {
            $html = file_get_contents($path.$file);
            self::assertIsString($html);
            $pdf = Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman);
            self::assertCount(2, $pdf->papers);
            preg_match_all('/^stream\n(.*?)endstream/ms', $pdf->output(), $matches);
            self::assertCount(2, $matches[1]);
            $streams[] = $matches[1];
        }
        self::assertSame($streams[1], $streams[0]);
    }

    public function testAQuotationCanStartAndEndOnDifferentSheets(): void
    {
        $path = __DIR__.'/../proof/fixtures/inline-quotes-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
    }

    public function testDefaultMarksRepeatTheInnermostPair(): void
    {
        $html = '<p><q>A <q>B <q>C</q></q> <q>D</q></q> <q>E</q></p>';
        self::assertSame(Pdf::html("<p>\"A 'B 'C'' 'D'\" \"E\"</p>")->output(), Pdf::html($html)->output());
    }

    #[TestWith(['inherit', '[A]'])]
    #[TestWith(['match-parent', '[A]'])]
    #[TestWith(['unset', '[A]'])]
    #[TestWith(['auto', '"A"'])]
    #[TestWith(['initial', '"A"'])]
    #[TestWith(['NoNe', 'A'])]
    #[TestWith(['"Up" "Down"', 'UpADown'])]
    #[TestWith(['"" ""', 'A'])]
    #[TestWith(['"0""1"', '0A1'])]
    public function testInheritanceAndInlineOverrides(string $value, string $expected): void
    {
        $html = '<style>html {quotes:"[" "]"} q {quotes:none}</style>'
            .'<div><span><q style=\'quotes:'.$value.'\'>A</q></span></div>';
        self::assertSame(Pdf::html('<div><span>'.$expected.'</span></div>')->output(), Pdf::html($html)->output());
    }

    public function testEachSideUsesItsOwnPairsAndDeclarations(): void
    {
        $css = <<<'HTML'
            <style>
              body {quotes:"[" "]" "(" ")"}
              q::before {quotes:"A" "B" "C" "D"}
              q::after {quotes:"1" "2" "3" "4"}
              @media print {q::before {quotes:inherit !important}}
              @media screen {q::after {quotes:none}}
            </style>
            HTML;
        self::assertSame(Pdf::html('<p>[a (b42</p>')->output(), Pdf::html($css.'<p><q>a <q>b</q></q></p>')->output());
    }

    public function testInvisibleMarksChangeDepthAndUnmatchedClosersKeepTheRestOfTheContent(): void
    {
        $html = <<<'HTML'
            <style>
              body {quotes:"[" "]" "(" ")"}
              p:before {content:close-quote "A" no-close-quote NO-OPEN-QUOTE open-quote}
              p:after {content:no-close-quote close-quote "Z" close-quote}
            </style>
            <p>text</p><q>next</q>
            HTML;
        self::assertSame(Pdf::html('<p>A(text]Z</p>[next]')->output(), Pdf::html($html)->output());
    }

    public function testNoneHidesTheMarksButStillNestsQuotes(): void
    {
        $css = '<style>p {quotes:none} q q {quotes:"[" "]" "(" ")"}</style>';
        $html = '<p><q>A <q>B</q></q></p>';
        self::assertSame(Pdf::html('<p>A (B)</p>')->output(), Pdf::html($css.$html)->output());
    }

    public function testAbsentBoxesAndInvalidAttributesLeaveTheDepthAlone(): void
    {
        $html = <<<'HTML'
            <style>
              body {quotes:"[" "]" "(" ")"}
              span:before {content:open-quote attr(data-label raw-string)}
              .empty:before {content:open-quote; display:none}
              .gone:before {content:open-quote}
              .gone {display:none}
              q.plain::before {content:none}
              q.plain::after {content:normal}
            </style>
            <p><span>A</span><span class="empty">B</span><span class="gone">X</span><q hidden>Y</q><q class="plain">C</q><q>D</q></p>
            HTML;
        self::assertSame(Pdf::html('<p>ABC[D]</p>')->output(), Pdf::html($html)->output());
    }

    public function testQuotedStringsAndAttributesAreLiteralAndCanMixWithCounters(): void
    {
        $html = <<<'HTML'
            <style>
              q[cite="open-quote"]::before {content:counter(n) attr(cite) open-quote; counter-increment:n}
              q::after {content:close-quote "close-quote"}
            </style>
            <p><q cite="open-quote">Title</q></p>
            HTML;
        self::assertSame(Pdf::html('<p>1open-quote"Title"close-quote</p>')->output(), Pdf::html($html)->output());
    }

    public function testOriginalTextOmitsGeneratedMarksInBookmarksAndRunningTitles(): void
    {
        $html = '<style>@page {@top-left {content:string(t)}} h2 {string-set:t content()}'
            .'q {quotes:"[" "]"}</style><h2>About <q>Orders</q></h2>';
        $reference = '<style>@page {@top-left {content:"About Orders"}} h2 {bookmark-label:"About Orders"}</style>'
            .'<h2>About [Orders]</h2>';
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    public function testExpandedMarksCountTowardTheGeneratedTextLimit(): void
    {
        $css = '<style>q {quotes:"'.str_repeat('a', 32768).'" ""} q::before {content:open-quote open-quote}</style>';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('65,535');
        Pdf::html($css.'<q>X</q>');
    }

    #[TestWith(['q {quotes:"x"}'])]
    #[TestWith(['q {quotes:"a" "b" "c"}'])]
    #[TestWith(['q {quotes:"a" "b", "c" "d"}'])]
    #[TestWith(['q {quotes:none "a" "b"}'])]
    #[TestWith(['q {quotes:revert}'])]
    #[TestWith(['q::before {content:open-quoteX}'])]
    #[TestWith(['q::after {content:close-quote()}'])]
    #[TestWith(['@page {quotes:"a" "b"}'])]
    #[TestWith(['@page {@top-left {content:open-quote}}'])]
    #[TestWith(['h1 {bookmark-label:open-quote}'])]
    #[TestWith(['q {string-set:x close-quote}'])]
    public function testInvalidRulesFailInInactiveMedia(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">'.$css.'</style><q>Text</q>');
    }

    #[TestWith(['<q cite="A" CITE="B">Text</q>'])]
    #[TestWith(['<q href="A">Text</q>'])]
    public function testInvalidAttributesFail(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }
}
