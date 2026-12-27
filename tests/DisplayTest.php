<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Html\Markup;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class DisplayTest extends TestCase
{
    #[TestWith(['valid', 108, 30, false])]
    #[TestWith(['valid', 108, 30, true])]
    #[TestWith(['invalid', 55, 0, false])]
    #[TestWith(['invalid', 55, 0, true])]
    public function testUpstreamDisplayValues(string $kind, int $count, int $accepted, bool $variable): void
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
            $supported = $kind === 'valid' && in_array($expected, [
                'none', 'inline', 'block', 'list-item', 'flow-root', 'flow-root list-item',
            ], true);
            try {
                if ($variable) {
                    $doc = Markup::parse('<span style="--row:'.$case[1].';display:var(--row)">A</span>');
                    $span = $doc->querySelector('span');
                    self::assertNotNull($span);
                    $paper = new Paper();
                    $style = (new Stylesheet($doc, $paper))->properties($span, $paper);
                    self::assertSame($expected, $style['display'], $css);
                } else {
                    self::assertSame([['display', $expected, false]], Declarations::parse($css));
                }
                self::assertTrue($supported, $css);
                ++$parsed;
            } catch (InvalidArgumentException $error) {
                self::assertFalse($supported, $css);
                self::assertStringContainsString($css, $error->getMessage());
            }
        }
        self::assertSame($accepted, $parsed);
    }

    public function testDisplayVariablesSetBlockLabelsAndNumberOnlyVisibleItems(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/display-variables-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(1, $pages);
        self::assertCount(6, $pages[0]);
        self::assertSame(['Route', 'North', 'South', 'End'], array_column($pages[0], 'text'));
        self::assertSame([24, 44, 64, 84], array_column($pages[0], 'baselinePx'));
        self::assertSame(['1.', '2.'], [$pages[0][2]->markers[0]->text, $pages[0][3]->markers[0]->text]);
        self::assertEquals(new Rectangle('add8e6', 10, 10, 180, 20), $pages[0][0]);
        self::assertEquals(new Rectangle('add8e6', 10, 70, 180, 20), $pages[0][4]);
    }

    #[TestWith(['var(--absent)'])]
    #[TestWith(['var(--cycle)'])]
    #[TestWith(['initial'])]
    #[TestWith(['unset'])]
    public function testVariableDisplayRespectsTheCascadeAndHiddenAttribute(string $value): void
    {
        $html = '<style>p {--hide:none;--cycle:var(--cycle);display:var(--missing,block)}'
            .'span {display:none;display:'.$value.'} br {display:var(--hide)!important}'
            .'i {display:var(--missing,grid);display:var(--hide)}</style>'
            .'<p hidden>A<span hidden>B</span><br style="display:inline"><i>X</i>C</p>';
        self::assertSame(Pdf::html('<p>ABC</p>')->output(), Pdf::html($html)->output());
    }

    public function testVariableListItemsKeepFractionalMarkerWidths(): void
    {
        $html = '<style>span {--row:list-item;display:var(--row);list-style:decimal inside}</style><span>AB</span>';
        [$wide] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(48, 60, 0))));
        [$narrow] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(47, 60, 0))));
        self::assertSame(['AB'], array_column($wide, 'text'));
        self::assertSame(['', 'AB'], array_column($narrow, 'text'));
        self::assertSame(28.8, $wide[0]->leftPx);
        self::assertSame(28.8, $narrow[0]->leftPx);
        self::assertSame(0, $narrow[1]->leftPx);
        self::assertSame('1.', $wide[0]->markers[0]->text);
        self::assertSame('1.', $narrow[0]->markers[0]->text);
    }

    public function testDisplayVariablesApplyBeforePageSelection(): void
    {
        $html = '<style>@page {size:1px} @page Cover:first {size:120px 60px;margin:10px}'
            .'section {--mode:none;display:var(--mode);page:Draft} p {page:Cover}</style>'
            .'<section>Draft</section><p>A</p>';
        self::assertEquals([new Paper(120, 60, 10)], Pdf::html($html)->papers);
    }

    public function testGeneratedBlocksUseTheWinningDisplayValue(): void
    {
        $html = '<style>p::before {content:"A";padding-left:6px;display:var(--type) flow}'
            .'p::after {content:"C";display:var(--skip,none)}</style><p style="--type:block">B</p>';
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame(['A', 'B'], array_column($lines, 'text'));
        self::assertSame([54, 48], array_column($lines, 'leftPx'));
    }

    #[TestWith(['<p style="display:var(--missing)">A</p>'])]
    #[TestWith(['<div style="--type:inline;display:var(--type,block)">A</div>'])]
    #[TestWith(['<span style="--type:grid;display:var(--type,block)">A</span>'])]
    #[TestWith(['<span style="display:var(--mode,none);width:20px">A</span>'])]
    #[TestWith(['<style>br {display:var(--type,block)}</style>A<br>B'])]
    #[TestWith(['<style>meta {display:var(--type,inline)}</style><meta name="x" content="Y">A'])]
    #[TestWith(['<style>p::before {display:var(--type,inline);width:12px;content:"A"}</style><p>B</p>'])]
    #[TestWith(['<style>p::after {display:var(--type,block);display:inline;padding:2px}</style><p>B</p>'])]
    #[TestWith(['<style>li::marker {display:var(--type,none)}</style><ul><li>A</li></ul>'])]
    #[TestWith(['<style>@page {@top-center {display:var(--type,none)}}</style>A'])]
    public function testUnsupportedDisplayValuesAndContextsFailAfterSubstitution(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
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
            .'<div style="width:1vw;height:1px">&#x113;</div></div>';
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
