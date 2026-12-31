<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class DisplayTest extends TestCase
{
    #[TestWith(['valid', 108, 30])]
    #[TestWith(['invalid', 55, 0])]
    public function testUpstreamDisplayValues(string $kind, int $count, int $accepted): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-display/parsing/display-'.$kind.'.html';
        $html = file_get_contents($path);
        self::assertIsString($html);
        preg_match_all('/test_'.$kind.'_value\("display", "([^"]+)"(?:, "([^"]+)")?\);/', $html, $cases, PREG_SET_ORDER);
        self::assertCount($count, $cases);

        $parsed = 0;
        foreach ($cases as $case) {
            $css = 'display:'.$case[1];
            $expected = $case[2] ?? $case[1];
            if ($kind === 'valid' && in_array($expected, [
                'none', 'inline', 'block', 'list-item', 'flow-root', 'flow-root list-item',
            ], true)) {
                self::assertSame([['display', $expected, false]], Declarations::parse($css));
                ++$parsed;
                continue;
            }
            try {
                Declarations::parse($css);
                self::fail($css);
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString($css, $error->getMessage());
            }
        }
        self::assertSame($accepted, $parsed);
    }

    public function testHiddenNotesCountForShadingButLeaveNoSpaceOrParagraphTag(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/display-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(1, $pages);
        self::assertSame(['Order 17', '2 books', 'Total 42'], array_column($pages[0], 'text'));
        self::assertSame([24, 44, 64], array_column($pages[0], 'baselinePx'));
        self::assertCount(4, $pages[0]);
        self::assertEquals(new Rectangle('eeeeff', 10, 30, 160, 20), $pages[0][1]);

        $bytes = Pdf::html($html)->output();
        self::assertSame(3, substr_count($bytes, '/S /P '));
        preg_match_all('/<([a-f0-9]+)> Tj/', $bytes, $matches);
        self::assertSame(['Order 17', '2 books', 'Total 42'], array_map('hex2bin', $matches[1]));
    }

    public function testHiddenElementsDoNotSplitWordsLinesOrParagraphs(): void
    {
        $html = 'One co<span style="display:none">X<br>Y</span><br style="display:none">f'
            .'<div style="display:none"> Z </div><p style="display:none">!</p>fee'
            .' <span style="display:none">more</span> please';
        $paper = new Paper(58, 40, 0);
        $pdf = Pdf::html($html, $paper);
        self::assertCount(2, $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(2, preg_match_all('/^stream\n(.*?)endstream$/ms', $bytes, $streams));
        foreach ([['One ', 'coffee '], ['please']] as $index => $expected) {
            preg_match_all('/<([a-f0-9]*)> Tj/', $streams[1][$index], $lines);
            self::assertSame($expected, array_map('hex2bin', $lines[1]));
        }

        self::assertSame(1, substr_count($bytes, '/S /P '));
        self::assertSame(2, preg_match_all('~/Type /MCR /Pg (\d+) 0 R /MCID 0~', $bytes, $references));
        self::assertNotSame($references[1][0], $references[1][1]);
        self::assertSame(Pdf::html('One coffee please', $paper)->output(), $bytes);
    }

    public function testInlineStylesMediaAndImportanceCanRestoreNormalDisplay(): void
    {
        $html = '<style>div, p, span, br { display: none } @media print {'
            .'div { display: FLOW /**/ BLOCK } #line { display: inline !important }'
            .'span:last-child { display:inline flow } } @media screen { div { display:none } }</style>'
            .'<div>A<br id=line style="display:none">B<span>C</span></div>'
            .'<p style="display:block">D</p><p class=skip style="display:block">E</p>'
            .'<style>.skip { DISPLAY: NONE !important }</style>';
        self::assertSame(Pdf::html('<div>A<br>BC</div><p>D</p>')->output(), Pdf::html($html)->output());
    }

    public function testHiddenSiblingsKeepTheirPositionsFromBothEnds(): void
    {
        $html = '<style>p:first-child, p:last-child {display:none}'
            .'p:nth-of-type(2):nth-last-child(2) {color:navy}</style><p>A</p><p>B</p><p>C</p>';
        self::assertSame(Pdf::html('<p style="color:navy">B</p>')->output(), Pdf::html($html)->output());
    }

    public function testOnlyTheFirstVisibleBlockDeterminesTheViewport(): void
    {
        $html = '<style>@page {size:1px} @page Cover:first {size:120px 60px;margin:10px}'
            .'.skip {display:none}</style><div style="page:Notes"><span class=skip>Note</span>'
            .'<br class=skip><p class=skip style="height:100px;page:Draft"></p></div>'
            .'<p style="page:Cover;width:100vw;height:100vh;background:green">A</p>';
        $pdf = Pdf::html($html);
        self::assertEquals([new Paper(120, 60, 10)], $pdf->papers);
        self::assertSame($pdf->papers[0], $pdf->paper);
        self::assertStringContainsString('7.50 7.50 75.00 30.00 re f', $pdf->output());
    }

    public function testHiddenPageNamesAndBreaksRequireNeitherPlanningNorAnAvoidanceRetry(): void
    {
        $css = '<style>@page :left {height:100px} @page :first {height:80px}'
            .'p {page:Notes; break-before:page; break-after:avoid; min-height:60px}</style>';
        $flow = Flow::read($css.'A<div style="display:none"><p>B</p></div>C', new Paper());
        self::assertFalse($flow->needsSectionPlan());
        self::assertNull($flow->withoutAvoidance());

        $visible = Flow::read($css.'A<div><p>B</p></div>C', new Paper());
        self::assertTrue($visible->needsSectionPlan());
        self::assertNotNull($visible->withoutAvoidance());
    }

    #[TestWith(['html'])]
    #[TestWith(['body'])]
    public function testHidingTheDocumentKeepsMetadataAndPageLabels(string $tag): void
    {
        $start = '<html lang="en"><title>Order</title><style>@page { @top-center {content:"Page " counter(page)} }';
        $html = $start.$tag.' {display:none;page:Draft} @page Draft {size:1px}</style>'
            .'<body style="background:red;width:1vw"><p style="display:block">A</p>';
        $pdf = Pdf::html($html);
        self::assertCount(1, $pdf->papers);
        self::assertSame(Pdf::html($start.'</style><body></body>')->output(), $pdf->output());
        self::assertStringContainsString('<'.bin2hex('Page 1').'> Tj', $pdf->output());
    }

    public function testStylesInsideHiddenContentStillApplyToVisibleElements(): void
    {
        $html = '<p>Keep</p><div style="display:none"><style>p {color:green}</style>'
            .'<div style="width:1vw;height:1px">&eacute;</div></div>';
        self::assertSame(Pdf::html('<p style="color:green">Keep</p>')->output(), Pdf::html($html)->output());
    }

    #[TestWith(['<span style="display:inline-block">A</span>'])]
    #[TestWith(['<br style="display:flow">'])]
    #[TestWith(['<div style="display:inline">A</div>'])]
    #[TestWith(['<style>@media screen {p {display:inline}}</style><p>A</p>'])]
    #[TestWith(['<style>@page { @top-center { display:none } }</style>'])]
    #[TestWith(['<style>.show {display:inline}</style><meta class=show>'])]
    #[TestWith(['<div style="display:none"><img></div>'])]
    #[TestWith(['<div style="display:none"><p inert>A</p></div>'])]
    #[TestWith(['<div style="display:none"><link rel="stylesheet" href="a.css"></div>'])]
    #[TestWith(['<div style="display:none"><span style="width:20px">A</span></div>'])]
    #[TestWith(['<div style="display:none"><p style="display:contents">A</p></div>'])]
    #[TestWith(['<div style="display:grid; display:none">A</div>'])]
    public function testUnsupportedMarkupAndDeclarationsStillFail(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }
}
