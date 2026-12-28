<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class MarginBoxTest extends TestCase
{
    public function testHeadersAndFootersUseThePrintableWidthAndTheirOwnMarginHeight(): void
    {
        $pdf = Pdf::html(<<<'HTML'
            <style>
              @page {
                size: 240px 180px;
                margin: 40px 30px 30px 10px;
                @top-left { content: "L"; vertical-align: top }
                @top-center { content: "AB" }
                @top-right { content: "X"; vertical-align: bottom }
                @bottom-left { content: "1" }
                @bottom-center { content: "2"; vertical-align: top }
                @bottom-right { content: "3"; vertical-align: bottom }
              }
            </style>
            <p>Body</p>
            HTML);

        $this->assertMargins($pdf, [[
            ['7.50 124.50', 'L'], ['75.30 117.00', 'AB'], ['150.30 109.50', 'X'],
            ['7.50 8.25', '1'], ['78.90 12.00', '2'], ['150.30 4.50', '3'],
        ]]);
        self::assertStringContainsString('7.50 94.50 Tm <426f6479> Tj', $pdf->output());
        self::assertSame(1, substr_count($pdf->output(), '/S /P '));
        self::assertSame(1, substr_count($pdf->output(), '/Type /MCR '));
        self::assertSame(1, substr_count($pdf->output(), '/P << /MCID '));
    }

    public function testGalleyPrintsTheYellowBottomLeftBoxAndOmitsAllThreeRedCornerBoxes(): void
    {
        $path = dirname(__DIR__).'/proof/wpt/with-local-references/margin-boxes/content-001-print.html';
        $html = file_get_contents($path);
        self::assertIsString($html);
        $pdf = Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman);
        self::assertEquals([new Paper(400, 400, 100)], $pdf->papers);
        $this->assertMargins($pdf, [[['75.00 289.50', 'PASS'], ['150.00 289.50', 'PASS']]]);
        preg_match_all('/([\d.]+ [\d.]+ [\d.]+) rg\n([\d.]+ [\d.]+ [\d.]+ [\d.]+) re f/', $pdf->output(), $fills);
        self::assertSame([
            '1.000000 0.411765 0.705882',
            '1.000000 1.000000 0.000000',
            '1.000000 1.000000 0.000000',
        ], $fills[1]);
        self::assertSame([
            '75.00 225.00 75.00 75.00',
            '150.00 225.00 75.00 75.00',
            '75.00 0.00 150.00 75.00',
        ], $fills[2]);
    }

    public function testUpstreamAlignmentLettersFollowTheReferenceRowsAndPaintClockwise(): void
    {
        $path = dirname(__DIR__).'/proof/wpt/css/css-page/margin-boxes/alignment-001-print';
        $html = file_get_contents($path.'.html');
        $reference = file_get_contents($path.'-ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $html = str_replace('<style>', '<style>html {font-size:20px}', $html, $added);
        self::assertSame(1, $added);
        $pdf = Pdf::html($html);
        self::assertEquals([new Paper(550, 400, 50)], $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(16, substr_count($bytes, '/Type /Pagination'));
        self::assertSame(1, substr_count($bytes, '/S /P '));
        preg_match_all('~/Type /Pagination >> BDC\nBT\n0\.000000 0\.000000 1\.000000 rg\n'
            .'/F1 10\.50 Tf 1 0 0 1 ([\d.]+ [\d.]+) Tm <([0-9a-f]+)> Tj~', $bytes, $matches);
        $letters = array_map(hex2bin(...), $matches[2]);
        self::assertSame(range('A', 'P'), $letters);
        $positions = array_combine($letters, $matches[1]);

        preg_match_all('~<div>([A-P])</div>~', $reference, $cells);
        self::assertCount(16, $cells[1]);
        self::assertSame([
            '31.20 279.00', '37.50 279.00', '203.10 279.00', '368.70 279.00', '375.00 279.00',
            '15.60 253.50', '390.60 253.50',
            '15.60 147.75', '390.60 147.75',
            '15.60 42.00', '390.60 42.00',
            '31.20 16.50', '37.50 16.50', '203.10 16.50', '368.70 16.50', '375.00 16.50',
        ], array_map(static fn (string $letter) => $positions[$letter], $cells[1]));
    }

    public function testOverridesAlignTextWithinEachBoxOnAsymmetricSheets(): void
    {
        $pdf = Pdf::html(<<<'HTML'
            <style>
              @page {
                size: 220px 160px;
                margin: 30px 40px 30px 20px;
                @right-bottom { content: "D"; text-align: end; vertical-align: top }
                @left-top { content: "B"; text-align: right; vertical-align: bottom }
                @bottom-right-corner { content: "E"; text-align: right; vertical-align: top }
                @top-left-corner { content: "A"; text-align: start; vertical-align: bottom }
                @right-top { content: "C"; text-align: left; vertical-align: bottom }
                @left-middle { content: "" }
              }
              @page :left { @left-middle { content: none } }
            </style>
            X<p style="break-before:page">Y</p>
            HTML);
        $shared = [['0.00 102.00', 'A'], ['135.00 64.50', 'C'], ['157.80 49.50', 'D'], ['157.80 12.00', 'E']];
        $this->assertMargins($pdf, [
            [...$shared, ['7.80 64.50', 'B']],
            [...$shared, ['7.80 27.00', 'B']],
        ]);
        preg_match_all('~/Type /Pagination >> BDC\nBT\n[^\n]* Tm <([a-f0-9]+)> Tj~', $pdf->output(), $matches);
        self::assertSame('ACDEBACDEB', hex2bin(implode('', $matches[1])));
    }

    public function testCornersAndSidesUseEachSheetsMarginsAndFinalCounters(): void
    {
        $pdf = Pdf::html(<<<'HTML'
            <style>
              @page {
                size: 180px 120px;
                margin: 20px 30px;
                @right-middle { content: counter(page) }
                @top-left-corner { content: counter(pages) }
              }
              @page Notes:left {
                margin: 30px 40px 20px 50px;
                counter-reset: page 11;
                @right-middle { text-align: end }
              }
            </style>
            X<div style="page:Notes">Y</div>
            HTML);
        $this->assertMargins($pdf, [
            [['15.30 79.50', '2'], ['120.15 42.00', '1']],
            [['30.30 75.75', '2'], ['120.60 38.25', '12']],
        ]);
    }

    public function testAlignmentWithinProportionalBoxesKeepsTheMiddleBoxCentered(): void
    {
        $pdf = Pdf::html(<<<'HTML'
            <style>
              @page {
                size: 192px 100px;
                margin: 20px 0;
                @top-left { content: "aa"; text-align: right }
                @top-right { content: "b"; text-align: left }
                @bottom-left { content: "aa"; text-align: right }
                @bottom-center { content: "Q" }
                @bottom-right { content: "b"; text-align: left }
              }
            </style>
            Body
            HTML);

        $this->assertMargins($pdf, [[
            ['81.60 64.50', 'aa'], ['96.00 64.50', 'b'],
            ['43.20 4.50', 'aa'], ['68.40 4.50', 'Q'], ['86.40 4.50', 'b'],
        ]]);
    }

    public function testProportionalTextUsesTheRootFontSizeAndGlyphAdvances(): void
    {
        $html = '<style>:root { font-size:20px } @page { size:200px 120px; margin:31px 10px;'
            .'@top-right { content:"Wi" } @bottom-center { content:"Wi" } }</style>Body';
        $this->assertMargins(Pdf::html($html, font: Font::TimesRoman), [[
            ['124.17 74.25', 'Wi'], ['65.835000 7.50', 'Wi'],
        ]], '15.00');
    }

    public function testLabelsUseTheFinalCountAcrossAutomaticAndForcedBreaks(): void
    {
        $html = '<style>@page { size:96px 60px; margin:20px 0;'
            .'@bottom-center { content:counter(page) "/" counter(pages) } }</style>'
            .'<p>'.str_repeat('X', 90).'</p><div style="break-before:page">End</div>';
        $pdf = Pdf::html($html);
        $expected = [];
        for ($page = 1; $page <= 9; ++$page) {
            $expected[] = [['21.60 4.50', $page.'/10']];
        }
        $expected[] = [['18.00 4.50', '10/10']];
        $this->assertMargins($pdf, $expected);
        self::assertSame(2, substr_count($pdf->output(), '/S /P '));
        self::assertSame(10, substr_count($pdf->output(), '/Type /MCR '));
    }

    public function testOuterFootersKeepAlternatingWhenAChapterRestartsTheCounter(): void
    {
        $pdf = Pdf::html(<<<'HTML'
            <style>
              @page :right { @bottom-right { content: counter(page) "/" counter(pages) } }
              @page :left { @bottom-left { content: counter(page) "/" counter(pages) } }
              @page Chapter:left { counter-reset: page; @top-left { content: "Chapter" } }
            </style>
            A<div style="page:Chapter">B<p style="break-before:page">C</p></div>D
            HTML);

        $this->assertMargins($pdf, [
            [['554.40 15.00', '1/4']],
            [['36.00 771.00', 'Chapter'], ['36.00 15.00', '1/4']],
            [['554.40 15.00', '2/4']],
            [['36.00 15.00', '3/4']],
        ]);
        foreach ($pdf->papers as $paper) {
            self::assertSame($pdf->paper, $paper);
        }
    }

    public function testEachSideIncrementsTheCounterAcrossAutomaticAndForcedBreaks(): void
    {
        $pdf = Pdf::html(<<<'HTML'
            <style>
              @page { size: 96px 80px; margin: 20px 0 }
              @page :right { counter-increment: page 2; @top-right { content: counter(page) } }
              @page :left { counter-increment: page 3; @top-left { content: counter(page) } }
            </style>
            <p>ABCDEFGHIJKLMNOPQRSTU</p><p style="break-before:page">End</p>
            HTML);

        $this->assertMargins($pdf, [
            [['64.80 49.50', '2']],
            [['0.00 49.50', '5']],
            [['64.80 49.50', '7']],
        ]);
        preg_match_all('/ 0\.00 (?:34|19)\.50 Tm <([0-9a-f]+)> Tj/', $pdf->output(), $lines);
        self::assertSame(['ABCDEFGHIJ', 'KLMNOPQRST', 'U', 'End'], array_map('hex2bin', $lines[1]));
    }

    public function testAnOversizedLeftLabelIsIgnoredUntilThereIsALeftSheet(): void
    {
        $style = <<<'HTML'
            <style>
              @page { size: 96px 60px; margin: 20px 0 }
              @page :right { counter-set: page 0; @top-right { content: counter(page) } }
              @page :left { @top-left { content: "12345678901" } }
            </style>
            HTML;
        $empty = Pdf::html($style);
        $this->assertMargins($empty, [[['64.80 34.50', '0']]]);
        self::assertStringNotContainsString('/MCID', $empty->output());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The text in the page margin must fit on one line');
        Pdf::html($style.'A<br>B');
    }

    #[DataProvider('counterLimits')]
    public function testCounterLimitsApplyEvenWithoutVisibleLabels(string $step, string $box): void
    {
        $style = '<style>@page { counter-increment:page '.$step.'; '.$box.' }</style>';
        $this->assertMargins(Pdf::html($style.'A'), [[]]);

        if (PHP_INT_SIZE === 4) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('The page counter is outside the supported integer range.');
        }
        $this->assertMargins(Pdf::html($style.'A<p style="break-before:page">B</p>'), [[], []]);
    }

    public static function counterLimits(): iterable
    {
        foreach (['2147483647', '-2147483648'] as $step) {
            yield [$step, ''];
            yield [$step, '@top-left { content:none }'];
            yield [$step, '@top-left { content:"" }'];
        }
    }

    public function testNestedPageNamesCanSharePaperAndChangeTheCounterStep(): void
    {
        $pdf = Pdf::html(<<<'HTML'
            <style>
              @page { @bottom-right { content: counter(page) "/" counter(pages) } }
              @page Outer { counter-increment: page 0; @top-left { content: "Outer" } }
              @page Inner { counter-increment: page -2; @top-left { content: "Inner" } }
              @page Outer:first { counter-increment: page 1; @top-left { content: "Cover" } }
            </style>
            <div style="page:Outer">A<div style="page:Inner">B</div>C</div>D
            HTML);

        $this->assertMargins($pdf, [
            [['36.00 771.00', 'Cover'], ['554.40 15.00', '1/4']],
            [['36.00 771.00', 'Inner'], ['547.20 15.00', '-1/4']],
            [['36.00 771.00', 'Outer'], ['547.20 15.00', '-1/4']],
            [['554.40 15.00', '0/4']],
        ]);
        foreach ($pdf->papers as $paper) {
            self::assertSame($pdf->paper, $paper);
        }
    }

    public function testTheCoverCanOmitItsNumberAndUseDifferentDimensions(): void
    {
        $html = '<style>@page { size:192px 80px; margin:20px 0; @top-right { content:counter(page) } }'
            .'@page :first { size:48px 20px; margin:0; @top-right { content:none } }</style>'
            .'<p>12345678901234567890123456</p>';
        $this->assertMargins(Pdf::html($html), [[], [['136.80 49.50', '2']]]);
    }

    public function testSheetsWithoutBodyTextCanHaveLabelsWithoutParagraphTags(): void
    {
        $style = '<style>body { page:Main } @page Main { counter-increment:page 0;'
            .'@top-left { content:counter(page) } } @page Blank { @bottom-left { content:counter(pages) } }</style>';
        $empty = Pdf::html($style);
        $this->assertMargins($empty, [[['36.00 771.00', '0']]]);
        self::assertStringNotContainsString('/MCID', $empty->output());

        $pdf = Pdf::html($style.'<div style="height:20px;page:Blank"></div>A');
        $this->assertMargins($pdf, [[['36.00 15.00', '2']], [['36.00 771.00', '1']]]);
        self::assertSame(1, substr_count($pdf->output(), '/S /P '));
    }

    public function testCssEscapesAndDelimitersStayInsideTheText(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-left { content: "\50 age \"x\"; } /*ok*/ \\ " counter(page, decimal) } }
            </style>
            Text
            HTML;
        $this->assertMargins(Pdf::html($html), [[['36.00 771.00', 'Page "x"; } /*ok*/ \\ 1']]]);
    }

    public function testLongLabelsRespectThePdfStringLimit(): void
    {
        $text = str_repeat('i', 65535);
        $html = '<style>:root { font-size:1px } @page { size:19200px 20px; margin:2px 0;'
            .'@top-left { content:"'.$text.'" counter(page) } }</style>Body';
        $pdf = Pdf::html($html, font: Font::TimesRoman);
        self::assertStringContainsString('Tm <'.bin2hex($text)."> Tj\n<31> Tj\nET\nEMC", $pdf->output());
    }

    #[DataProvider('labelFonts')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testLabelsBeyondThe32BitAdvanceRangeRaiseALayoutError(Font $font): void
    {
        $html = '<style>@page { @top-left { content:"'.str_repeat('A', 3_600_000).'" } }</style>Body';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The text in the page margin must fit on one line');
        Pdf::html($html, font: $font);
    }

    public static function labelFonts(): iterable
    {
        yield [Font::Courier];
        yield [Font::TimesRoman];
    }

    public function testUnusedAndSuppressedLabelsDoNotNeedSpace(): void
    {
        $base = '<style>@page { margin:0 }';
        $rules = '@page { @top-left { content: "Unused" } @bottom-right { content: "   " } }'
            .'@page :first { @top-left { content:normal } } @page Notes { @bottom-right { content:"Unused" } }';
        self::assertSame(Pdf::html($base.'</style>Body')->output(), Pdf::html($base.$rules.'</style>Body')->output());
    }

    #[DataProvider('oversizeLabels')]
    public function testLabelsMustFitOnEverySheet(string $css, string $body = 'X'): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@page { size:96px 80px; margin:20px 0 }'.$css.'</style>'.$body);
    }

    public static function oversizeLabels(): iterable
    {
        yield ['@page { margin-top:19px; @top-left { content:"X" } }'];
        yield ['@page { margin-bottom:0; @bottom-center { content:counter(page) } }'];
        yield ['@page { @top-right { content:"12345678901" } }'];
        yield ['@page { @top-left { content:"123456" } @top-right { content:"12345" } }'];
        yield ['@page { @bottom-left { content:"12345" } @bottom-center { content:"A" } }'];
        yield ['@page { @bottom-left { content:"123456" } @bottom-center { content:"" } }'];
        yield ['@page { @top-left { content:"123456789" counter(page) } }', str_repeat('X', 181)];
        yield ['@page { @top-left-corner { content:"X" } }'];
        yield ['@page { margin:19px 10px; @bottom-right-corner { content:"X" } }'];
        yield ['@page { margin-right:9px; @right-top { content:"X" } }'];
        yield ['@page { margin-left:10px; @left-top { content:"X" } @left-middle { content:"Y" } }'];
        yield ['@page { margin:21px 10px; @right-top { content:"X" } @right-bottom { content:"Y" } }'];
        yield ['@page { margin:21px 10px; @left-bottom { content:"X" } @left-middle { content:"" } }'];
        yield ['@page { margin-right:10px; @right-middle { content:counter(page) } }'
            .'@page :first { counter-set:page 9 }', 'X<p style="break-before:page">Y</p>'];
        yield ['@page { margin-left:10px; @bottom-left-corner { content:counter(pages) } }', str_repeat('X', 145)];
        yield ['@page Narrow { size:48px 80px; @top-center { content:"123456" } }', 'A<p style="page:Narrow">B</p>'];
    }

    #[DataProvider('counterInputs')]
    public function testUpstreamPageCounterInputs(string $id, array $labels): void
    {
        $file = dirname(__DIR__).'/proof/wpt/with-local-references/margin-boxes/content-'.$id.'-print.html';
        $html = file_get_contents($file);
        self::assertNotFalse($html);
        $pdf = Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman);
        $this->assertMargins($pdf, $labels);
    }

    public static function counterInputs(): iterable
    {
        $pages = [];
        foreach ([1, 2, 3] as $page) {
            $pages[] = [['48.00 205.50', "Page {$page} of 3"], ['48.00 37.50', "Page {$page} of 3"]];
        }
        yield ['004', $pages];
        $pages[0] = [];
        yield ['005', $pages];
        yield ['007', $pages];
        yield ['008', [
            [['48.00 205.50', 'There are 4 pages'], ['48.00 37.50', '2']],
            [['48.00 37.50', '4']],
            [['48.00 37.50', '6']],
            [['48.00 37.50', '8']],
        ]];
        yield ['009', [
            [['48.00 205.50', 'There are 4 pages'], ['48.00 37.50', '0']],
            [['48.00 37.50', '3']],
            [['48.00 37.50', '3']],
            [['48.00 37.50', '6']],
        ]];
        $footers = $both = [];
        foreach (['11', '12', '13', '14'] as $value) {
            $footers[] = [['48.00 37.50', $value]];
            $both[] = [['48.00 205.50', $value], ['48.00 37.50', '3']];
        }
        yield ['010', $footers];
        yield ['011', $both];
        $left = [['48.00 205.50', '6'], ['180.00 205.50', '7'], ['48.00 37.50', '5']];
        yield ['012', [
            [['48.00 205.50', '11'], ['180.00 205.50', '12'], ['48.00 37.50', '14']],
            $left,
            [['48.00 205.50', '12'], ['180.00 205.50', '13'], ['48.00 37.50', '15']],
            $left,
        ]];
        yield ['013', array_fill(0, 4, [['48.00 205.50', '4'], ['48.00 37.50', '4']])];
    }

    private function assertMargins(Pdf $pdf, array $expected, string $fontSize = '12.00'): void
    {
        preg_match_all('/^<< \/Length (\d+) >>\nstream\n(.*?)endstream$/ms', $pdf->output(), $streams, PREG_SET_ORDER);
        self::assertCount(count($expected), $pdf->papers);
        self::assertCount(count($expected), $streams);
        foreach ($streams as $index => [, $length, $body]) {
            self::assertSame($length, strval(strlen($body)));
            $start = "/Artifact << /Type /Pagination >> BDC\nBT\n";
            self::assertSame(count($expected[$index]), substr_count($body, $start));
            foreach ($expected[$index] as [$position, $text]) {
                self::assertStringContainsString($start."/F1 {$fontSize} Tf 1 0 0 1 {$position} Tm <"
                    .bin2hex($text)."> Tj\nET\nEMC\n", $body);
            }
        }
    }
}
