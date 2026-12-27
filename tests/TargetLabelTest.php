<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Pdf;

final class TargetLabelTest extends PaginationTestCase
{
    public function testContentsEntriesReuseTheHeadingLabels(): void
    {
        $input = file_get_contents(__DIR__.'/../proof/fixtures/target-labels-print.html');
        $reference = file_get_contents(__DIR__.'/../proof/fixtures/target-labels-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        $pdf = Pdf::html($input);
        self::assertCount(2, $pdf->papers);
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
    }

    #[TestWith(['target-text(attr(href), before)', 'Part 2.'])]
    #[TestWith(['TaRgEt-TeXt( attr( href URL ) , AfTeR )', '(draft)'])]
    #[TestWith(['target-text(url("#%66ees"),BEFORE)', 'Part 2.'])]
    #[TestWith(['attr(title, target-text(url(#fees), after))', '(draft)'])]
    #[TestWith(['target-text("#fees", content)', 'Fees'])]
    public function testReferencesUseOnlyTheSelectedSide(string $source, string $expected): void
    {
        $rules = '<style>h2::before{content:"  Part   2. ";color:red;text-transform:uppercase}'
            .'h2::after{content:" (" attr(data-state) ")  ";display:block}b::after{content:"!"}</style>';
        $body = '<h2 id=fees data-state=draft><b>Fees</b></h2>';
        $link = '<a href="#fees">See ';
        self::assertSame(Pdf::html($rules.$link.$expected.'</a>'.$body)->output(),
            Pdf::html($rules.'<style>a::after{content:'.$source.'}</style>'.$link.'</a>'.$body)->output());
    }

    public function testPrefixesAndSuffixesCanReferToEachOtherAcrossElements(): void
    {
        $rules = '#a::before{content:target-text("#b",after) "/" target-text("#c",before)}'
            .'#b::after{content:"[" target-text("#c",before) "]"}#c::before{content:target-text("#c",after)}'
            .'#c::after{content:"C"}';
        $this->assertPdfPages($rules, '<p id=a>A</p><p id=b>B</p><p id=c>X</p>', ['[C]/CAB[C]CXC']);
    }

    #[TestWith(['<p hidden id=a>A</p>'])]
    #[TestWith(['<section hidden><p id=a>A</p></section>'])]
    #[TestWith(['<p id=a>A</p>', 'p::after{display:none}'])]
    #[TestWith(['<p id=a>A</p>', 'p::after{content:none}'])]
    #[TestWith(['<p id=a>A</p>', 'p::after{content:attr(title raw-string)}'])]
    #[TestWith(['<p id=b>B</p>'])]
    #[TestWith(['<span id=a></span>'])]
    public function testSuppressedAndMissingLabelsGiveEmptyText(string $body, string $extra = ''): void
    {
        $style = '<style>p::after{content:"X"}'.$extra.'</style>';
        $rules = '<style>nav::after{content:"[" target-text("#a",after) "]"}</style>';
        self::assertSame(Pdf::html($style.'<nav>[]</nav>'.$body)->output(),
            Pdf::html($style.$rules.'<nav></nav>'.$body)->output());
    }

    public function testReferencesKeepCounterValuesAndQuoteDepthAtTheDestination(): void
    {
        $style = '<style>body{counter-reset:Part 1}p::before{content:open-quote;counter-increment:Part}'
            .'p::after{content:close-quote}span::before{content:open-quote counter(Part)}span::after{content:close-quote}</style>';
        $rules = '<style>nav::after{content:target-text("#b",before) "/" target-text("#b",after)}</style>';
        $body = '<p><span id=b>Fees</span></p><p>Terms</p>';
        self::assertSame(Pdf::html($style."<nav>'2/'</nav>".$body)->output(),
            Pdf::html($style.$rules.'<nav></nav>'.$body)->output());
    }

    public function testRunningTitlesBookmarksAndMarkersCanReuseGeneratedLabels(): void
    {
        $page = '@page{margin:40px;@top-center{content:string(Title)}}h2::before{content:"Part 2. "}'
            .'h2::after{content:" (draft)"}';
        $rules = 'h1{bookmark-label:target-text("#fees",after);string-set:Title target-text("#fees",before)}'
            .'li::marker{content:target-text(attr(data-ref),before) " "}';
        $fixed = 'h1{bookmark-label:"(draft)";string-set:Title "Part 2."}li::marker{content:"Part 2. "}';
        $body = '<h1>Index</h1><ul style="list-style-position:inside"><li data-ref="#fees">Rates</li></ul>'
            .'<h2 id=fees>Fees</h2>';
        self::assertSame(Pdf::html('<style>'.$page.$fixed.'</style>'.$body)->output(),
            Pdf::html('<style>'.$page.$rules.'</style>'.$body)->output());
    }

    #[TestWith(['#a::before{content:target-text("#a",before)}'])]
    #[TestWith(['#a::before{content:target-text("#a",after)}#a::after{content:target-text("#a",before)}'])]
    #[TestWith(['#a::after{content:target-text("#b",before)}#b::before{content:"X" target-text("#a",after)}'])]
    public function testCircularReferencesFail(string $rules): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A generated prefix or suffix refers to itself through target-text().');
        Pdf::html('<style>'.$rules.'</style><p id=a>A</p><p id=b>B</p>');
    }

    public function testUnusedFallbacksDoNotIntroduceCycles(): void
    {
        $rules = 'p::before{content:attr(title,target-text("#a",before))}p::after{content:target-text("#a",before)}';
        $this->assertPdfPages($rules, '<p title=First id=a>A</p>', ['FirstAFirst']);
    }

    public function testExpandedLabelsRespectTheGeneratedTextLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Generated text cannot exceed 65,535 bytes');
        Pdf::html('<style>nav::after{content:target-text("#a",before) target-text("#a",before)}'
            .'p::before{content:attr(title)}</style><nav></nav><p id=a title="'.str_repeat('X', 32768).'">A</p>');
    }

    public function testLongChainsOfReferencesUseTheLastLabel(): void
    {
        $body = '<span id=t0 title=X></span>';
        for ($i = 1; $i <= 1500; ++$i) {
            $body .= '<span id=t'.$i.' data-ref="#t'.($i - 1).'"></span>';
        }
        $style = 'span::before{content:attr(title,target-text(attr(data-ref),before))}';
        self::assertSame(Pdf::html(str_repeat('X', 1501))->output(), Pdf::html('<style>'.$style.'</style>'.$body)->output());
    }

    public function testLabelReferencesUseTheFinalPageNumber(): void
    {
        $rules = '@page:first{counter-set:page 9}h2{break-before:page}nav::after{content:target-text("#a",before)}'
            .'h2::before{content:"Page " target-counter("#a",page) " "}';
        $this->assertPdfPages($rules, '<nav></nav><h2 id=a>Fees</h2>', ['Page 10', 'Page 10 Fees']);
    }

    public function testEmptyReferencesPreserveStyledBoxes(): void
    {
        $style = 'p::before{display:block;border-top:1px solid;content:';
        $body = '}</style><p id=a>Fees</p>';
        self::assertSame(Pdf::html('<style>'.$style.'""'.$body)->output(),
            Pdf::html('<style>'.$style.'target-text("#a",after)'.$body)->output());
    }
}
