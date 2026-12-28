<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\GlyphWidths;
use PocketArc\Galley\Pdf;

final class LeaderTest extends PaginationTestCase
{
    private const string SIZE = '@page{size:120px 150px;margin:0}body{font:20px/25px Courier}';
    private const string FACING = self::SIZE.'@page{height:25px}@page:right{width:72px}';
    private const string DOTS = 'p::after{content:leader(dotted) "12"}';

    public function testContentsEntriesMatchLiteralLeaders(): void
    {
        $input = file_get_contents(__DIR__.'/../proof/fixtures/leaders-print.html');
        $reference = file_get_contents(__DIR__.'/../proof/fixtures/leaders-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        $pdf = Pdf::html($input);
        self::assertCount(3, $pdf->papers);
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
    }

    #[TestWith(['dotted', 'Terms...12'])]
    #[TestWith(['SoLiD', 'Terms___12'])]
    #[TestWith(['space', 'Terms   12'])]
    #[TestWith(['"."', 'Terms...12'])]
    #[TestWith(['"\2e "', 'Terms...12'])]
    #[TestWith(['".\A "', 'Terms...12'])]
    #[TestWith(['".-"', 'Terms.-12'])]
    #[TestWith(['" . "', 'Terms . 12'])]
    public function testLeadersFillTheLineWithWholePatterns(string $pattern, string $expected): void
    {
        $rules = self::SIZE.'p::after{content:LeAdEr( '.$pattern.' ) "12"}';
        $this->assertPdfPages($rules, '<p>Terms</p>', [$expected]);
    }

    #[TestWith([''])]
    #[TestWith(['p{line-break:anywhere}'])]
    #[TestWith(['p{word-break:break-all}'])]
    #[TestWith(['p{overflow-wrap:normal}'])]
    public function testTheLeaderAndNumberWrapTogether(string $rules): void
    {
        $pages = $this->pages('<p>Contents</p>', self::DOTS.$rules, self::SIZE);
        self::assertSame(['Contents', '........12'], array_column($pages[0], 'text'));
    }

    #[TestWith(['Helvetica'])]
    #[TestWith(['Times'])]
    #[TestWith(['Courier'])]
    public function testThePageNumberEndsAtTheRightEdge(string $font): void
    {
        $rules = 'p{font-family:'.$font.'}p::after{content:leader(".-") attr(title)}';
        $pages = $this->pages('<p title=1>Fees</p><p title=22>Terms</p>', $rules, self::SIZE);
        self::assertCount(2, $pages[0]);
        foreach ($pages[0] as $line) {
            $advance = 0;
            foreach (str_split($line->text) as $glyph) {
                $advance += GlyphWidths::advance($line->font, $glyph) * $line->fontSizePx;
            }
            self::assertMatchesRegularExpression('/^(Fees|Terms)(\.-)+(1|22)$/', $line->text);
            self::assertEqualsWithDelta(120, $line->leftPx + $advance / 1000 + array_sum($line->tabAdjustments), 0.0001);
        }
    }

    public function testThePatternUsesTheFontOfTheGeneratedText(): void
    {
        $style = '<style>'.self::SIZE.'p::after{font-size:10px;color:red;content:';
        $body = '}</style><p>Terms</p>';
        self::assertSame(Pdf::html($style.'"........12"'.$body)->output(),
            Pdf::html($style.'leader(dotted) "12"'.$body)->output());
    }

    public function testLeadersFitTheLineAfterAnIndentOrMarker(): void
    {
        $page = $this->pages('<p style="text-indent:12px">Terms</p>', self::DOTS, self::SIZE);
        self::assertSame('Terms..12', $page[0][0]->text);
        self::assertEquals(12, $page[0][0]->leftPx);
        $list = $this->pages('<ol><li>Fees</li></ol>',
            'li::after{content:leader(dotted)"12"}ol{padding:0;list-style:decimal inside}', self::SIZE);
        self::assertSame('Fees.12', $list[0][0]->text);
        self::assertEquals(36, $list[0][0]->leftPx);
    }

    public function testLongLabelsKeepTheLeaderOnTheLastLine(): void
    {
        $pages = $this->pages('<p>Contents Terms</p>', self::DOTS, self::SIZE);
        self::assertSame(['Contents', 'Terms...12'], array_column($pages[0], 'text'));
    }

    #[TestWith(['Contents', 'Contents', '.............12'])]
    #[TestWith(['First Terms', 'First', 'Terms........12'])]
    public function testTheLeaderUsesTheWidthOfTheSheetWhereItPrints(string $text, string $first, string $second): void
    {
        $rules = self::SIZE.'@page:first{size:120px 25px}@page:left{size:180px 75px}'.self::DOTS;
        $this->assertPdfPages($rules, '<p>'.$text.'</p>', [$first, $second]);
    }

    #[TestWith(['dotted', 'Q...12'])]
    #[TestWith(['solid', 'Q___12'])]
    #[TestWith(['space', 'Q   12'])]
    public function testGalleyFillsTheLastLineAtTheNewWidth(string $pattern, string $last): void
    {
        $css = self::FACING.'p::after{content:leader('.$pattern.') "12"}';
        $this->assertPdfPages($css, '<p>ABCDEFGHIJKLMNOPQ</p>', ['ABCDEF', 'GHIJKLMNOP', $last]);
    }

    #[TestWith(['auto'])]
    #[TestWith(['balance'])]
    #[TestWith(['pretty'])]
    #[TestWith(['avoid-short-last-line'])]
    public function testGalleyMovesTheLeaderAndLabelTogetherToTheWiderSheet(string $style): void
    {
        $rules = self::FACING.self::DOTS.'p{text-wrap-style:'.$style.'}';
        $this->assertPdfPages($rules, '<p>ABCDEFGHIJKLMNOPQRST</p>', ['ABCDEF', 'GHIJKLMNOP', 'QRST', '........12']);
    }

    public function testGalleyUsesTheFinalPageNumberAfterSeveralWidthChanges(): void
    {
        $css = self::FACING.'@page:first{counter-set:page 10}'
            .'a::after{content:leader(dotted) target-counter(attr(href),page)}';
        $body = '<a href="#end">ABCDEFGHIJKLMNOPQ</a><p id="end">End</p>';
        $this->assertPdfPages($css, $body, ['ABCDEF', 'GHIJKLMNOP', 'Q...13', 'End']);
    }

    public function testTheLeaderAndLabelMustFitOnTheDestinationSheet(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The leader and its label must fit on one line.');
        Pdf::html('<style>'.self::FACING.self::DOTS.'@page:right{width:24px}</style><p>ABCDEFGHIJKL</p>');
    }

    public function testGalleyPreservesTheColorOfTheLeaderAndLabelOnTheLastSheet(): void
    {
        $pages = $this->pages('<p>ABCDEFGHIJKLMNOPQ</p>', self::DOTS.'p::after{color:red}', self::FACING);
        self::assertSame('Q...12', $pages[2][0]->text);
        self::assertSame('000000', $pages[2][0]->color);
        self::assertSame([1 => 'ff0000'], $pages[2][0]->colorChanges);
    }

    public function testGalleyRepeatsWholePatternsAndAlignsTheLabelWithTheRightEdge(): void
    {
        $css = 'p::after{content:leader(".-") "12"}';
        $pages = $this->pages('<p>ABCDEFGHIJKLMNOPQ</p>', $css, self::FACING);
        $line = $pages[2][0];
        self::assertSame('Q.-12', $line->text);
        self::assertEquals([0 => 12], $line->tabAdjustments);
        self::assertEquals(72, $line->leftPx + 12 * strlen($line->text) + array_sum($line->tabAdjustments));
    }

    public function testGalleyFitsTheLeaderOfEachEntryToTheNewWidth(): void
    {
        $this->assertPdfPages(self::FACING.self::DOTS, '<p>A</p><p>B</p><p>C</p><p>D</p>',
            ['A...12', 'B.......12', 'C...12', 'D.......12']);
    }

    public function testGalleyFitsTheLeaderAfterAHangingIndent(): void
    {
        $pages = $this->pages('<p>ABCDEFGHIJKLMNOP</p>', self::DOTS.'p{text-indent:12px hanging}', self::FACING);
        $lines = array_merge(...$pages);
        self::assertSame(['ABCDEF', 'GHIJKLMNO', 'P..12'], array_column($lines, 'text'));
        self::assertSame([0, 12, 12], array_column($lines, 'leftPx'));
    }

    public function testGalleyKeepsTheLeaderOutOfTheHeadingBookmarkWhenWidthsAlternate(): void
    {
        $pdf = Pdf::html('<style>'.self::FACING.'h2::after{content:leader(solid) "12"}</style><h2>ABCDEFGHIJKLMNOPQ</h2>');
        self::assertCount(3, $pdf->papers);
        self::assertStringContainsString('/Title <'.bin2hex('ABCDEFGHIJKLMNOPQ').'>', $pdf->output());
    }

    public function testGalleyUsesTheFirstSheetWidthOnlyForLeadersOnTheCover(): void
    {
        $css = self::FACING.self::DOTS.'@page:first{width:120px}';
        $this->assertPdfPages($css, '<p>ABCDEFGHIJKLMNOPQRSTUV</p>', ['ABCDEFGHIJ', 'KLMNOPQRST', 'UV..12']);
    }

    #[TestWith(['p::after{content:leader() "12"}'])]
    #[TestWith(['p::after{content:leader("") "12"}'])]
    #[TestWith(['p::after{content:leader(dashed) "12"}'])]
    #[TestWith(['p::after{content:leader(dotted,solid) "12"}'])]
    #[TestWith(['p::after{content:leader(dotted)}'])]
    #[TestWith(['p::after{content:leader(dotted) leader(solid) "12"}'])]
    #[TestWith(['p::before{content:leader(dotted) "12"}'])]
    #[TestWith(['p::marker{content:leader(dotted) "12"}'])]
    #[TestWith(['p::after{display:block;content:leader(dotted) "12"}'])]
    #[TestWith(['p{bookmark-label:leader(dotted) "12"}'])]
    #[TestWith(['p{string-set:Title leader(dotted) "12"}'])]
    public function testInvalidLeadersFail(string $rules): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$rules.'</style><p>Terms</p>');
    }

    public function testMissingLabelsLeaveNoLeader(): void
    {
        $rules = 'a::after{content:leader(dotted) target-counter(attr(href),page)}';
        $this->assertPdfPages(self::SIZE.$rules, '<a href="#fees">Fees</a>', ['Fees']);
    }

    public function testAStandaloneLeaderDoesNotFillAnEmptyLine(): void
    {
        $this->assertPdfPages(self::SIZE.self::DOTS, '<p></p>', ['12']);
        $this->assertPdfPages(self::SIZE.'p::after{content:leader(dotted)"\A 12";white-space:pre}', '<p>Terms</p>', ['Terms12']);
    }

    #[TestWith(['p{width:24px}', 'The leader and its label must fit on one line.'])]
    #[TestWith(['p{word-spacing:-12px}p::after{content:leader(space) "12"}', 'The leader pattern must have a positive width.'])]
    #[TestWith(['p::after{white-space:pre;content:leader(dotted) "\9 12"}', 'Tabs and optional breaks are not allowed after leader().'])]
    public function testTheLeaderAndLabelMustFitTogether(string $style, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        Pdf::html('<style>'.self::SIZE.self::DOTS.$style.'</style><p>A</p>');
    }

    public function testLeadersPreserveTheOriginalBookmark(): void
    {
        $pdf = Pdf::html('<style>'.self::SIZE.'h2::after{content:leader(solid) "12"}</style><h2>Fees</h2>');
        self::assertStringContainsString('/Title <'.bin2hex('Fees').'>', $pdf->output());
    }

    public function testLeadersUseTheFinalPageNumber(): void
    {
        $rules = self::SIZE.'@page{height:50px}@page:first{counter-set:page 10}'
            .'a::after{content:leader(dotted) target-counter(attr(href),page)}';
        $this->assertPdfPages($rules, '<a href="#b">Late fees</a><p id=b>Terms</p>', ['Late fees........11', 'Terms']);
    }

    public function testLeadersRespectLetterAndWordSpacing(): void
    {
        $lines = $this->pages('<p>Terms</p>', self::DOTS.'body{letter-spacing:1px}', self::SIZE);
        self::assertSame('Terms..12', $lines[0][0]->text);
        self::assertEquals([4 => 4], $lines[0][0]->tabAdjustments);
        $lines = $this->pages('<p>Terms</p>', 'p::after{content:leader(space)"12"}body{word-spacing:2px}', self::SIZE);
        self::assertSame('Terms  12', $lines[0][0]->text);
        self::assertEquals([4 => 4, 6 => 4], $lines[0][0]->tabAdjustments);
    }

    public function testOnlyOneLeaderFitsOnALine(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Only one leader is allowed per line.');
        Pdf::html('<style>a::after{content:leader(dotted) "1"}</style><a>A</a><a>B</a>');
    }

    public function testLeadersCanUseGeneratedLabels(): void
    {
        $rules = self::SIZE.'p::after{content:leader(dotted) target-text("#a",before)}h2::before{content:"2. "}';
        $this->assertPdfPages($rules, '<p>See</p><h2 id=a>Fees</h2>', ['See.....2.2. Fees']);
    }
}
