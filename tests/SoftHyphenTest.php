<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class SoftHyphenTest extends PaginationTestCase
{
    public function testSoftHyphenUsesItsOwnStyleAcrossSheets(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/soft-hyphens-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([[['BOOK-', 0, 18]], [['SHOP', 0, 18], ['AB-', 24, 43], ['CDEFG', 0, 68]]], $this->lines($pages));
        self::assertSame([4 => 'ff0000'], $pages[0][0]->colorChanges);
        self::assertSame('000080', $pages[0][0]->color);
        self::assertSame('000080', $pages[1][0]->color);
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString('/ActualText ()', $pdf);
        self::assertStringContainsString('/Title <'.bin2hex('bookshop').'>', $pdf);
    }

    #[TestWith(['book&shy;shop', 'bookshop'])]
    #[TestWith(['book&#xAD;&#173;shop', 'bookshop'])]
    #[TestWith(["book\u{00ad}shop", 'bookshop'])]
    #[TestWith(['<u>book<mark>&shy;</mark>shop</u>', '<u>bookshop</u>'])]
    #[TestWith(['<p lang="nl" style="text-transform:capitalize">i&shy;js</p>', '<p lang="nl" style="text-transform:capitalize">ijs</p>'])]
    #[TestWith(['<h1>&shy;</h1><p>X</p>', '<p>X</p>'])]
    public function testFittingWordsKeepTheSamePdf(string $input, string $expected): void
    {
        foreach (Font::cases() as $font) {
            self::assertSame(Pdf::html($expected, font: $font)->output(),
                Pdf::html($input, font: $font)->output());
        }
    }

    public function testHyphenWidthDeterminesWhereTheLineBreaks(): void
    {
        $css = 'body{font:20px/25px Courier;width:60px;overflow-wrap:normal}';
        [$page] = $this->pages('book&shy;shop', $css, '@page{size:100px 100px;margin:0}');
        self::assertSame(['book-', 'shop'], array_column($page, 'text'));

        [$page] = $this->pages('AB&shy;CDE&shy;FG', $css, '@page{size:100px 100px;margin:0}');
        self::assertSame(['AB-', 'CDEFG'], array_column($page, 'text'));
    }

    #[TestWith(['body {width:59px}'])]
    #[TestWith(['body {width:60px;hyphens:none}'])]
    #[TestWith(['body {white-space:nowrap}'])]
    #[TestWith(['body {white-space:pre}'])]
    #[TestWith(['@page {hyphens:manual}'])]
    #[TestWith(['@page {@top-left {hyphens:none}}'])]
    public function testNoBreakFits(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->pages('book&shy;shop', 'body {font-size:20px;overflow-wrap:normal}'.$rule,
            '@page {size:72px 100px;margin:0}');
    }

    #[TestWith(['initial', ['book-', 'shop']])]
    #[TestWith(['MaNuAl', ['book-', 'shop']])]
    #[TestWith(['inherit', ['books', 'hop']])]
    #[TestWith(['unset', ['books', 'hop']])]
    public function testHyphenationFollowsTheCascade(string $value, array $expected): void
    {
        $css = 'html {hyphens:none} body {font:20px/25px Courier;width:60px;overflow-wrap:anywhere}'
            .'span {hyphens:'.$value.'!important}';
        [$page] = $this->pages('<span style="hyphens:manual">book&shy;shop</span>', $css, '@page{size:140px 100px;margin:0}');
        self::assertSame($expected, array_column($page, 'text'));
    }

    #[DataProvider('suppressedBreaks')]
    public function testOtherWrappingRulesSuppressHyphenation(string $css, array $expected): void
    {
        [$page] = $this->pages('book&shy;shop', $css, '@page{size:140px 100px;margin:0}');
        self::assertSame($expected, array_column($page, 'text'));
    }

    public static function suppressedBreaks(): iterable
    {
        yield 'none' => ['body{font:20px/25px Courier;width:60px;hyphens:none}', ['books', 'hop']];
        yield 'break all' => ['body{font:20px/25px Courier;width:60px;word-break:break-all}', ['books', 'hop']];
        yield 'anywhere' => ['body{font:20px/25px Courier;width:60px;line-break:anywhere}', ['books', 'hop']];
        yield 'nowrap' => ['body{font:20px/25px Courier;width:120px;white-space:nowrap}', ['bookshop']];
    }

    public function testHyphenStylesEndAtTheBreak(): void
    {
        [$page] = $this->pages('book<mark>&shy;</mark><em>shop</em>',
            'body{font:20px/25px Courier;width:60px} mark{color:red} em{color:blue}',
            '@page{size:140px 100px;margin:0}');
        self::assertSame(['book-', 'shop'], array_column($page, 'text'));
        self::assertSame('000000', $page[0]->color);
        self::assertSame([4 => 'ff0000'], $page[0]->colorChanges);
        self::assertSame('0000ff', $page[1]->color);
    }

    public function testGeneratedTextAndRunningTitles(): void
    {
        $html = '<style>@page {size:180px 120px;margin:30px 0;@top-left {content:string(chapter)}}'
            .'body {font:20px/25px Courier} h2 {width:60px;string-set:chapter content()}'
            .'p::before {content:"book\AD shop"} p {width:60px}</style>'
            .'<h2>book&shy;shop</h2><p></p>';
        $pdf = Pdf::html($html)->output();
        self::assertSame(2, substr_count($pdf, '/ActualText ()'));
        self::assertStringContainsString('/Title <'.bin2hex('bookshop').'>', $pdf);
        self::assertStringContainsString('<'.bin2hex('bookshop').'> Tj', $pdf);
    }

    #[TestWith(['book&shy; shop', true])]
    #[TestWith(['book &shy;shop', true])]
    #[TestWith(['book&shy;<br>shop', true])]
    #[TestWith(['book&shy;<wbr>shop', false])]
    #[TestWith(['book&#8203;&shy;shop', false])]
    public function testSpacesAndForcedBreaksTakePrecedence(string $input, bool $space): void
    {
        [$page] = $this->pages($input, 'body {font-size:20px}', '@page {size:60px 100px;margin:0}');
        self::assertSame(['book', 'shop'], array_column($page, 'text'));
        self::assertSame($space, $page[0]->spaceAfter);
    }

    public function testSoftHyphenAfterNonbreakingSpaceDoesNotCreateABreak(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->pages('A&nbsp;&shy;<span style="font-size:25px">B</span>',
            'body {font:20px/25px Courier;width:36px;overflow-wrap:normal}',
            '@page {size:60px 100px;margin:0}');
    }

    public function testSoftHyphenBreaksSurvivePageContinuation(): void
    {
        $html = '<style>@page {size:66px 75px;margin:0} @page :first {size:60px 25px}'
            .'h2 {font:20px/25px Courier;overflow-wrap:normal}</style>'
            .'<h2>book&shy;shop&shy;store</h2>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([[['book-', 0, 18]], [['shop-', 0, 18], ['store', 0, 43]]], $this->lines($pages));
    }

    public function testProportionalHyphensIncludeLetterSpacing(): void
    {
        $body = 'AB<span lang="fr" style="color:green;font:10px Times;vertical-align:super">&shy;</span>CDEF';
        $css = 'body {font:20px/25px Courier;letter-spacing:1px;text-align:right}';
        [$page] = $this->pages($body, $css, '@page {size:51px 100px;margin:0}');
        self::assertSame(['AB-', 'CDEF'], array_column($page, 'text'));
        self::assertEqualsWithDelta(21.67, $page[0]->leftPx, 0.000001);
        self::assertSame([2 => Font::TimesRoman], $page[0]->fontChanges);
        self::assertSame([2 => 10], $page[0]->sizeChanges);
        self::assertSame([2 => 7], $page[0]->riseChanges);
        self::assertSame('fr', $page[0]->languageChanges[2]->tag);
        self::assertSame([], $page[1]->languageChanges);
        self::assertSame(Font::Courier, $page[1]->font);
    }

    public function testAHiddenHyphenDoesNotStartAPage(): void
    {
        $html = '<style>@page label {size:140px 100px;margin:0} p {page:label} div:empty + p {color:red}</style>'
            .'<div>&shy;</div><p>Box</p>';
        $flow = Flow::read($html, new Paper());
        self::assertSame('label', $flow->firstPageName);
        [[$line]] = iterator_to_array(TextLayout::pages($flow));
        self::assertSame('000000', $line->color);
    }

    public function testInsideMarkerSharesTheFirstLine(): void
    {
        [$page] = $this->pages('<p>AB&shy;CDEF</p>', 'p {display:list-item;list-style:inside "*";font-size:20px}',
            '@page {size:48px 100px;margin:0}');
        self::assertSame(['AB-', 'CDEF'], array_column($page, 'text'));
        self::assertSame([12, 0], array_column($page, 'leftPx'));
    }

    #[DataProvider('upstreamValues')]
    public function testParsingExamplesFromWebPlatformTests(string $value, bool $supported): void
    {
        if (!$supported) {
            $this->expectException(InvalidArgumentException::class);
        }
        [$page] = $this->pages('book&shy;shop', 'body {font-size:20px;hyphens:'.$value.'}',
            '@page {size:60px 100px;margin:0}');
        self::assertSame($value === 'none' ? ['books', 'hop'] : ['book-', 'shop'], array_column($page, 'text'));
    }

    public static function upstreamValues(): iterable
    {
        foreach (['valid' => 3, 'invalid' => 3] as $kind => $count) {
            $path = __DIR__.'/../proof/wpt/css/css-text/parsing/hyphens-'.$kind.'.html';
            $html = file_get_contents($path);
            self::assertIsString($html);
            self::assertSame($count, preg_match_all('/test_'.$kind.'_value\("hyphens", "([^"]+)"\)/', $html, $matches));
            foreach ($matches[1] as $value) {
                yield $value => [$value, $kind === 'valid' && $value !== 'auto'];
            }
        }
    }

    public function testHyphenationDoesNotChangeTheSourceWord(): void
    {
        $html = '<style>@page {size:72px 100px;margin:0} h2 {font-size:20px;text-transform:uppercase}</style>'
            .'<h2>ab-cd&shy;ef&shy;ghij</h2>';
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame(['AB-CD-', 'EFGHIJ'], array_column($lines, 'text'));
        self::assertSame('ab-cdefghij', implode('', array_map(static fn ($line) => $line->sourceText(), $lines)));
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString('/Title <'.bin2hex('ab-cdefghij').'>', $pdf);
        self::assertSame(1, substr_count($pdf, "/Span << /ActualText () >> BDC\n<2d> Tj\nEMC"));
    }
}
