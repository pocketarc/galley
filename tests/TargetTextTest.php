<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class TargetTextTest extends PaginationTestCase
{
    public function testForwardAndBackwardReferencesMatchLiteralText(): void
    {
        $input = file_get_contents(__DIR__.'/../proof/fixtures/target-text-print.html');
        $reference = file_get_contents(__DIR__.'/../proof/fixtures/target-text-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        $pdf = Pdf::html($input);
        self::assertCount(2, $pdf->papers);
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
        self::assertStringContainsString('/Title <'.bin2hex('Payment terms').'>', $pdf->output());
    }

    #[TestWith(['data-ref.id', 'data-ref\.id'])]
    #[TestWith(['data-ref:id', 'DATA-REF\3a id'])]
    #[TestWith(['data-先', 'data-\5148'])]
    #[TestWith(['data-先', 'data-先'])]
    #[TestWith(['data-x)y', 'data-x\)y'])]
    public function testEscapedAttributeNamesWorkInTargetReferences(string $attribute, string $name): void
    {
        $body = '<p id=terms>Terms</p>';
        $css = '<style>p {counter-set:part 3} nav::after {content:target-text(attr(|'.$name.'  url))'
            .' " " target-counter(attr('.$name.'), part)}</style>';
        $link = '<nav '.$attribute.'="#terms"></nav>';
        $reference = '<nav>Terms 3</nav>'.$body;
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($css.$link.$body)->output());
    }

    #[TestWith(['target-text("#Terms")'])]
    #[TestWith(['target-text(url(#Terms))'])]
    #[TestWith(['target-text(url( "#Terms" ), content)'])]
    #[TestWith(['TaRgEt-TeXt( UrL( #Terms ) , CoNtEnT )'])]
    #[TestWith(['target-text( "\23 Terms" )'])]
    #[TestWith(['target-text(attr(data-id))'])]
    #[TestWith(['target-text(ATTR( |DATA-id URL ))'])]
    #[TestWith(['attr(title, attr(data-other, target-text(attr(data-id))))'])]
    public function testTargetTextUsesTheOriginalVisibleText(string $value): void
    {
        $css = '<style>section {text-transform:uppercase} b::before {content:"1. "} i::after {content:"!"}'
            .'[hidden].show {display:inline}</style>';
        $body = '<section id="Terms"><p>  Payment <b>ter&shy;ms</b> <span hidden>Notes</span></p>'
            .'<p><i>Late</i><br><span hidden class=show>fees</span></p></section>';
        $input = '<style>p[data-id]::after {content:" [" '.$value.' "]"}</style>'
            .'<p data-id=" #Terms ">See</p>';
        $reference = '<p>See [Payment terms Late fees]</p>';
        self::assertSame(Pdf::html($css.$reference.$body)->output(), Pdf::html($css.$input.$body)->output());
    }

    #[TestWith(['#absent'])]
    #[TestWith(['#'])]
    #[TestWith([''])]
    #[TestWith(['#Terms'])]
    #[TestWith(['#terms%00notes'])]
    #[TestWith(['#hidden'])]
    #[TestWith(['#notes'])]
    #[TestWith(['#css'])]
    #[TestWith(['#title'])]
    #[TestWith(['other.html#terms'])]
    #[TestWith(['https://example.invalid/#terms'])]
    public function testMissingAndExternalReferencesProduceNoText(string $href): void
    {
        $body = '<title id=title>Notes</title><style id=css>p {color:green}</style>'
            .'<section hidden id=hidden><p id=notes>Notes</p></section><p id=terms>Terms</p>';
        $input = '<style>a::after {content:"[" target-text(attr(href url)) target-text(attr(data-id)) "]"}</style>';
        $link = '<a href="'.$href.'">See';
        self::assertSame(Pdf::html($body.$link.'[]</a>')->output(), Pdf::html($input.$body.$link.'</a>')->output());
    }

    #[TestWith(['target-text("#東京")'])]
    #[TestWith(['target-text( url( "#東京" ) )'])]
    #[TestWith(['target-text("#\6771\4eac")'])]
    #[TestWith(['target-text("#%E6%9D%B1%E4%BA%AC")'])]
    #[TestWith(['target-text("#東京", content)'])]
    #[TestWith(['TaRgEt-TeXt( URL( "#東京" ), CoNtEnT )'])]
    #[TestWith(['t\61rget-\74 ext("\23 東京")'])]
    #[TestWith(['attr(title, target-text("#東京"))'])]
    #[TestWith(['target-text(var(--id))'])]
    #[TestWith(['target-text(url(var(--id)))'])]
    #[TestWith(['target-text(var(--missing, "#東京"))'])]
    #[TestWith(['target-text(var(--missing, url("#東京")))'])]
    #[TestWith(['target-text(url(var(--missing, var(--other, "#東京"))))'])]
    #[TestWith(['var(--missing, target-text("#東京"))'])]
    public function testQuotedUnicodeTargetsMatchUnquotedUrls(string $value): void
    {
        $body = '<nav></nav><h2 id="東京">Tokyo</h2>';
        $style = '<style>nav::after{--id:"#東京";content:'.$value.'}</style>';
        $reference = '<style>nav::after{content:target-text(url(#東京))}</style>';
        $actual = Pdf::html($style.$body)->output();
        self::assertSame(Pdf::html($reference.$body)->output(), $actual);
        self::assertSame(2, substr_count($actual, '<546f6b796f> Tj'));
    }

    public function testCrossReferencesPreserveExactTargetSpelling(): void
    {
        $body = '<p id="é">One</p><p id="e&#x301;">Two</p><p id="e&#x304;">Three</p><p id="🚩">Four</p>';
        $style = '<style>nav::before{content:target-text("#é") " " target-text("#e\301")'
            .' " " target-text("#e\304") " " target-text("#\1f6a9")}</style>';
        self::assertSame(Pdf::html('<nav>One Two Three Four</nav>'.$body)->output(),
            Pdf::html($style.'<nav></nav>'.$body)->output());
    }

    #[TestWith(['<p id="東京">City</p><p id="%E6%9D%B1%E4%BA%AC">Encoded</p>', 'Encoded'])]
    #[TestWith(['<a name="東京">Anchor</a><p id="東京">City</p>', 'City'])]
    #[TestWith(['<a name="東京">Anchor</a>', 'Anchor'])]
    #[TestWith(['<p hidden id="東京">Hidden</p><a name="東京">Anchor</a>', ''])]
    #[TestWith(['<p id="京都">Kyoto</p>', ''])]
    public function testUnicodeFragmentsUseTheSameLookupOrder(string $body, string $expected): void
    {
        $style = '<style>nav::before{content:"[" target-text("#東京") "]"}</style>';
        self::assertSame(Pdf::html('<nav>['.$expected.']</nav>'.$body)->output(),
            Pdf::html($style.'<nav></nav>'.$body)->output());
    }

    public function testUnicodeTargetsWorkInMarkersAndRunningTitles(): void
    {
        $body = '<h1>Index</h1><ul style="list-style-position:inside"><li>Fees</li></ul><p id="東京">Tokyo</p>';
        $css = '<style>@page{margin:40px;@top-center{content:string(Title)}}'
            .'h1{string-set:Title target-text(url("#東京"));bookmark-label:target-text("#東京")}'
            .'li::marker{content:target-text("#東京") ". "}</style>';
        $reference = '<style>@page{margin:40px;@top-center{content:"Tokyo"}}'
            .'h1{bookmark-label:"Tokyo"} li::marker{content:"Tokyo. "}</style>';
        self::assertSame(Pdf::html($reference.$body)->output(), Pdf::html($css.$body)->output());
    }

    #[TestWith(['target-text("#東京") "東京"'])]
    #[TestWith(['"東京" target-text("#東京")'])]
    #[TestWith(['target-text(var(--id, "#東京")) "東京"'])]
    #[TestWith(['target-counters(url("#東京"), Part, "東京")'])]
    #[TestWith(['target-counter("#東京", Part, symbols(cyclic "東京"))'])]
    #[TestWith(['target-text("#東京") attr(title, "東京")'])]
    public function testUnsupportedCharactersInPrintedTextFailEvenInInactiveRules(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("The CSS string contains a character outside Galley's supported text range.");
        Pdf::html('<style media="screen">nav::after{content:'.$value.'}</style><nav>Index</nav>');
    }

    public function testLabelsMustHaveGlyphsEvenWhenAlsoUsedAsTargets(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>nav::after{--id:"#東京";content:target-text(var(--id)) var(--id)}</style>'
            .'<nav></nav><p id="東京">Tokyo</p>');
    }

    public function testReferencesDoNotExpandEachOther(): void
    {
        $css = '<style>p::after {content:" / " target-text(attr(data-ref)) " / " target-text(attr(data-ref))}</style>';
        $body = '<p id=a data-ref="#b">First</p><p id=b data-ref="#a">Second</p><p id=c data-ref="#c">Notes</p>';
        $this->assertPdfPages('', $css.$body, ['First / Second / SecondSecond / First / FirstNotes / Notes / Notes']);
    }

    public function testTargetTextWorksInMarkersRunningTitlesAndBookmarks(): void
    {
        $css = '<style>@page{margin:40px;@top-center{content:string(Title)}}'
            .'h1{bookmark-label:attr(title,target-text("#fees"));string-set:Title target-text(url(#fees))}'
            .'li::marker{content:target-text(attr(data-ref)) ". "}</style>';
        $reference = '<style>@page{margin:40px;@top-center{content:"Fees"}}'
            .'h1{bookmark-label:"Fees"} li::marker{content:"Fees. "}</style>';
        $html = '<h1>Index</h1><ul style="list-style-position:inside"><li data-ref="#fees">Rates</li></ul>'
            .'<p id=fees>Fees</p>';
        self::assertSame(Pdf::html($reference.$html)->output(), Pdf::html($css.$html)->output());
    }

    #[TestWith(['target-text()'])]
    #[TestWith(['target-text(#terms)'])]
    #[TestWith(['target-text(url(#a b))'])]
    #[TestWith(['target-text(attr())'])]
    #[TestWith(['target-text(attr(href length))'])]
    #[TestWith(['target-text(attr(href), marker)'])]
    #[TestWith(['target-text("#a", after, before)'])]
    #[TestWith(['target-text("#a", first)'])]
    #[TestWith(['target-text("#a",)'])]
    #[TestWith(['target-text("#a", content, content)'])]
    #[TestWith(['target-text(attr(href)'])]
    public function testInvalidReferencesFailEvenInInactiveRules(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {a::after {content:'.$value.'}}</style>');
    }

    public function testOnlySelectedReferencesCountTowardTheGeneratedTextLimit(): void
    {
        $css = '<style>p::before {content:attr(title, target-text("#a") target-text("#a"))}</style>';
        $body = '<div id=a>'.str_repeat('XX ', 10923).'</div>';
        self::assertSame(Pdf::html('<p>Notes</p>'.$body)->output(), Pdf::html($css.'<p title=Notes></p>'.$body)->output());
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Generated text cannot exceed 65,535 bytes');
        Pdf::html($css.'<p></p>'.$body);
    }

    #[TestWith(['#a', 'First'])]
    #[TestWith(['#%61', 'Second'])]
    #[TestWith(['#%6Eotes', 'Notes'])]
    #[TestWith(['#a+b', 'Fees'])]
    #[TestWith(['#A%26B', 'Rates'])]
    #[TestWith(['#A%20B', 'Guide'])]
    #[TestWith(['#0', 'Index'])]
    public function testFragmentsMatchIdsInDocumentOrder(string $href, string $expected): void
    {
        $body = '<p id=a>First</p><p id=a>Notes</p><p id="%61">Second</p><p id=notes>Notes</p>'
            .'<p id="a+b">Fees</p><p id="A&amp;B">Rates</p><p id="A B">Guide</p><p id="0">Index</p>';
        $style = '<style>div::before {content:target-text("'.$href.'")}</style>';
        self::assertSame(Pdf::html('<div>'.$expected.'</div>'.$body)->output(), Pdf::html($style.'<div></div>'.$body)->output());
    }

    public function testTargetTextWrapsAcrossSheets(): void
    {
        $paper = new Paper(80, 24, 0);
        $body = '<p id="fees">Late fees</p>';
        $html = '<style>a::after {content:target-text(attr(href))}</style><a href="#fees"></a>';
        $pdf = Pdf::html($html.$body, $paper);
        self::assertCount(4, $pdf->papers);
        self::assertSame(Pdf::html('<a href="#fees">Late fees</a>'.$body, $paper)->output(), $pdf->output());
    }
}
