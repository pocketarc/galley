<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\InitialView;
use PocketArc\Galley\Pdf;

final class MarginTargetTest extends PaginationTestCase
{
    private const string PAGES = '@page Notes {counter-set:page 7} p {page:Notes; break-before:right}';
    private const string BODY = '<nav id=t>Index</nav><p id=x>Fees</p>';

    public function testPageMarginsUseTheDestinationTextAndItsGeneratedLabels(): void
    {
        $value = 'target-text("#x", before) target-text(url(#x), content) target-text(url("#x"), after)';
        $html = '<style>p::before {content:"Prefix"} p::after {content:"Suffix"} nav {string-set:Title content()}'
            .'@page {@top-center {content:string(Title) " / " open-quote '.$value.' close-quote}}</style>'
            .'<nav>Index</nav><p id=x>Late <b>fees</b></p>';
        self::assertSame(Pdf::html(str_replace($value, '"PrefixLate feesSuffix"', $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['target-counter("#x", page)', '7'])]
    #[TestWith(['target-counter(url(#x), pages)', '3'])]
    #[TestWith(['target-counters("#x", page, ".", lower-roman)', 'vii'])]
    #[TestWith(['target-counters("#x", pages, ".", Code)', 'III'])]
    #[TestWith(['target-text("#x", first-letter)', 'F'])]
    #[TestWith(['target-text("#x") ", p. " target-counter("#x", page)', 'Fees, p. 7'])]
    public function testPageMarginsUseTheDestinationPageAndSheetCount(string $value, string $expected): void
    {
        $css = self::PAGES.'@counter-style Code {system:extends upper-roman}'
            .'@page {@bottom-center {counter-set:page 9; content:'.$value.'}}';
        $this->assertPdfPages($css, self::BODY, ['Index'.$expected, $expected, 'Fees'.$expected]);
    }

    #[TestWith(['target-counters("#x", Part, ".")'])]
    #[TestWith(['var(--ref, target-counters("#x", Part, "."))'])]
    public function testMarginBoxesUseElementCountersAtTheDestination(string $value): void
    {
        $css = 'body {counter-reset:Part 2} section {counter-reset:Part 3}'
            .'@page {@top-center {counter-set:Part 7; content:'.$value.' "/" counter(Part)}}';
        $this->assertPdfPages($css, '<section><p id=x>Fees</p></section>', ['Fees2.3/7']);
    }

    public function testPageMarginsResolveReferencesFromVariablesOnEachSheet(): void
    {
        $css = self::PAGES.':root {--ref:target-counter("#x", page)} @page {@top-center {content:var(--ref)}}'
            .'@page :blank {--ref:target-text("#t", first-letter)}'
            .'@page Notes {@top-center {--ref:target-counter("#t", page)}}';
        $this->assertPdfPages($css, self::BODY, ['Index7', 'I', 'Fees1']);
    }

    #[TestWith(['#missing'])]
    #[TestWith(['#hidden'])]
    #[TestWith(['#nested'])]
    #[TestWith(['other.html#x'])]
    public function testPageMarginsSkipMissingAndHiddenDestinations(string $url): void
    {
        $css = '@page {@top-center {content:"[" target-text("'.$url.'") target-counter("'.$url.'", page)'
            .' target-counter("'.$url.'", pages) target-text("'.$url.'", first-letter) "]"}}';
        $this->assertPdfPages($css, '<section hidden id=hidden><p id=nested>Fees</p></section><p id=x>Terms</p>', ['Terms[]']);
    }

    #[TestWith(['target-text(attr(href))'])]
    #[TestWith(['target-counter(attr(data-ref url), page)'])]
    #[TestWith(['target-counters(attr(href), Part, ".")'])]
    public function testPageMarginsRejectAttributeReferences(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Galley does not support this content in a page margin box.');
        Pdf::html('<style>@page {@top-left {content:'.$value.'}}</style>A');
    }

    #[TestWith(['target-counter("#x", page) "/" target-counter("#x", pages)'])]
    #[TestWith(['var(--ref, target-counter("#x", page) "/" target-counter("#x", pages))'])]
    public function testPageMarginsUseTheFinalLayoutAfterBodyTextReflows(string $value): void
    {
        $css = '@page {size:120px 60px; margin:20px 40px; @top-center {font-size:10px; content:'.$value.'}}'
            .'nav::after {content:counter(pages)}';
        $body = '<nav>ABC</nav>'.str_repeat('<p>X</p>', 8).'<p id=x>Fees</p>';
        $pdf = Pdf::html('<style>'.$css.'</style>'.$body);
        self::assertCount(11, $pdf->papers);
        self::assertSame(Pdf::html('<style>'.str_replace($value, '"11/11"', $css).'</style>'.$body)->output(), $pdf->output());
    }

    public function testMarginReferencesPreservePageLabelsAndInternalLinks(): void
    {
        $target = 'target-counter("#東京", page, lower-roman)';
        $html = '<style>'.self::PAGES.'@page {@top-left {content:counter(page) "/" '.$target.'}}'
            .'</style><a href="#東京">Index</a><p id="東京">Fees</p>';
        $render = static fn (string $source) => Pdf::html($source, internalLinks: true,
            namedDestinations: ['東京'], initialView: new InitialView(target: '東京'));
        self::assertSame($render(str_replace($target, '"vii"', $html))->output(), $render($html)->output());
    }

    public function testPageMarginsUseOnlyTheSelectedReferences(): void
    {
        $css = self::PAGES.'@page {--ref:"#x"; @top-center {content:target-counter(var(--ref), page)}}'
            .'@page :blank {--ref:"#t"} @page Notes {@top-center {content:none}}';
        $this->assertPdfPages($css, self::BODY, ['Index7', '1', 'Fees']);
    }

    public function testMarginReferencesCollapseWhitespaceBeforeCheckingTheLineWidth(): void
    {
        $css = 'body {counter-reset:Part 2} section {counter-reset:Part 3}'
            .'@page {size:220px 200px; margin:40px; @top-center {content:target-counters("#x", Part, "'.str_repeat(' ', 1000).'")}}';
        $this->assertPdfPages($css, '<section><p id=x>Fees</p></section>', ['Fees2 3']);
    }

    public function testMarginReferencesCountRepeatedTextTowardTheLineWidth(): void
    {
        $css = '@page {size:120px 160px; margin:40px 0; @top-center {content:'.str_repeat('target-text("#x") ', 4).'}}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The text in the page margin must fit on one line');
        Pdf::html('<style>'.$css.'</style><p id=x>Fees</p>');
    }

    public function testPageMarginsMatchFixedTextAcrossBlankSheets(): void
    {
        $input = file_get_contents(__DIR__.'/../proof/fixtures/margin-targets-print.html');
        $reference = file_get_contents(__DIR__.'/../proof/fixtures/margin-targets-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        $pdf = Pdf::html($input);
        self::assertCount(3, $pdf->papers);
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
    }

    public function testUnusedPageRulesDoNotChangeTheLayout(): void
    {
        $css = '@page {@top-center {content:target-counter("#x", page); content:none}}'
            .'@page :nth(4) {@top-center {content:var(--ref, target-text("#x", first-letter))}}';
        self::assertSame(Pdf::html(self::BODY)->output(), Pdf::html('<style>'.$css.'</style>'.self::BODY)->output());
    }

    public function testPageMarginsKeepTheFinalLetterAndNumberAfterAReset(): void
    {
        $css = '@page {counter-set:page 7; @top-center {content:target-text("#x", first-letter) "/" target-counter("#x", page)}}';
        $this->assertPdfPages($css, '<nav>Index</nav><p id=x lang=nl>IJssel</p>', ['IndexIJsselIJ/7']);
    }

    public function testPageMarginsCanUseNamedAnchorsAndUnicodeIds(): void
    {
        $css = '@page {@bottom-center {content:target-text("#東京") " / " target-text(url(#x))}}';
        $this->assertPdfPages($css, '<nav id="東京">Index</nav><p><a name=x>Fees</a></p>', ['IndexFeesIndex / Fees']);
    }
}
