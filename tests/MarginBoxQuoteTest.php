<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Pdf;

final class MarginBoxQuoteTest extends TestCase
{
    public function testEachMarginBoxStartsAtTheOutermostQuotationLevelOnEveryPage(): void
    {
        $html = <<<'HTML'
            <html style='quotes:"[" "]" "(" ")"'>
            <style>
              p::before { content: open-quote }
              p + p { break-before: page }
              @page {
                @top-left { content: open-quote "A" }
                @bottom-left { content: close-quote open-quote "B" close-quote }
              }
            </style>
            <p><q>X</q></p><p><q>Y</q></p>
            HTML;
        $reference = '<style>p + p {break-before:page}'
            .'@page {@top-left {content:"[A"} @bottom-left {content:"[B]"}}</style>'
            .'<p>[(X)</p><p>((Y)</p>';
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
    }

    #[TestWith(['inherit', 'unset', '[A(B)]'])]
    #[TestWith(['var(--missing)', 'match-parent', '[A(B)]'])]
    #[TestWith(['var(--pair)', 'inherit', '«A«B»»'])]
    #[TestWith(['var(--pair)', 'var(--missing)', '«A«B»»'])]
    #[TestWith(['none', 'inherit', 'AB'])]
    #[TestWith(['"X" "Y"', 'NoNe', 'AB'])]
    #[TestWith(['none', 'var(--missing, "Open" "End" "" "")', 'OpenABEnd'])]
    #[TestWith(['auto', 'match-parent', "\"A'B'\""])]
    #[TestWith(['none', 'initial', "\"A'B'\""])]
    #[TestWith(['initial', 'var(--pair,auto)', '«A«B»»'])]
    public function testPageAndMarginBoxRulesOverrideTheRootQuotePairs(string $page, string $box, string $expected): void
    {
        $html = '<style>html {--pair:"«" "»";quotes:"[" "]" "(" ")"} body {quotes:none}'
            .'@page {quotes:'.$page.';@top-left {quotes:'.$box.';'
            .'content:open-quote "A" open-quote "B" close-quote close-quote}}</style>X';
        $literal = str_replace('"', '\"', $expected);
        self::assertSame(Pdf::html('<style>@page {@top-left {content:"'.$literal.'"}}</style>X')->output(),
            Pdf::html($html)->output());
    }

    public function testSilentQuotesAndUnmatchedClosingQuotesPreserveTheRestOfTheLabel(): void
    {
        $html = <<<'HTML'
            <style>
              @page {
                quotes: "[" "]" "(" ")";
                @top-center {
                  content: no-close-quote close-quote "A" NO-OPEN-QUOTE OPEN-QUOTE
                    open-quote "B" close-quote no-close-quote "C" CLOSE-QUOTE close-quote;
                }
              }
            </style>
            HTML;
        self::assertSame(Pdf::html('<style>@page {@top-center {content:"A((B)C]"}}</style>')->output(),
            Pdf::html($html)->output());
    }

    public function testQuotedRunningTitlesAndPageCountersDetermineTheMarginBoxWidth(): void
    {
        $html = <<<'HTML'
            <style>
              h2 { string-set: section content() }
              h2 + h2 { break-before: page }
              @page {
                --label: open-quote string(section) " " counter(page, lower-roman) close-quote;
                quotes: "“" "”";
                @top-center { width: max-content; background: yellow; content: var(--label) }
              }
            </style>
            <h2>Orders</h2><h2>Returns</h2>
            HTML;
        $reference = str_replace('content: var(--label)',
            'content: "“" string(section) " " counter(page, lower-roman) "”"', $html);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    public function testGeneratedQuotationMarksHaveAByteLimitPerMarginBox(): void
    {
        $html = '<style>@page {quotes:"'.str_repeat(' ', 32768).'" "'.str_repeat(' ', 32767).'";'
            .'@top-left {content:open-quote "A" close-quote}}</style>';
        self::assertSame(Pdf::html('<style>@page {@top-left {content:"A"}}</style>')->output(),
            Pdf::html($html)->output());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('65,535');
        Pdf::html(str_replace('close-quote', 'open-quote', $html));
    }

    public function testQuotePairsVaryByPageSelector(): void
    {
        $html = <<<'HTML'
            <style>
              @page { quotes: "[" "]"; @top-left { content: open-quote counter(page) close-quote } }
              @page :first { quotes: "(" ")" }
              @page :left { quotes: none }
              @page last { @top-left { quotes: "«" "»" } }
              p + p { break-before: page }
              p:last-child { page: last }
            </style>
            <p>A</p><p>B</p><p>C</p>
            HTML;
        $reference = str_replace('open-quote counter(page) close-quote', 'counter(page)', $html);
        $reference = str_replace('</style>', '@page :first {@top-left {content:"(" counter(page) ")"}}'
            .'@page last {@top-left {content:"«" counter(page) "»"}}</style>', $reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    public function testQuotationMarksAreNormalizedWithTheRestOfTheLabel(): void
    {
        $html = '<style>@page {@top-left {quotes:"  [  " "  ]  ";content:open-quote "  A  " close-quote}}</style>';
        self::assertSame(Pdf::html('<style>@page {@top-left {content:"[ A ]"}}</style>')->output(),
            Pdf::html($html)->output());
    }
}
