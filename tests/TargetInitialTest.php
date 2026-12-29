<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\GeneratedText;
use PocketArc\Galley\Css\Tokenizer;
use PocketArc\Galley\Html\Markup;
use PocketArc\Galley\Pdf;

final class TargetInitialTest extends PaginationTestCase
{
    public function testTheIndexMatchesLiteralInitialsAndPageNumbers(): void
    {
        $input = file_get_contents(__DIR__.'/../proof/fixtures/target-initials-print.html');
        $reference = file_get_contents(__DIR__.'/../proof/fixtures/target-initials-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        $pdf = Pdf::html($input);
        self::assertCount(2, $pdf->papers);
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
    }

    private function check(string $body, string $expected, string $rules = ''): void
    {
        $style = '<style>'.$rules.'</style>';
        $label = '<style>nav::after{content:"[" target-text(attr(data-ref url), FIRST-LETTER) "]"}</style>';
        $nav = '<nav data-ref="#a">';
        self::assertSame(Pdf::html($style.$nav.'['.htmlspecialchars($expected).']</nav>'.$body)->output(),
            Pdf::html($style.$label.$nav.'</nav>'.$body)->output());
    }

    #[TestWith(['<h2 id=a>(A)ppendix</h2>', '(A)'])]
    #[TestWith(['<p id=a>... A</p>', '... A'])]
    #[TestWith(['<p id=a style="width:32px">... A</p>', ''])]
    #[TestWith(['<p id=a>...<br>Later</p>', ''])]
    #[TestWith(["<pre id=a>\n\nLater</pre>", ''])]
    #[TestWith(['<section id=a><p hidden>Notes</p><p>Terms</p></section>', 'T'])]
    #[TestWith(['<p id=a><span style="display:block">...</span>Apples</p>', ''])]
    #[TestWith(['<p id=a><q>Apples</q></p>', '"A'])]
    #[TestWith(['<h2 id=a style="text-transform:uppercase">apples</h2>', 'a'])]
    #[TestWith(['<h2 id=a>3:45</h2>', '3:'])]
    #[TestWith(['<p id=a>$120</p>', '$'])]
    #[TestWith(['<p id=a>Apples</p><p id=a>Oranges</p>', 'A'])]
    #[TestWith(['<div id=a><p lang=nl><i>i</i>jssel</p></div>', 'ij'])]
    #[TestWith(['<p id=a><span lang=nl>i</span><span lang=en>j</span></p>', 'i'])]
    public function testReferencesReadTheFirstFormattedLine(string $body, string $expected): void
    {
        $this->check($body, $expected);
    }

    #[TestWith(['<span id=a lang=nl><i>i</i>jssel</span>', 'ij'])]
    #[TestWith(['<section lang=nl-NL><span id=a>IJmuiden</span></section>', 'IJ'])]
    #[TestWith(['<span id=a lang=nl>I<span lang="">J</span>ssel</span>', 'I'])]
    #[TestWith(['<span id=a lang=nl>I<br>Jssel</span>', 'I'])]
    #[TestWith(['<span id=a lang=en>IJssel</span>', 'I'])]
    #[TestWith(['<span id=a lang=en>(<b lang=nl>IJ!</b>)</span>', '(IJ!)'])]
    public function testInlineInitialsUseTheLanguageOfEachLetter(string $body, string $expected): void
    {
        $this->check($body, $expected);
    }

    public function testInitialsCanComeFromGeneratedLabels(): void
    {
        $this->check('<h2 id=a>Terms</h2><p id=b>Fees</p>', '2.',
            'h2::before{content:target-text("#b",before) " "}p::before{content:"2. "}');
        $this->check('<span id=a>Fees</span>', 'P', 'span::before{content:"Part 2. ";color:green}');
        $this->check('<h2 id=a>Notes</h2>', '3.', 'body{counter-reset:Part 2}h2::before{counter-increment:Part;content:counter(Part) ". "}');
    }

    public function testAReferenceCanUseTheSameElementsInitial(): void
    {
        $this->assertPdfPages('p::after{content:" / " target-text("#a",first-letter)}', '<p id=a>Fees</p>', ['Fees / F']);
    }

    public function testReferencesUseTheFirstLineEvenWhenItIsBlank(): void
    {
        $rules = '@page{size:130px 25px;margin:0}body{font:20px/25px Courier}'
            .'nav::after{content:"[" target-text(url("#a"),first-letter) "]"}';
        $this->assertPdfPages($rules, '<nav></nav><p id=a><br>Later</p>', ['[]', '', 'Later']);
    }

    #[TestWith(['<p id=b>Fees</p>'])]
    #[TestWith(['<p hidden id=a>Fees</p>'])]
    #[TestWith(['<section hidden><p id=a>Fees</p></section>'])]
    #[TestWith(['<p id=a></p><h2>Terms</h2>'])]
    #[TestWith(['<span id=a></span>Terms'])]
    public function testMissingOrHiddenDestinationsGiveEmptyInitials(string $body): void
    {
        $this->check($body, '');
    }

    public function testInitialsCanSetBookmarksRunningTitlesAndMarkers(): void
    {
        $page = '@page{margin:40px;@top-center{content:string(Title)}}';
        $rules = 'h1{bookmark-label:target-text("#a",first-letter);string-set:Title target-text(url(#a),first-letter)}'
            .'li::marker{content:target-text(attr(data-ref),first-letter) ". "}';
        $fixed = 'h1{bookmark-label:"IJ";string-set:Title "IJ"}li::marker{content:"IJ. "}';
        $body = '<h1>Index</h1><ul style="list-style-position:inside"><li data-ref="#a">Rates</li></ul>'
            .'<h2 id=a lang=nl>IJssel</h2>';
        self::assertSame(Pdf::html('<style>'.$page.$fixed.'</style>'.$body)->output(),
            Pdf::html('<style>'.$page.$rules.'</style>'.$body)->output());
    }

    public function testInitialsAndPageNumbersSettleTogether(): void
    {
        $rules = '@page{size:60px 50px;margin:0}@page:first{counter-reset:page 9}body{font:20px/25px Courier}'
            .'a::after{content:target-text(attr(href),first-letter) " " target-counter(attr(href),page)}';
        $this->assertPdfPages($rules, '<a href="#a">See</a><p id=a>Terms</p>', ['SeeT11', 'Terms']);
    }

    #[TestWith(['p {string-set:t target-text("#x", first-letter)}'])]
    #[TestWith(['p {bookmark-level:1; bookmark-label:target-text("#x", first-letter)}'])]
    #[TestWith(['div::before {content:target-text("#x", first-letter)}'])]
    public function testGalleyShowsThePageNumberHintWhenPageNumbersAlternateAndTheInitialStaysTheSame(
        string $rule,
    ): void {
        $css = '@page {size:50px 20px; margin:0} @page:first {counter-set:page 10} @page:left {counter-set:page 2}'
            .'p::after {content:" " counter(page)}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Some page references kept changing between layout passes.');
        Pdf::html('<style>'.$css.$rule.'</style><p id=x>ABC</p><div></div>');
    }

    #[TestWith(['bookmark-level:1; bookmark-label:target-text("#x", first-letter)'])]
    #[TestWith(['string-set:t target-text("#x", first-letter)'])]
    public function testGalleyShowsThePageNumberHintWhenSheetCountsAlternateAndTheInitialAppearsOnlyInALabel(
        string $declaration,
    ): void {
        $css = '@page {size:10px 20px; margin:0} p::before {content:counter(pages, symbols(cyclic "AB" "B"))}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Some page references kept changing between layout passes.');
        Pdf::html('<style>'.$css.'p {'.$declaration.'}</style><p id=x></p>');
    }

    public function testGalleyShowsTheFirstLetterHintWhenAnInitialInBodyTextChangesAndPageReferencesStayTheSame(): void
    {
        $css = 'p::before {content:"(" target-text("#x", first-letter)} p::after {content:counter(page)}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cross-references did not settle. Check whether the initial changes its source line.');
        Pdf::html('<style>'.$css.'</style><p id=x>Apples</p>');
    }

    public function testInitialsThatKeepChangingFail(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cross-references did not settle. Check whether the initial changes its source line.');
        Pdf::html('<style>p::before{content:"(" target-text("#a",first-letter)}</style><p id=a>Apples</p>');
    }

    public function testReferencesSkipUnusedAttributeFallbacks(): void
    {
        $element = Markup::parse('<p title=""></p>')->querySelector('p');
        self::assertNotNull($element);
        $strings = [];
        $value = Tokenizer::prepare('attr(data-ref, attr(title, target-text("#a", first-letter) target-counter("#a", page)))', $strings);
        $text = GeneratedText::parse($value, $strings, pseudo: true);
        self::assertNotNull($text);
        self::assertSame([], $text->targets($element));
        $element->removeAttribute('title');
        self::assertCount(2, $text->targets($element));
    }

    public function testPunctuationMatchesTheUpstreamExamples(): void
    {
        foreach (FirstLetterContentTest::upstreamPunctuationExamples() as [$text, $expected]) {
            $this->check('<p id=a>'.$text.'</p>', $expected);
        }
    }
}
