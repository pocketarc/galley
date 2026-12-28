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

    #[TestWith(['valid', 9, 8])]
    #[TestWith(['computed', 9, 8])]
    #[TestWith(['invalid', 5, 0])]
    public function testUpstreamQuoteValuesWithAndWithoutVariables(string $kind, int $count, int $supported): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-content/parsing/quotes-'.$kind.'.html');
        self::assertIsString($html);
        $pattern = '/test_'.$kind.'_value\("quotes", (["`])(.+?)\1(?:, "[^"]+")?\);/';
        self::assertSame($count, preg_match_all($pattern, $html, $cases, PREG_SET_ORDER));
        $accepted = 0;
        foreach ($cases as [, , $raw]) {
            $value = json_decode('"'.str_replace('"', '\"', $raw).'"', flags: JSON_THROW_ON_ERROR);
            self::assertIsString($value);
            $outside = str_contains($value, "\u{2005}");
            $expected = $kind === 'invalid' || $outside ? null : match (strtolower($value)) {
                'auto' => "\"A'B'\"",
                'none' => 'AB',
                'match-parent' => '[A(B)]',
                '"“" "”" "‘" "’"' => '“A‘B’”',
                '"»" ""' => '»A»B',
                default => self::fail($value),
            };
            foreach (['quotes:'.$value, '--marks:'.$value.';quotes:var(--marks)'] as $rule) {
                $doc = '<style>body {quotes:"[" "]" "(" ")"} p {'.$rule.'}</style><p><q>A<q>B</q></q></p>';
                try {
                    $pdf = Pdf::html($doc)->output();
                } catch (InvalidArgumentException $error) {
                    self::assertNull($expected, $rule);
                    self::assertStringContainsString($outside ? 'supported text range' : 'Unsupported CSS declaration',
                        $error->getMessage());
                    continue;
                }
                self::assertNotNull($expected, $rule);
                self::assertSame(Pdf::html('<p>'.$expected.'</p>')->output(), $pdf, $rule);
                ++$accepted;
            }
        }
        self::assertSame(2 * $supported, $accepted);
    }

    public function testVariableQuotePairsKeepTheirDepthAcrossSheets(): void
    {
        $path = __DIR__.'/../proof/fixtures/quote-variables-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
    }

    #[TestWith(['quotes:var(--missing)', '[A]'])]
    #[TestWith(['--pair:var(--pair);quotes:var(--pair)', '[A]'])]
    #[TestWith(['quotes:var(--missing,"(" ")")', '(A)'])]
    #[TestWith(['--pair:none;quotes:var(--pair)!important;quotes:auto', 'A'])]
    #[TestWith(['--pair:"!";quotes:var(--pair);quotes:auto', '"A"'])]
    #[TestWith(['--end:"!";quotes:var(--start) var(--end)', 'OpenA!'])]
    public function testVariableQuotePairsFollowTheCascade(string $rule, string $expected): void
    {
        $style = '<style>body {--start:"Open";quotes:"[" "]"} q {quotes:none}</style>';
        $html = $style.'<p><q style=\''.$rule.'\'>A</q></p>';
        self::assertSame(Pdf::html('<p>'.$expected.'</p>')->output(), Pdf::html($html)->output());
    }

    public function testVariableQuoteMarksOnGeneratedTextAndMarkers(): void
    {
        $css = 'p {--left:"[" "]";--right:"(" ")"} p::before {content:open-quote;quotes:var(--left)}'
            .'p::after {content:close-quote;quotes:var(--right)}';
        self::assertSame(Pdf::html('<p>[A)</p>')->output(), Pdf::html('<style>'.$css.'</style><p>A</p>')->output());
        $list = '<style>li {--pair:"[" "]";list-style-position:inside}'
            .'li::marker {quotes:var(--pair);content:open-quote counter(list-item) close-quote " "}</style><ol><li>A</li></ol>';
        $reference = str_replace('quotes:var(--pair)', 'quotes:"[" "]"', $list);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($list)->output());
    }

    #[TestWith(['q {--pair:"start";quotes:var(--pair,none)}'])]
    #[TestWith(['q {quotes:var(--pair,"a" "b", "c" "d")}'])]
    #[TestWith(['q::after {quotes:var(--pair,none "a" "b")}'])]
    #[TestWith(['@page {quotes:var(--pair,"A")}'])]
    #[TestWith(['@page {@top-left {content:"A";quotes:var(--pair,none "A" "B")}}'])]
    public function testInvalidVariableQuotePairsAreRejected(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$rule.'</style><p><q>A</q></p>');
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
    #[TestWith(['q::before {content:open-quoteX}'])]
    #[TestWith(['q::after {content:close-quote()}'])]
    #[TestWith(['@page {quotes:"a"}'])]
    #[TestWith(['@page {@top-left {quotes:"a" "b" "c"}}'])]
    #[TestWith(['@page {@top-left {content:open-quoteX}}'])]
    #[TestWith(['@page {@top-left {content:close-quote()}}'])]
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
