<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Pdf;

final class TargetPageTest extends PaginationTestCase
{
    private const string NARROW = '@page{size:60px 50px;margin:0}body{font:20px/25px Courier}';
    private const string LINK = 'a::after{content:" " target-counter(attr(href),page)}';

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
        $this->expectExceptionMessage('Page references did not settle.');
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
