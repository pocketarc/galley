<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Layout\TextLine;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class MirroredMarginsTest extends TestCase
{
    private const string PAGES = '@page { size:128px 80px; margin:0 }'
        .'@page :right { margin:12px 8px 28px 24px }'
        .'@page :left { margin:28px 24px 12px 8px }';

    public function testTextAndBackgroundsFollowTheMarginsOnAlternatingSheets(): void
    {
        $html = '<style>'.self::PAGES.'body { background:blue } p { background:yellow; break-after:page }</style>'
            .'<p>A</p><p>B</p><p>C</p><p>D</p>';
        $pdf = Pdf::html($html);
        $right = new Paper(128, 80, 0, 12, 8, 28, 24);
        $left = new Paper(128, 80, 0, 28, 24, 12, 8);
        self::assertEquals([$right, $left, $right, $left], $pdf->papers);
        self::assertSame($pdf->papers[0], $pdf->paper);
        self::assertSame(1, substr_count($pdf->output(), '/MediaBox'));
        self::assertStringContainsString('/MediaBox [0 0 96.00 60.00]', $pdf->output());

        foreach ($this->streams($pdf) as $index => $stream) {
            [$body, $block, $text] = $index % 2 === 0
                ? ['18.00 21.00', '18.00 36.00', '18.00 40.50']
                : ['6.00 9.00', '6.00 24.00', '6.00 28.50'];
            self::assertSame(2, substr_count($stream, ' re f'));
            self::assertStringContainsString("0.000000 0.000000 1.000000 rg\n{$body} 72.00 30.00 re f", $stream);
            self::assertStringContainsString("1.000000 1.000000 0.000000 rg\n{$block} 72.00 15.00 re f", $stream);
            self::assertStringContainsString("1 0 0 1 {$text} Tm <".bin2hex('ABCD'[$index]).'> Tj', $stream);
        }
    }

    public function testWrappedLinesOfOneParagraphMoveWithEachSheet(): void
    {
        $html = '<style>'.self::PAGES.'</style><p>one two three four five six seven eight nine ten</p>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));

        self::assertSame([
            [['one two', 24, 26], ['three four', 24, 46]],
            [['five six', 8, 42], ['seven', 8, 62]],
            [['eight nine', 24, 26], ['ten', 24, 46]],
        ], $this->lines($pages));
        self::assertCount(1, array_unique(array_column(array_merge(...$pages), 'paragraph')));
    }

    public function testAutomaticBreaksAllowDifferentSheetSizesWithTheSamePrintableDimensions(): void
    {
        $html = '<style>@page :right { size:130px 40px; margin:10px 10px 10px 20px }'
            .'@page :left { size:140px 60px; margin:10px 30px 30px 10px }</style>A<br>B<br>C<br>D';
        $pdf = Pdf::html($html);
        $right = new Paper(130, 40, 0, 10, 10, 10, 20);
        $left = new Paper(140, 60, 0, 10, 30, 30, 10);
        self::assertEquals([$right, $left, $right, $left], $pdf->papers);
        self::assertSame(1, substr_count($pdf->output(), '/MediaBox [0 0 97.50 30.00]'));
        self::assertSame(2, substr_count($pdf->output(), '/MediaBox [0 0 105.00 45.00]'));
        foreach ($this->streams($pdf) as $index => $stream) {
            $position = $index % 2 === 0 ? '15.00 12.00' : '7.50 27.00';
            self::assertStringContainsString("1 0 0 1 {$position} Tm <", $stream);
        }
    }

    public function testNestedPercentageWidthAndBordersFollowEachFragment(): void
    {
        $html = '<style>'.self::PAGES.'div { padding:0 8px }'
            .'p { width:50%; border:2px solid red; background:yellow }</style>'
            .'<div><p>ABCDEFGHIJKLMNOP</p></div>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));

        self::assertSame([
            [['ABCD', 34, 28]],
            [['EFGH', 18, 42], ['IJKL', 18, 62]],
            [['MNOP', 34, 26]],
        ], $this->lines($pages));
        self::assertSame([5, 5, 5], array_map('count', $pages));
        self::assertContainsEquals(new Rectangle('ff0000', 32, 12, 44, 2), $pages[0]);
        self::assertContainsEquals(new Rectangle('ff0000', 32, 32, 44, 2), $pages[2]);
        foreach ([[32, 14, 20], [16, 28, 40], [32, 12, 20]] as $index => [$left, $top, $height]) {
            self::assertContainsEquals(new Rectangle('ff0000', $left, $top, 2, $height), $pages[$index]);
            self::assertContainsEquals(new Rectangle('ff0000', $left + 42, $top, 2, $height), $pages[$index]);
            self::assertContainsEquals(new Rectangle('ffff00', $left + 2, $top, 40, $height), $pages[$index]);
        }
    }

    public function testResettingThePageCounterDoesNotChangeTheSideOrFooterPosition(): void
    {
        $pdf = Pdf::html(<<<'HTML'
            <style>
              @page { size:128px 80px; margin:0 }
              @page :first { counter-reset:page 1 }
              @page :right {
                margin:24px 8px 36px 24px;
                @bottom-right { content:"R" counter(page) "/" counter(pages) }
              }
              @page :left {
                margin:36px 24px 24px 8px;
                @bottom-left { content:"L" counter(page) "/" counter(pages) }
              }
            </style>
            A<br>B<br>C
            HTML);

        $right = new Paper(128, 80, 0, 24, 8, 36, 24);
        $left = new Paper(128, 80, 0, 36, 24, 24, 8);
        self::assertEquals([$right, $left, $right], $pdf->papers);
        $labels = [['61.20 10.50', 'R2/3'], ['6.00 6.00', 'L3/3'], ['61.20 10.50', 'R4/3']];
        $start = "/Artifact << /Type /Pagination >> BDC\nBT\n";
        foreach ($this->streams($pdf) as $index => $stream) {
            [$position, $label] = $labels[$index];
            self::assertSame(1, substr_count($stream, $start));
            self::assertStringContainsString($start."/F1 12.00 Tf 1 0 0 1 {$position} Tm <"
                .bin2hex($label)."> Tj\nET\nEMC\n", $stream);
        }
    }

    public function testChangingThePageNameAtAForcedBreakKeepsThePhysicalSide(): void
    {
        $html = '<style>'.self::PAGES.'@page Notes:left { margin:24px 20px 16px 12px }'
            .'@page Notes:right { margin:16px 12px 24px 20px }</style>'
            .'<body style="page:Main">A<div style="page:Notes; break-before:page">B<br>C<br>D</div>E';
        $sheets = iterator_to_array(TextLayout::sheets(Flow::read($html, new Paper())));

        self::assertSame(['Main', 'Notes', 'Notes', 'Main'], array_column($sheets, 2));
        self::assertEquals([
            new Paper(128, 80, 0, 12, 8, 28, 24),
            new Paper(128, 80, 0, 24, 20, 16, 12),
            new Paper(128, 80, 0, 16, 12, 24, 20),
            new Paper(128, 80, 0, 28, 24, 12, 8),
        ], array_column($sheets, 0));
        self::assertSame([
            [['A', 24, 26]],
            [['B', 12, 38], ['C', 12, 58]],
            [['D', 20, 30]],
            [['E', 8, 42]],
        ], $this->lines(array_column($sheets, 1)));
    }

    public function testParagraphRewrapsOnMirroredSheetsAfterASmallerFirstPage(): void
    {
        $html = '<style>'.self::PAGES.'@page :first { size:60px 32px; margin:6px }</style>'
            .'<p>12345ABCDEFGHIJabcdefghijKLMNOPQRSTklmnopqrstZ</p>';
        $pdf = Pdf::html($html);
        $left = new Paper(128, 80, 0, 28, 24, 12, 8);
        $right = new Paper(128, 80, 0, 12, 8, 28, 24);
        self::assertEquals([new Paper(60, 32, 6), $left, $right, $left], $pdf->papers);
        self::assertSame(1, substr_count($pdf->output(), '/MediaBox [0 0 45.00 24.00]'));
        self::assertSame(3, substr_count($pdf->output(), '/MediaBox [0 0 96.00 60.00]'));
        self::assertSame(1, substr_count($pdf->output(), '/S /P '));
        self::assertSame(4, substr_count($pdf->output(), '/Type /MCR '));

        $expected = [
            [['4.50 9.00', '12345']],
            [['6.00 28.50', 'ABCDEFGHIJ'], ['6.00 13.50', 'abcdefghij']],
            [['18.00 40.50', 'KLMNOPQRST'], ['18.00 25.50', 'klmnopqrst']],
            [['6.00 28.50', 'Z']],
        ];
        foreach ($this->streams($pdf) as $index => $stream) {
            self::assertSame(count($expected[$index]), substr_count($stream, ' Tj'));
            foreach ($expected[$index] as [$position, $text]) {
                self::assertStringContainsString("1 0 0 1 {$position} Tm <".bin2hex($text).'> Tj', $stream);
            }
        }
    }

    public function testUpstreamFacingPagesPlaceOneYellowSquareInEachExpectedCorner(): void
    {
        $file = dirname(__DIR__).'/proof/wpt/css/css-page/page-left-right-001-print.html';
        $html = file_get_contents($file);
        self::assertNotFalse($html);
        $pdf = Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman);
        $right = new Paper(600, 300, 0, 200, 500, 0, 0);
        $left = new Paper(600, 300, 0, 0, 0, 200, 500);
        self::assertEquals([$right, $left, $right, $left], $pdf->papers);

        foreach ($this->streams($pdf) as $index => $stream) {
            [$corner, $lines] = $index % 2 === 0
                ? ['0.00 0.00', ['0.00 64.50' => 'bottom left ', '0.00 49.50' => 'corner']]
                : ['375.00 150.00', ['375.00 214.50' => 'top right corner']];
            self::assertSame(1, substr_count($stream, ' re f'));
            self::assertStringContainsString("1.000000 1.000000 0.000000 rg\n{$corner} 75.00 75.00 re f", $stream);
            self::assertSame(count($lines), substr_count($stream, ' Tj'));
            foreach ($lines as $position => $text) {
                self::assertStringContainsString("1 0 0 1 {$position} Tm <".bin2hex($text).'> Tj', $stream);
            }
        }
    }

    public function testForcedBreaksMeasureTheNextFragmentAtItsNewWidth(): void
    {
        $html = '<style>@page { margin:0 } @page :right { size:52px 44px } @page :left { size:100px 64px }</style>'
            .'<div style="border:2px solid blue">A<p style="break-before:page;break-after:page">1234567890</p>'
            .'<p>123456</p></div>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));

        self::assertSame([
            [['A', 2, 16]],
            [['1234567890', 2, 14]],
            [['12345', 2, 14], ['6', 2, 34]],
        ], $this->lines($pages));
        self::assertSame([4, 3, 5], array_map('count', $pages));
        self::assertContainsEquals(new Rectangle('0000ff', 0, 0, 52, 2), $pages[0]);
        self::assertContainsEquals(new Rectangle('0000ff', 98, 0, 2, 20), $pages[1]);
        self::assertContainsEquals(new Rectangle('0000ff', 0, 40, 52, 2), $pages[2]);
    }

    public function testOnlyAnAutomaticContinuationUsesTheFirstSectionsLeftPage(): void
    {
        $html = '<style>@page { size:96px 20px; margin:0 } @page :left { size:1px }'
            .'@page Notes:left { size:120px 40px }</style>A';
        $first = new Paper(96, 20, 0);
        self::assertEquals([$first], Pdf::html($html)->papers);
        self::assertEquals([$first, new Paper(120, 40, 0)], Pdf::html($html.'<p style="page:Notes">B</p>')->papers);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('sheet width and height');
        Pdf::html($html.'<br>B');
    }

    public function testAnUnusedSideRuleLeavesAnAvoidedBreakIntact(): void
    {
        $html = '<style>@page { size:96px 40px; margin:0 } @page Notes:left { size:1px }</style>'
            .'A<div style="break-inside:avoid">B<br>C</div>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([[['A', 0, 14]], [['B', 0, 14], ['C', 0, 34]]], $this->lines($pages));
    }

    public function testNamedSectionAfterTwoAutomaticBreaksOnlyResolvesItsActualSide(): void
    {
        $html = '<style>@page { margin:0; size:96px 40px } @page :first { size:48px 20px }'
            .'@page Section:right { size:1px } @page Section:left { size:48px 60px }</style>'
            .'<div style="background:yellow"><div style="break-inside:avoid">'
            .'A<br>B<br>C<br>D<br>E<div style="page:Section">123456</div></div></div>';
        $sheets = iterator_to_array(TextLayout::sheets(Flow::read($html, new Paper())));

        self::assertSame(['', '', '', 'Section'], array_column($sheets, 2));
        self::assertSame([
            [['A', 0, 14]],
            [['B', 0, 14], ['C', 0, 34]],
            [['D', 0, 14], ['E', 0, 34]],
            [['12345', 0, 14], ['6', 0, 34]],
        ], $this->lines(array_column($sheets, 1)));
    }

    public function testASizedEmptyBlockTakesTheWholeLeftSheet(): void
    {
        $html = '<style>@page { margin:0 } @page :right { size:52px 44px } @page :left { size:100px 64px }</style>'
            .'A<div style="break-before:page;height:64px;width:100px;background:green;break-after:page"></div>B';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([[['A', 0, 14]], [], [['B', 0, 14]]], $this->lines($pages));
        self::assertEquals([new Rectangle('008000', 0, 0, 100, 64)], $pages[1]);
    }

    public function testAlternatingHeightsKeepTheParagraphAndFootersOnTheirOwnSheets(): void
    {
        $html = file_get_contents(dirname(__DIR__).'/proof/fixtures/variable-height-print.html');
        self::assertNotFalse($html);
        $pdf = Pdf::html($html);
        $right = new Paper(144, 100, 0, 16, 16, 24, 32);
        $left = new Paper(144, 100, 0, 36, 32, 44, 16);
        self::assertEquals([$right, $left, $right, $left], $pdf->papers);
        self::assertSame(1, substr_count($pdf->output(), '/S /P '));
        self::assertSame(4, substr_count($pdf->output(), '/Type /MCR '));

        $expected = [
            ['52.50' => 'Line 1 ', '37.50' => 'Line 2 ', '22.50' => 'Line 3 ', '7.50' => '1/4'],
            ['37.50' => 'Line 4 ', '22.50' => '2/4'],
            ['52.50' => 'Line 5 ', '37.50' => 'Line 6 ', '22.50' => 'Line 7 ', '7.50' => '3/4'],
            ['37.50' => 'Line 8', '22.50' => '4/4'],
        ];
        foreach ($this->streams($pdf) as $index => $stream) {
            [$x, $box] = $index % 2 === 0 ? ['24.00', '18.00 72.00 45.00'] : ['12.00', '33.00 72.00 15.00'];
            self::assertSame(1, substr_count($stream, ' re f'));
            self::assertStringContainsString("1.000000 1.000000 0.000000 rg\n{$x} {$box} re f", $stream);
            self::assertSame(count($expected[$index]), substr_count($stream, ' Tj'));
            foreach ($expected[$index] as $y => $label) {
                self::assertStringContainsString("1 0 0 1 {$x} {$y} Tm <".bin2hex($label).'> Tj', $stream);
            }
        }
    }

    public function testForcedAndNamedBreaksResetWhichHeightTheNextRowsUse(): void
    {
        $html = '<style>@page { size:96px 40px; margin:0 } @page :left { size:96px 20px }'
            .'@page Notes:left { size:48px 60px } @page Notes:right { size:48px 20px }</style>'
            .'A<br>B<br>C<br>D<div style="page:Notes">E<br>F<br>G<br>H'
            .'<p style="break-before:page">I<br>J<br>K<br>L</p></div>M';
        $sheets = iterator_to_array(TextLayout::sheets(Flow::read($html, new Paper())));
        self::assertSame(['', '', '', 'Notes', 'Notes', 'Notes', 'Notes', ''], array_column($sheets, 2));
        self::assertSame([40, 20, 40, 60, 20, 60, 20, 20], array_column(array_column($sheets, 0), 'printableHeightPx'));
        self::assertSame([['A', 'B'], ['C'], ['D'], ['E', 'F', 'G'], ['H'], ['I', 'J', 'K'], ['L'], ['M']],
            array_map(static fn (array $sheet) => array_column($sheet[1], 'text'), $sheets));
    }

    public function testTheThirdSheetMustFitOneLineEvenWhenItHoldsOnlyASmallEmptyBlock(): void
    {
        $html = '<style>@page { size:96px 20px; margin:0 } @page :right { height:19px }'
            .'@page :first { height:20px }</style>A<br>B';
        self::assertCount(2, Pdf::html($html)->papers);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('one line high');
        Pdf::html($html.'<div style="height:5px"></div>');
    }

    #[DataProvider('alternatingSizes')]
    public function testGalleyWrapsTextAcrossAlternatingSheetWidthsAndHeights(string $size): void
    {
        $html = '<style>@page { margin:0; size:96px 40px } @page :right { size:'.$size.' }</style>';
        self::assertCount(2, Pdf::html($html.'A<br>B<br>C')->papers);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html.'A<br>B<br>C<br>D<br>E', new Paper())));
        self::assertSame($size === '48px 40px' ? [['A', 'B'], ['C', 'D'], ['E']] : [['A'], ['B', 'C'], ['D'], ['E']],
            array_map(static fn (array $page) => array_column($page, 'text'), $pages));
    }

    public static function alternatingSizes(): iterable
    {
        yield ['48px 40px'];
        yield ['48px 20px'];
    }

    private function lines(array $pages): array
    {
        $lines = [];
        foreach ($pages as $index => $items) {
            $lines[$index] = [];
            foreach ($items as $item) {
                if ($item instanceof TextLine) {
                    $lines[$index][] = [$item->text, $item->leftPx, $item->baselinePx];
                }
            }
        }

        return $lines;
    }

    private function streams(Pdf $pdf): array
    {
        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $streams);
        self::assertCount(count($pdf->papers), $streams[1]);

        return $streams[1];
    }
}
