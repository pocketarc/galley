<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Layout\Clip;
use PocketArc\Galley\Pdf;

final class ClippedTextTest extends PaginationTestCase
{
    private const string SHEET = '@page{size:160px 120px;margin:10px}';
    private const string COLUMN = 'p{width:4ch;font-size:20px;overflow:hidden}';

    #[TestWith(['overflow:hidden'])]
    #[TestWith(['overflow:auto'])]
    #[TestWith(['overflow:scroll'])]
    #[TestWith(['overflow:overlay'])]
    #[TestWith(['overflow-inline:hidden'])]
    #[TestWith(['overflow:clip auto'])]
    #[TestWith(['overflow-y:scroll'])]
    public function testScrollContainersKeepOversizedLabelsOnOneLine(string $rule): void
    {
        $css = 'p{width:20px;white-space:nowrap;'.$rule.'}';
        $body = '<p>Total 42</p>';
        [[$line]] = $this->pages($body, $css, self::SHEET);
        self::assertSame('Total 42', $line->text);
        self::assertEquals(new Clip(10, 10, 30, 30), $line->clip);
        $this->assertPdfPages(self::SHEET.$css, $body, ['Total 42']);
    }

    #[TestWith(['AB <span>Gate 12</span> CD', 'span{white-space:nowrap}', ['AB', 'Gate 12', 'CD']])]
    #[TestWith(['BOX123<wbr>OK ABCDEF', 'p{overflow-wrap:normal}', ['BOX123', 'OK', 'ABCDEF']])]
    #[TestWith(['A<span>BCD</span>E', 'p{white-space:nowrap}span{text-wrap:wrap}', ['ABC', 'DE']])]
    public function testUnbreakableTextStillWrapsAtAllowedBreaks(string $content, string $rules, array $expected): void
    {
        [$lines] = $this->pages('<p>'.$content.'</p>', self::COLUMN.$rules, self::SHEET);
        self::assertSame($expected, array_column($lines, 'text'));
    }

    public function testOrdinaryWordsStillSplitToFit(): void
    {
        [$lines] = $this->pages('<p>ABCDEFGH</p>', self::COLUMN, self::SHEET);
        self::assertSame(['ABCD', 'EFGH'], array_column($lines, 'text'));
    }

    public function testOnlyOverlongLinesUseStartAlignment(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/clipped-labels-print.html');
        self::assertIsString($html);
        $pages = $this->pages($html, '', '');
        self::assertSame([[['BOX-123456', 10, 28], ['Gate 1234', 10, 53], ['OK', 58, 78]]], $this->lines($pages));
        $css = self::COLUMN.'p{white-space:nowrap;text-align:justify-all}';
        [[$long, $short]] = $this->pages('<p>A B C<br>A B</p>', $css, self::SHEET);
        self::assertSame(0.0, $long->wordSpacingPx);
        self::assertSame(12.0, $short->wordSpacingPx);
    }

    public function testClippingAppliesToDescendants(): void
    {
        $css = 'div{overflow:hidden;width:36px;padding:2px}p{white-space:nowrap;width:24px}';
        [[$line]] = $this->pages('<div><p>ABCD</p></div>', $css, self::SHEET);
        self::assertSame('ABCD', $line->text);
        self::assertEquals(new Clip(10, 10, 50, 34), $line->clip);
    }

    public function testTheLinkRectangleStopsAtTheClipEdge(): void
    {
        $css = self::SHEET.self::COLUMN.'p{white-space:nowrap}';
        $body = '<p><a href="#t">Total 42</a><a href="#t">more</a></p><div id=t>A</div>';
        $pdf = Pdf::html('<style>'.$css.'</style>'.$body, internalLinks: true)->output();
        self::assertSame(1, substr_count($pdf, '/Subtype /Link'));
        self::assertStringContainsString('/Rect [7.500000 63.750000 43.500000 82.500000]', $pdf);
        self::assertStringContainsString('/Contents <546f74616c203432>', $pdf);
        $this->assertPdfPages($css, $body, ['Total 42moreA']);
    }

    public function testClippedTextReflowsOnNarrowerSheets(): void
    {
        $paper = '@page{size:36px 75px;margin:0}@page:first{size:144px 25px}';
        $css = 'p{overflow:hidden;overflow-wrap:normal;font-size:20px}';
        $body = '<p>ABCDEF<br>EFGHI JKLMN</p>';
        $pages = $this->pages($body, $css, $paper);
        self::assertSame([[['ABCDEF', 0, 18]], [['EFGHI', 0, 18], ['JKLMN', 0, 43]]], $this->lines($pages));
        self::assertEquals(new Clip(0, 0, 144, 25), $pages[0][0]->clip);
        self::assertEquals(new Clip(0, 0, 36, 50), $pages[1][0]->clip);
        $this->assertPdfPages($paper.$css, $body, ['ABCDEF', 'EFGHIJKLMN']);
    }

    public function testClippingKeepsPreservedSpacesAndTabs(): void
    {
        $css = self::COLUMN.'p{white-space:pre;tab-size:4}';
        [[$first, $last]] = $this->pages('<p>A&#9;BC   &#10;D</p>', $css, self::SHEET);
        self::assertSame('A BC   ', $first->text);
        self::assertEquals([1 => 24], $first->tabAdjustments);
        self::assertSame('D', $last->text);
    }

    #[TestWith([0])]
    #[TestWith([1])]
    public function testColumnsNarrowerThanOneCharacterStillMakeProgress(int $width): void
    {
        $css = 'p{width:'.$width.'px;overflow:hidden}';
        [$lines] = $this->pages('<p>AB CD</p>', $css, self::SHEET);
        self::assertSame(['A', 'B', 'C', 'D'], array_column($lines, 'text'));
        self::assertEquals(new Clip(10, 10, 10 + $width, 90), $lines[0]->clip);
        $this->assertPdfPages(self::SHEET.$css, '<p>AB CD</p>', ['ABCD']);
    }

    #[TestWith(['<div></div><div style="overflow:hidden"></div>A'])]
    #[TestWith(['<div style="overflow:hidden"></div><div></div>A'])]
    #[TestWith(['<div style="overflow:auto">ABC</div><div>D</div>'])]
    public function testVisibleSiblingsStillRequireEnoughWidth(string $body): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>div{width:1px}</style>'.$body);
    }

    public function testAnOversizedLeaderStillFails(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The leader and its label must fit on one line.');
        Pdf::html('<style>p{width:20px;overflow:hidden}p::after{content:leader(dotted) "12"}</style><p>Index</p>');
    }

    public function testHiddenTextSurvivesPdfStringSplitting(): void
    {
        $label = str_repeat('X', 65535).'42';
        $this->assertPdfPages(self::SHEET.self::COLUMN.'p{white-space:nowrap}', '<p>'.$label.'</p>', [$label]);
    }

    public function testTheLabelKeepsTheExactMarkerAdvance(): void
    {
        $css = 'ol{padding:0;list-style:decimal inside}li{width:48px;overflow:hidden}li+li{width:47px}';
        $pages = $this->pages('<ol><li>AB</li><li>AB</li></ol>', $css, self::SHEET);
        self::assertSame([[['AB', 38.8, 24], ['', 38.8, 44], ['AB', 10, 64]]], $this->lines($pages));
    }

    public function testOverlongTextKeepsItsFontAndSpacing(): void
    {
        $css = 'p{width:24px;overflow:hidden;white-space:nowrap;letter-spacing:1px;word-spacing:3px}';
        [[$line]] = $this->pages('<p>ABC<b> DE</b></p>', $css, self::SHEET);
        self::assertSame('ABC DE', $line->text);
        self::assertSame([3 => Font::CourierBold], $line->fontChanges);
        self::assertSame(3.0, $line->wordSpacingPx);
        self::assertSame(1.0, $line->letterSpacingPx);
    }

    #[TestWith(['normal', ['ABCDEF-', 'GHI']])]
    #[TestWith(['anywhere', ['ABCD', 'EF-', 'GHI']])]
    public function testClippedWordsCanBreakAtSoftHyphens(string $rule, array $expected): void
    {
        $css = self::COLUMN.'p{overflow-wrap:'.$rule.'}';
        [$lines] = $this->pages('<p>ABCDEF&shy;GHI</p>', $css, self::SHEET);
        self::assertSame($expected, array_column($lines, 'text'));
        self::assertSame('ABCDEFGHI', implode(array_map(static fn ($line) => $line->sourceText(), $lines)));
    }

    public function testAClippedLabelCanMoveOffTheCover(): void
    {
        $rules = '@page{size:60px 40px;margin:0}@page:first{size:100px 40px}';
        $css = 'p{overflow:hidden;white-space:nowrap}p+p{break-inside:avoid;break-after:avoid}';
        $label = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $body = '<p>A</p><p>'.$label.'</p><p>B</p>';
        $this->assertPdfPages($rules.$css, $body, ['A', $label.'B']);
    }
}
