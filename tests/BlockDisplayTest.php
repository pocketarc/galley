<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Layout\TextLine;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class BlockDisplayTest extends PaginationTestCase
{
    public function testBlockSpansKeepOneHeadingAndBookmarkAcrossPages(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/block-display-print.html');
        self::assertIsString($html);
        $pages = $this->pages($html, '', '');
        self::assertSame([
            [['Box', 10, 28], ['Pack it', 22, 52]],
            [['well', 22, 28], ['Send', 10, 52]],
        ], $this->lines($pages));
        foreach (array_merge(...$pages) as $line) {
            if ($line instanceof TextLine) {
                self::assertSame('H2', $line->role->name);
            }
        }
        $pdf = Pdf::html($html)->output();
        self::assertSame(['Document', 'H2'], $this->structure($pdf, [1, 1]));
        self::assertSame(1, substr_count($pdf, '/Title <'));
        self::assertStringContainsString('/Title <'.bin2hex('Box Pack it well Send').'>', $pdf);
    }

    #[TestWith(['break-before:page', 40])]
    #[TestWith(['break-after:page', 40])]
    #[TestWith(['', 20])]
    public function testCopiedHeadingKeepsBothSpacesAcrossPageBreaks(string $rule, int $height): void
    {
        $html = '<style>@page {size:128px '.$height.'px;margin:0} span {display:block;'.$rule.'}</style>'
            .'<h2>One<span>Two</span>Three</h2>';
        $pdf = Pdf::html($html)->output();
        self::assertSame(['Document', 'H2'], $this->structure($pdf, $height === 20 ? [1, 1, 1] : [1, 1]));
        preg_match_all('/<([0-9a-f]+)> Tj/', $pdf, $matches);
        self::assertSame(['One ', 'Two ', 'Three'], array_map('hex2bin', $matches[1]));
        self::assertStringContainsString('/Title <'.bin2hex('One Two Three').'>', $pdf);
    }

    public function testNestedBlocksKeepSpacesAroundAWrappedWordWhenThePageWidthChanges(): void
    {
        $html = '<style>@page {size:128px 20px;margin:0} @page:first {width:64px}'
            .'span {display:block} span span {width:32px}</style><p>One<span><span>Tripod</span></span>Three</p>';
        $pdf = Pdf::html($html)->output();
        self::assertSame(['Document', 'P'], $this->structure($pdf, [1, 1, 1, 1]));
        preg_match_all('/<([0-9a-f]+)> Tj/', $pdf, $matches);
        self::assertSame(['One ', 'Tri', 'pod ', 'Three'], array_map('hex2bin', $matches[1]));
    }

    public function testListInsideABlockSpanKeepsItsPlaceInTheHeading(): void
    {
        $html = '<style>span {display:block} b {display:list-item;list-style:decimal inside}</style>'
            .'<h2>A<span>B<b>C</b>D</span>E</h2>';
        $pdf = Pdf::html($html)->output();
        $item = ['LI', 'Lbl', ['LBody', 'P']];
        self::assertSame(['Document', ['H2', 'P', ['L', $item], 'P']], $this->structure($pdf, [4]));
        self::assertSame(1, substr_count($pdf, '/Title <'));
        self::assertStringContainsString('/Title <'.bin2hex('A B C D E').'>', $pdf);
    }

    public function testTermWithABlockSpanKeepsOneLabel(): void
    {
        $pdf = Pdf::html('<dl><dt>A<span style="display:block">B</span>C<dd>D</dl>')->output();
        self::assertSame(['Document', ['L', ['LI', ['Lbl', 'P', 'P', 'P'], ['LBody', 'P']]]],
            $this->structure($pdf, [4]));
    }

    public function testBlockSpansSeparateWordsInHiddenRunningTitles(): void
    {
        $css = '@page {@top-center {content:string(title)}} h2 {display:none;string-set:title content()} span {display:block}';
        $pdf = Pdf::html('<style>'.$css.'</style><h2>Book<span>My order</span>Now</h2><p>Text</p>')->output();
        self::assertStringContainsString('<'.bin2hex('Book My order Now').'> Tj', $pdf);
        self::assertStringNotContainsString('/Title <', $pdf);
    }

    #[TestWith(['span'])]
    #[TestWith(['strong'])]
    #[TestWith(['b'])]
    #[TestWith(['em'])]
    #[TestWith(['i'])]
    #[TestWith(['cite'])]
    #[TestWith(['dfn'])]
    #[TestWith(['var'])]
    #[TestWith(['code'])]
    #[TestWith(['kbd'])]
    #[TestWith(['samp'])]
    #[TestWith(['abbr'])]
    #[TestWith(['u'])]
    #[TestWith(['s'])]
    #[TestWith(['ins'])]
    #[TestWith(['del'])]
    #[TestWith(['small'])]
    #[TestWith(['sub'])]
    #[TestWith(['sup'])]
    #[TestWith(['mark'])]
    #[TestWith(['time'])]
    #[TestWith(['data'])]
    #[TestWith(['q'])]
    public function testBlockDisplaySeparatesTextOnEitherSide(string $tag): void
    {
        $body = '<p>A<'.$tag.' style="display:block">B</'.$tag.'>C</p>';
        $pages = $this->pages($body, '', '');
        $lines = $this->lines($pages)[0];
        self::assertSame(['A', $tag === 'q' ? '"B"' : 'B', 'C'], array_column($lines, 0));
        self::assertSame([48, 48, 48], array_column($lines, 1));
        self::assertSame(1, substr_count(Pdf::html($body)->output(), '/S /P '));
    }

    public function testBlockValuesFromTheUpstreamDisplayCases(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-display/parsing/display-valid.html');
        self::assertIsString($html);
        preg_match_all('/test_valid_value\("display", "([^"]+)"(?:, "([^"]+)")?\);/', $html, $cases, PREG_SET_ORDER);
        $count = 0;
        foreach ($cases as $case) {
            if (($case[2] ?? $case[1]) === 'block') {
                $input = 'A<span style="display:'.$case[1].'">B</span>C';
                self::assertSame(Pdf::html('A<div>B</div>C')->output(), Pdf::html($input)->output());
                ++$count;
            }
        }
        self::assertSame(4, $count);
    }

    #[TestWith(['block'])]
    #[TestWith(['list-item'])]
    public function testEntireHeadingInsideAStyledSpan(string $display): void
    {
        $css = 'span {display:'.$display.';list-style:decimal inside}';
        $html = '<style>'.$css.'</style><h1><span>First</span><span>Last</span></h1>';
        $pdf = Pdf::html($html)->output();
        self::assertSame(1, substr_count($pdf, '/S /H1 '));
        self::assertStringContainsString('/Title <'.bin2hex('First Last').'>', $pdf);
        self::assertSame(1, substr_count($pdf, '/Title <'));
    }

    public function testBlockSpansKeepLanguageChangesWithinTheHeading(): void
    {
        $body = '<h1 lang=fr>A<strong><span lang=nl style="display:block;text-transform:capitalize">ijs</span></strong>C</h1>';
        $lines = $this->pages($body, '', '')[0];
        self::assertSame(['A', 'IJs', 'C'], array_column($lines, 'text'));
        self::assertSame(Font::CourierBold, $lines[1]->font);
        $pdf = Pdf::html('<html lang=en>'.$body)->output();
        self::assertStringContainsString('/Properties << /L1 << /Lang (nl) >>', $pdf);
        self::assertStringContainsString('/Span /L1 BDC', $pdf);
        self::assertStringContainsString('/S /H1 /P 5 0 R /Lang (fr)', $pdf);
        self::assertStringContainsString('/Title <'.bin2hex('A ijs C').'>', $pdf);
    }

    public function testOnlyTheWinningDisplayControlsLayout(): void
    {
        $html = '<style>span {display:block} #word {display:inline!important} @media screen {span {display:none}}</style>'
            .'<p>A<span id=word style="display:block">B</span>C<span hidden>D</span>E</p>';
        self::assertSame(Pdf::html('<p>ABC<br>D<br>E</p>')->output(), Pdf::html($html)->output());
    }

    #[TestWith([''])]
    #[TestWith(['span::before {content:"+"}'])]
    public function testBlockSpansSeparateWordsInRunningTitles(string $prefix): void
    {
        $css = '@page {@top-center {content:string(title)}} h2 {string-set:title content()} span{display:block}';
        $pdf = Pdf::html('<style>'.$css.$prefix.'</style><h2>Book<span>My order</span>Now</h2>')->output();
        self::assertStringContainsString('/Title <'.bin2hex('Book My order Now').'>', $pdf);
        self::assertStringContainsString('<'.bin2hex('Book My order Now').'> Tj', $pdf);
    }

    public function testForcedBreakAndNamedPageOnAStandaloneBlockSpan(): void
    {
        $html = '<style>@page {size:144px 96px;margin:12px} @page Label {size:120px 72px}'
            .'span {page:Label;break-before:page;padding:2px;border:1px solid}</style>'
            .'<p>Intro</p><span style="display:block">Label</span>';
        $pdf = Pdf::html($html);
        self::assertEquals([new Paper(144, 96, 12), new Paper(120, 72, 12)], $pdf->papers);
        self::assertSame(2, substr_count($pdf->output(), '/S /P '));
    }

    public function testTwoSpansKeepTheirOwnRunningTitlesInOneParagraph(): void
    {
        $css = '@page {@top-left {content:string(name)}} span {display:block;string-set:name content()}'
            .'span + span {break-before:page}';
        $this->assertPdfPages($css, '<p><span>One</span><span>Two</span></p>', ['OneOne', 'TwoTwo']);
    }

    #[TestWith(['<span style="display:block;display:inline;padding:1px">A</span>'])]
    #[TestWith(['<span style="height:10px">A</span>'])]
    #[TestWith(['<span style="display:block;bookmark-level:1">A</span>'])]
    #[TestWith(['<br style="display:block">'])]
    #[TestWith(['<span style="display:inline-block">A</span>'])]
    public function testRejectsUnsupportedCombinations(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }
}
