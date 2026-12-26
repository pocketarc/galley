<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Pdf;

final class RunningHeaderTest extends TestCase
{
    private function margins(Pdf $pdf): array
    {
        preg_match_all('/^stream\n(.*?)endstream/ms', $pdf->output(), $streams);
        $result = [];
        foreach ($streams[1] as $stream) {
            if (!str_contains($stream, '/MCID ')) {
                continue;
            }
            preg_match_all('~/Artifact << /Type /Pagination >> BDC\nBT\n(.*?)ET\nEMC~s', $stream, $boxes);
            $labels = [];
            foreach ($boxes[1] as $box) {
                preg_match_all('/<([0-9a-f]+)> Tj/', $box, $text);
                $labels[] = hex2bin(implode('', $text[1]));
            }
            $result[] = $labels;
        }
        self::assertCount(count($pdf->papers), $result);

        return $result;
    }

    #[TestWith(['string-set-001', [['hello, world']]])]
    #[TestWith(['string-set-002', [['Chapter Title']]])]
    #[TestWith(['string-set-003', [['Chapter Title']]])]
    #[TestWith(['string-set-012', [['Hello, World']]])]
    #[TestWith(['using-strings-001', [['Section One']]])]
    #[TestWith(['using-strings-002', [['Section Six']]])]
    #[TestWith(['using-strings-003', [[], ['Section Two'], ['Section Four']]])]
    #[TestWith(['using-strings-004', [[], ['Chapter Title'], ['Chapter Title'], ['Chapter Title']]])]
    #[TestWith(['using-strings-005', [['Section One'], ['Section Three'], ['Section Six']]])]
    public function testUpstreamRunningTitles(string $name, array $expected): void
    {
        $source = file_get_contents(__DIR__.'/../proof/wpt/css/css-gcpm/'.$name.'.html');
        self::assertIsString($source);
        self::assertSame(1, preg_match('~<style[^>]*>(.*?)</style>~s', $source, $style));
        preg_match_all('~<h[12][^>]*>.*?</h[12]>|<p\b[^>]*>.*?</p>~s', $source, $blocks);
        $html = '<style>'.$style[1].'</style>';
        foreach ($blocks[0] as $block) {
            $html .= str_starts_with($block, '<p') ? '<p>X</p>' : $block;
        }
        self::assertSame($expected, $this->margins(Pdf::html($html)));
    }

    public function testNamedPagesAndViewerLabels(): void
    {
        $path = __DIR__.'/../proof/fixtures/running-headers-';
        $source = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($source);
        self::assertIsString($reference);
        $pdf = Pdf::html($source);
        $fixed = Pdf::html($reference);
        self::assertSame([
            ['North', 'South', 'North / i'],
            ['South', 'East', 'East / ii'],
            ['East', 'East', 'East / iii', 'East'],
        ], $this->margins($pdf));
        self::assertStringContainsString('/PageLabels << /Nums [0 << /S /r', $pdf->output());
        preg_match_all('~/Title <([0-9a-f]+)> /Parent ~', $pdf->output(), $bookmarks);
        self::assertSame(['North', 'South', 'Eastern hills'], array_map(hex2bin(...), $bookmarks[1]));
        preg_match_all('/^stream\n(.*?)endstream/ms', $fixed->output(), $expected);
        preg_match_all('/^stream\n(.*?)endstream/ms', $pdf->output(), $actual);
        self::assertSame($expected[1], $actual[1]);
    }

    public function testSplitHeadingSetsTheWholeTitleOnlyOnItsFirstSheet(): void
    {
        $html = <<<'HTML'
            <style>
              @page {
                size: 280px 84px; margin: 30px 10px;
                @top-left { content: string(h) }
                @bottom-left { content: string(h, first-except) }
              }
              h2 { string-set: h content(); text-transform: uppercase; bookmark-level: none }
            </style>
            <h2>North<span hidden>East</span><br>We<wbr>st</h2><p>Details</p>
            HTML;
        $pdf = Pdf::html($html);
        self::assertSame([['North West'], ['North West', 'North West'], ['North West', 'North West']],
            $this->margins($pdf));
        self::assertStringNotContainsString('/Outlines', $pdf->output());
        self::assertStringNotContainsString('/PageLabels', $pdf->output());
    }

    public function testNamesAreIndependentAndTheWinningDeclarationReplacesTheWholeList(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-left { content: "A" STRING(Tag, FIRST) "/" string(tag) "/" string(missing) } }
              p { string-set: Tag "Old", missing "Old" }
              @media print {
                p.on { string-set: Tag attr(DATA-Code, "B, C") " " CONTENT(text), tag attr(title, content()) !important }
              }
              .next { break-before: page; string-set: none }
            </style>
            <p class="on" style="string-set: none" title="Short">Full</p>
            <p hidden>Secret</p>
            <p class="next">Next</p>
            <p class="on" data-code="D" style="break-before:page">End</p>
            HTML;
        self::assertSame([['AB, C Full/Short/'], ['AB, C Full/Short/'], ['AD End/End/']],
            $this->margins(Pdf::html($html)));
    }

    public function testAnAssignmentOnASheetWithoutMarginBoxesSurvivesAnInvalidTypedAttribute(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-left { content: string(Title, last) } }
              @page :first { @top-left { content: none } }
              h1 { string-set: Title content() }
              h2 { break-before: page; string-set: Title "Other", code attr(data-code raw-string) }
            </style>
            <h1>Opening</h1><h2>Details</h2>
            HTML;
        self::assertSame([[], ['Opening']], $this->margins(Pdf::html($html)));
    }

    public function testInlineContentsAndIndependentCaseChanges(): void
    {
        $css = '<style>@page { @top-left { content: string(Head); text-transform: lowercase } }</style>';
        $pdf = Pdf::html($css.'<h1 style="string-set: Head contents; text-transform: uppercase">Mixed Case</h1>');
        self::assertSame([['mixed case']], $this->margins($pdf));
        self::assertStringContainsString('/Title <'.bin2hex('Mixed Case').'>', $pdf->output());
    }

    public function testAnEmptyValueClearsTheRunningTitle(): void
    {
        $html = '<style>@page { @top-left {content: "[" string(page, last) "]"} }'
            .'h1 {string-set:page attr(title,content())} p {break-before:page}</style>'
            .'<h1>Old</h1><h1 title="">New</h1><p>Next</p>';
        self::assertSame([['[]'], ['[]']], $this->margins(Pdf::html($html)));
    }

    public function testEachTitleCollapsesSpacesWithoutTrimmingTheJoinBetweenParts(): void
    {
        $html = '<style>@page { @top-left {content:"A" string(h) "B"} }'
            .'h1 { string-set:h attr(title) "  " content() attr(data-end,"  ") }</style>'
            .'<h1 title="   ">Red   Fox</h1>';
        self::assertSame([['A Red Fox B']], $this->margins(Pdf::html($html)));
    }

    public function testRepeatedLongValuesMustFitTheMargin(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must fit on one line');
        Pdf::html('<style>@page { @top-center {content:string(name)} } h1 {string-set:name '
            .str_repeat('attr(title) ', 1000).'}</style><h1 title="'.str_repeat('X', 50000).'">Heading</h1>');
    }

    #[TestWith(['p { string-set: heading }'])]
    #[TestWith(['span { string-set: heading content() }'])]
    #[TestWith(['p { string-set: 1heading content() }'])]
    #[TestWith(['p { string-set: default "test" }'])]
    #[TestWith(['p { string-set: none "test" }'])]
    #[TestWith(['p { string-set: x content(), }'])]
    #[TestWith(['p { string-set: x attr(title),,y "z" }'])]
    #[TestWith(['p { string-set: x content(before) }'])]
    #[TestWith(['p { string-set: x attr(title, "a", "b") }'])]
    #[TestWith(['@page { @top-left {content: string()} }'])]
    #[TestWith(['@page { @top-left {content: string(12)} }'])]
    #[TestWith(['@page { @top-left {content: string(inherit)} }'])]
    #[TestWith(['@page { @top-left {content: string(title,)} }'])]
    #[TestWith(['@page { @top-left {content: string(title, next)} }'])]
    #[TestWith(['@page { @top-left {content: string(title, first, last)} }'])]
    public function testUnsupportedSyntax(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p><span>Title</span></p>');
    }
}
