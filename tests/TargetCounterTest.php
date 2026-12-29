<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Pdf;

final class TargetCounterTest extends PaginationTestCase
{
    public function testForwardAndBackwardReferencesMatchLiteralNumbers(): void
    {
        $input = file_get_contents(__DIR__.'/../proof/fixtures/target-counters-print.html');
        $reference = file_get_contents(__DIR__.'/../proof/fixtures/target-counters-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        $pdf = Pdf::html($input);
        self::assertCount(2, $pdf->papers);
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
    }

    #[TestWith(['target-counter(attr(href), \50 art)', '3'])]
    #[TestWith(['target-counters("#fees", Pa\72 t, ".")', '2.3'])]
    #[TestWith(['target-counter(attr(href), Part)', '3'])]
    #[TestWith(['TARGET-COUNTER( ATTR( |HREF URL ), Part, upper-roman )', 'III'])]
    #[TestWith(['target-counter("#fees", part)', '0'])]
    #[TestWith(['target-counter(url(#fees), Part, Code)', 'C'])]
    #[TestWith(['target-counter(url("#fees"), Part, symbols(cyclic "X" "Y"))', 'X'])]
    #[TestWith(['target-counters("#fees", Part, ".")', '2.3'])]
    #[TestWith(['target-counters("#fees", Part, "", decimal-leading-zero)', '0203'])]
    #[TestWith(['target-counters(attr(href), Part, " / ", upper-alpha)', 'B / C'])]
    #[TestWith(['attr(title, target-counters(url(#fees), Part, ",", Code))', 'B,C'])]
    #[TestWith(['target-counters("#fees", Part, ".") " " target-text(attr(href))', '2.3 Fees'])]
    public function testNestedValuesUseTheTargetsCounterScope(string $value, string $expected): void
    {
        $css = '<style>body{counter-reset:Part 2}div{counter-reset:Part 1}p{counter-increment:Part;counter-set:Part 3}'
            .'p::before{counter-increment:Part 10;content:counter(Part)}'
            .'@counter-style Code {system:cyclic;symbols:"A" "B" "C"}</style>';
        $input = '<style>a::after{content:'.$value.'}</style>';
        $link = '<a href="#fees">';
        $body = '<div><p id=fees>Fees</p></div>';
        self::assertSame(Pdf::html($css.$link.$expected.'</a>'.$body)->output(),
            Pdf::html($css.$input.$link.'</a>'.$body)->output());
    }

    #[TestWith(['target-counter("#東京", Part)', '3'])]
    #[TestWith(['target-counters(url("#東京"), Part, ".")', '2.3'])]
    #[TestWith(['target-counter("#東京", Part, symbols(cyclic "A" "B"))', 'A'])]
    #[TestWith(['target-counter("#東京", page)', '2'])]
    #[TestWith(['target-counter(var(--id), page, upper-roman)', 'II'])]
    #[TestWith(['target-counter("#東京", page) " " target-text("#東京")', '2 Tokyo'])]
    public function testTargetCountersResolveUnicodeIds(string $value, string $expected): void
    {
        $base = '<style>body{counter-reset:Part 2}div{counter-reset:Part 3;break-before:page}</style>';
        $style = '<style>nav::before{--id:"#東京";content:'.$value.'}</style>';
        $body = '<div><p id="東京">Tokyo</p></div>';
        self::assertSame(Pdf::html($base.'<nav>'.$expected.'</nav>'.$body)->output(),
            Pdf::html($base.$style.'<nav></nav>'.$body)->output());
    }

    public function testCounterNamesWorkInListsAndCrossReferences(): void
    {
        $html = '<style>@counter-style Étape {system:extends upper-alpha}'
            .'@counter-style 番号 {system:extends Étape; suffix:") "}'
            .'body{counter-reset:章 2}ol{counter-reset:章;list-style:inside 番号}li{counter-increment:章}'
            .'a::after{content:target-counters(attr(href), 章, ".", 番号)}</style>'
            .'<a href="#tax"></a><ol><li>Cost</li><li id=tax>Tax</li></ol>';
        $ascii = strtr($html, ['章' => 'part', '番号' => 'code', 'Étape' => 'step']);
        self::assertSame(Pdf::html($ascii)->output(), Pdf::html($html)->output());
        self::assertStringContainsString(bin2hex('B.B'), Pdf::html($html)->output());
    }

    #[TestWith(['a\ b', 'a\20 b'])]
    #[TestWith(['\31', '\000031'])]
    #[TestWith(['\30', '\000030'])]
    #[TestWith(['-\32', '\2d 2'])]
    public function testEscapedNamesWorkInReversedCountersAndCrossReferences(string $reset, string $step): void
    {
        $style = '<style>body {counter-reset:reversed(%1$s)} p {counter-increment:%2$s  -1}'
            .'nav::before {content:target-counter("#first", %1$s) "/" target-counter("#last", %2$s)}'
            .'p::before {content:counter(%2$s) " "}</style>';
        $html = '<nav></nav><p id=first>Orders</p><p id=last>Returns</p>';
        $pdf = Pdf::html(sprintf($style, $reset, $step).$html)->output();
        self::assertSame(Pdf::html(sprintf($style, 'part', 'part').$html)->output(), $pdf);
        self::assertStringContainsString(bin2hex('2/1'), $pdf);
    }

    public function testReferencesIncludeReversedAndExplicitListNumbers(): void
    {
        $html = '<ol reversed><li id=a>First</li><li hidden>Notes</li><li id=b>Second</li><li id=c>Third</li></ol>'
            .'<ol start=4><li id=d>First</li><li id=e value=8>Second</li><li id=f>Third</li></ol>';
        $css = '<style>nav::before{content:target-counter("#a",list-item) target-counter("#b",list-item)'
            .' target-counter("#c",list-item) "/" target-counter("#d",list-item) target-counter("#e",list-item)'
            .' target-counter("#f",list-item)}</style>';
        self::assertSame(Pdf::html('<nav>321/489</nav>'.$html.'<nav>321/489</nav>')->output(),
            Pdf::html($css.'<nav></nav>'.$html.'<nav></nav>')->output());
    }

    #[TestWith(['#missing', ''])]
    #[TestWith(['#hidden', ''])]
    #[TestWith(['#child', ''])]
    #[TestWith(['#duplicate', '4'])]
    #[TestWith(['#visible', '0'])]
    #[TestWith(['#%76isible', '0'])]
    #[TestWith(['https://example.invalid/#visible', ''])]
    public function testMissingTargetsAndMissingCountersHaveDifferentResults(string $href, string $expected): void
    {
        $html = '<div hidden id=hidden><p id=child>Notes</p></div><p id=visible>Index</p>'
            .'<p id=duplicate style="counter-set:n 4">First</p><p id=duplicate style="counter-set:n 5">Second</p>';
        $style = '<style>nav::after{content:"[" target-counter(attr(data-ref),n) "]"}</style>';
        self::assertSame(Pdf::html('<nav>['.$expected.']</nav>'.$html)->output(),
            Pdf::html($style.'<nav data-ref="'.$href.'"></nav>'.$html)->output());
    }

    public function testNumbersReachMarkersRunningTitlesAndBookmarks(): void
    {
        $page = '@page{margin:40px;@top-center{content:string(Title)}}';
        $styles = 'h1{bookmark-label:attr(title,target-counter("#fees",Part,upper-roman));'
            .'string-set:Title target-counter("#fees",Part) " " target-text("#fees")}'
            .'li::marker{content:target-counter(attr(data-ref),Part,lower-alpha) ". "}';
        $fixed = 'h1{bookmark-label:"IV";string-set:Title "4 Fees"}li::marker{content:"d. "}';
        $body = '<h1>Index</h1><ul style="list-style-position:inside"><li data-ref="#fees">Rates</li></ul>'
            .'<p id=fees style="counter-reset:Part 4">Fees</p>';
        self::assertSame(Pdf::html('<style>'.$page.$fixed.'</style>'.$body)->output(),
            Pdf::html('<style>'.$page.$styles.'</style>'.$body)->output());
    }

    public function testCounterReadsPreserveScopeDuringTheFirstPass(): void
    {
        $style = '<style>section::before {content:counter(n)} span{counter-increment:n}'
            .'p::after {content:counter(n)}</style>';
        $body = '<section><div><span>First</span></div><p id=next>Next</p></section>';
        $css = '<style>nav::before{content:target-counter("#next",n)}</style>';
        self::assertSame(Pdf::html($style.'<nav>1</nav>'.$body)->output(),
            Pdf::html($style.$css.'<nav></nav>'.$body)->output());
    }

    public function testGeneratedItemsAndSuppressedPrefixesAffectTheCount(): void
    {
        $style = '<style>ol::before{display:list-item;content:"First"} li::before{content:attr(title raw-string);'
            .'counter-increment:n} body{counter-reset:n} li::after{content:counter(n)}</style>';
        $body = '<ol reversed><li>Second</li><li title="" id=x>Third</li></ol><p id=last>Notes</p>';
        $css = '<style>nav::before{content:target-counter("#x",list-item) "/" target-counter("#x",n)'
            .' "/" target-counter("#last",n)}</style>';
        self::assertSame(Pdf::html($style.'<nav>1/0/1</nav>'.$body)->output(),
            Pdf::html($style.$css.'<nav></nav>'.$body)->output());
    }

    #[TestWith(['target-counter()'])]
    #[TestWith(['target-counter("#a")'])]
    #[TestWith(['target-counter("#a",)'])]
    #[TestWith(['target-counter("#a", n, ".")'])]
    #[TestWith(['target-counter("#a", n, unknown)'])]
    #[TestWith(['target-counter("#a", none)'])]
    #[TestWith(['target-counter(attr(href), pages, ".")'])]
    #[TestWith(['target-counters(attr(href), page)'])]
    #[TestWith(['target-counters(url(#a), pages, decimal)'])]
    #[TestWith(['target-counters(url(#a), n)'])]
    #[TestWith(['target-counters("#a", n, upper-roman)'])]
    #[TestWith(['target-counters("#a", n, ".", decimal, decimal)'])]
    #[TestWith(['target-counters("#a", n, "."'])]
    public function testInvalidCounterTargetsFailInInactiveRules(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {a::after{content:'.$value.'}}</style>');
    }

    public function testTargetNumbersDoNotChangeLocalCounters(): void
    {
        $css = '<style>body{counter-reset:n 6}p::after{counter-increment:n;content:counter(n)}'
            .'section{counter-reset:n 2}section::before{counter-increment:n;content:counter(n)}</style>';
        $rules = '<style>p::before{content:counter(n) "/" target-counter("#terms",n) "/" counter(n)}</style>';
        $body = '<section id=terms>Terms</section>';
        self::assertSame(Pdf::html($css.'<p>6/2/6</p>'.$body)->output(), Pdf::html($css.$rules.'<p></p>'.$body)->output());
    }

    public function testTargetCountersShareTheGeneratedTextLimit(): void
    {
        $separator = str_repeat('.', 65534);
        $css = '<style>body{counter-reset:n 1}p{counter-reset:n 2}'
            .'nav::after{content:attr(title, target-counters("#terms", n, "'.$separator.'"))}</style>';
        $body = '<p id=terms>Terms</p>';
        self::assertSame(Pdf::html('<nav>Index</nav>'.$body)->output(), Pdf::html($css.'<nav title=Index></nav>'.$body)->output());
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Generated text cannot exceed 65,535 bytes');
        Pdf::html($css.'<nav></nav>'.$body);
    }
}
