<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class PageBackgroundTest extends TestCase
{
    private const string WHITE = '1.000000 1.000000 1.000000';
    private const string BLUE = '0.000000 0.000000 1.000000';
    private const string RED = '1.000000 0.000000 0.000000';
    private const string YELLOW = '1.000000 1.000000 0.000000';

    public function testTranslucentRedCoversTheEntireBluePage(): void
    {
        $file = dirname(__DIR__).'/proof/wpt/with-local-references/page-boxes/page-box-002-print.html';
        $html = file_get_contents($file);
        self::assertIsString($html);
        $pdf = Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman);
        self::assertEquals([new Paper(480, 288, 0)], $pdf->papers);
        self::assertStringContainsString('/A88 << /CA 0.533333 /ca 0.533333 >>', $pdf->output());
        [$stream] = $this->streams($pdf);
        $sheet = '0.00 0.00 360.00 216.00';
        self::assertStringStartsWith(
            $this->fill(self::BLUE, $sheet)."q\n/A88 gs\n".$this->fill(self::RED, $sheet)."Q\n/P << /MCID 0 >> BDC\nBT\n",
            $stream,
        );
        self::assertSame(2, substr_count($stream, ' re f'));
        self::assertSame(1, substr_count($stream, ' Tj'));
    }

    public function testFirstPageStylesTakePrecedenceOverRightPageStylesAndTextStaysBlack(): void
    {
        $file = dirname(__DIR__).'/proof/wpt/with-local-references/page-boxes/page-box-005-print.html';
        $html = file_get_contents($file);
        self::assertIsString($html);
        $pdf = Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman);
        $paper = new Paper(400, 400, 50, paddingTopPx: 20, paddingRightPx: 20, paddingBottomPx: 20, paddingLeftPx: 20,
            borderTopPx: 10, borderRightPx: 10, borderBottomPx: 10, borderLeftPx: 10);
        self::assertEquals([$paper, $paper, $paper], $pdf->papers);
        $streams = $this->streams($pdf);
        foreach ([
            [self::WHITE, '1.000000 0.647059 0.000000'],
            [self::YELLOW, '1.000000 0.411765 0.705882'],
            ['0.000000 1.000000 1.000000', '0.000000 0.000000 0.000000'],
        ] as $index => [$background, $border]) {
            $stream = $streams[$index];
            self::assertStringStartsWith($this->fill($background, '0.00 0.00 300.00 300.00'), $stream);
            self::assertSame(4, substr_count($stream, $border." RG\n7.50 w 1 J [0 "));
            self::assertSame(1, substr_count($stream, ' rg'));
            self::assertSame(3, substr_count($stream, ' Tj'));
            self::assertStringContainsString("BT\n/F1 12.00 Tf 1 0 0 1 60.00 229.50 Tm ", $stream);
        }
    }

    public function testUpstreamPageBackgroundShowsThroughTheMarginsOnBothSheets(): void
    {
        $file = dirname(__DIR__).'/proof/wpt/css/css-page/page-box-006-print.html';
        $html = file_get_contents($file);
        self::assertIsString($html);
        $pdf = Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman);
        $paper = new Paper(400, 400, 50);
        self::assertEquals([$paper, $paper], $pdf->papers);
        $streams = $this->streams($pdf);
        foreach ([['white', self::WHITE], ['blue', self::BLUE]] as $index => [$name, $color]) {
            $stream = $streams[$index];
            self::assertStringStartsWith(
                $this->fill($color, '0.00 0.00 300.00 300.00')
                .$this->fill(self::YELLOW, '37.50 37.50 225.00 225.00'),
                $stream,
            );
            self::assertSame(2, substr_count($stream, ' re f'));
            self::assertSame(1, substr_count($stream, ' Tj'));
            $text = "Yellow background, {$name} page margins.";
            self::assertStringContainsString('37.50 252.00 Tm <'.bin2hex($text).'> Tj', $stream);
        }
    }

    public function testPageBodyAndBlockPaintInOrderBehindTextAndMarginLabels(): void
    {
        $html = '<style>@page {size:160px 100px; margin:20px 12px 20px 8px; background:currentColor; color:blue;'
            .' @bottom-left {content:counter(page); color:white} }'
            .'body {background:yellow} p {background:red}</style><p>A</p>';
        [$stream] = $this->streams(Pdf::html($html));
        self::assertStringStartsWith(
            $this->fill(self::BLUE, '0.00 0.00 120.00 75.00')
            .$this->fill(self::YELLOW, '6.00 15.00 105.00 45.00')
            .$this->fill(self::RED, '6.00 45.00 105.00 15.00')
            ."/P << /MCID 0 >> BDC\nBT\n/F1 ",
            $stream,
        );
        self::assertSame(3, substr_count($stream, ' re f'));
        self::assertStringContainsString("6.00 49.50 Tm <41> Tj\nET\nEMC\n/Artifact << /Type /Pagination >> BDC\nBT\n"
            .self::WHITE." rg\n/F1 12.00 Tf 1 0 0 1 6.00 4.50 Tm <31> Tj", $stream);
    }

    public function testAutomaticBreaksSelectTheBackgroundForEachSheetWithoutMovingText(): void
    {
        $render = static fn (string $rules) => Pdf::html('<style>@page {size:60px 40px; margin:0}'
            .$rules.'</style><p>ABCDEFGHIJKLMNOPQRSTUVWXYZ</p>');
        $plain = $this->streams($render(''));
        $colored = $this->streams($render('@page :first {background-color:red} @page :right {background:blue}'
            .'@page :left {background:yellow}'));
        self::assertCount(3, $plain);
        self::assertCount(3, $colored);
        foreach ([self::RED, self::YELLOW, self::BLUE] as $index => $color) {
            self::assertSame($this->fill($color, '0.00 0.00 45.00 30.00').$plain[$index], $colored[$index]);
        }
    }

    public function testNamedSheetsUseTheirFinalSizeAndTheWinningPageColor(): void
    {
        $html = '<style>html {color:red} body {color:green} @page {size:120px 80px; margin:10px; background:currentColor}'
            .'@page Report {width:140px; color:blue} @page Report:left {background:yellow}'
            .'@page :left {background-color:currentColor !important}</style>'
            .'A<p style="page:Report">B</p>C';
        $streams = $this->streams(Pdf::html($html));
        self::assertCount(3, $streams);
        self::assertStringStartsWith($this->fill(self::RED, '0.00 0.00 90.00 60.00'), $streams[0]);
        self::assertStringStartsWith($this->fill(self::BLUE, '0.00 0.00 120.00 60.00'), $streams[1]);
        self::assertStringStartsWith($this->fill(self::RED, '0.00 0.00 90.00 60.00'), $streams[2]);
    }

    public function testBackgroundOnlyRulesSharePaperWithoutPlanningSectionsOrCountingPages(): void
    {
        $html = '<style>@page :first {background:red} @page Notes {background:blue; background-color:#ff0}'
            .'@page Notes:left {background:currentColor; color:blue}'
            .'p {min-height:20px; break-before:page}</style><p>A</p><p>B</p>';
        $flow = Flow::read($html, new Paper());
        self::assertFalse($flow->needsSectionPlan());
        self::assertFalse($flow->needsPageNumbers());
        self::assertSame($flow->paper, $flow->paperFor('Notes', 1));
        self::assertSame($flow->paper, $flow->paperFor('', 2));
        self::assertSame('ff0000', $flow->pageBackgroundFor('', 0));
        self::assertSame('ffff00', $flow->pageBackgroundFor('Notes', 0));
        self::assertSame('0000ff', $flow->pageBackgroundFor('Notes', 1));
        self::assertSame('ffff00', $flow->pageBackgroundFor('Notes', 2));
        self::assertNull($flow->pageBackgroundFor('notes', 1));
        self::assertNull($flow->pageBackgroundFor('', 2));
    }

    public function testEmptySheetKeepsItsPageBackgroundWhenTheBodyIsHidden(): void
    {
        $html = '<style>@page {size:120px 80px; margin:0; background-color:rgb(51 102 153)}'
            .'body {background:red}</style><body hidden>A</body>';
        self::assertSame([$this->fill('0.200000 0.400000 0.600000', '0.00 0.00 90.00 60.00')],
            $this->streams(Pdf::html($html)));
    }

    public function testInactivePageBackgroundAddsNoFill(): void
    {
        $html = '<style>@media screen { @page {background:red} } @page Other {background:blue}</style>A';
        self::assertSame(Pdf::html('A')->output(), Pdf::html($html)->output());
    }

    #[DataProvider('unsupportedBackgrounds')]
    public function testUnsupportedBackgroundsFailEvenInInactiveRules(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen { @page {'.$css.'} }</style>A');
    }

    public static function unsupportedBackgrounds(): iterable
    {
        yield ['background-color:none'];
        yield ['background:#ff08 #ff08'];
        yield ['background:linear-gradient(red, blue)'];
        yield ['background:url(paper.png)'];
        yield ['background:blue no-repeat'];
        yield ['@top-left {background:blue no-repeat}'];
    }

    private function streams(Pdf $pdf): array
    {
        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $matches);
        self::assertCount(count($pdf->papers), $matches[1]);

        return $matches[1];
    }

    private function fill(string $color, string $rectangle): string
    {
        return "/Artifact BMC\nq\n{$color} rg\n{$rectangle} re f\nQ\nEMC\n";
    }
}
