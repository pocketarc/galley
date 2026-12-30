<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\LineBreaker;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class WordBreakTest extends TestCase
{
    #[TestWith(['<wbr>'])]
    #[TestWith(['&#8203;'])]
    public function testUpstreamParagraphAtTwentyCharactersPerLine(string $marker): void
    {
        $path = __DIR__.'/../proof/wpt/html/semantics/text-level-semantics/the-wbr-element/wbr-element';
        $input = file_get_contents($path.'.html');
        $reference = file_get_contents($path.'-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        self::assertSame(1, preg_match('~<p>(.*)</p>~', $input, $test));
        self::assertSame(1, preg_match('~<p>(.*)</p>~', $reference, $ref));
        $lines = $this->lines('<p style="max-width:20ch">'.str_replace('<wbr>', $marker, $test[1]).'</p>');
        $expected = explode('<br>', $ref[1]);
        self::assertCount(23, $lines);
        self::assertSame(array_map('strlen', $expected), array_map('strlen', array_column($lines, 'text')));
        self::assertSame(array_slice($expected, 1), array_slice(array_column($lines, 'text'), 1));
        self::assertSame(str_replace('<wbr>', '', $test[1]), implode('', array_column($lines, 'text')));
        self::assertSame([false], array_unique(array_column($lines, 'spaceAfter')));
    }

    public function testOptionalBreakAcrossPagesKeepsOneHeadingAndOneBookmark(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/word-breaks-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['Book'], array_column($pages[0], 'text'));
        self::assertSame(['shop Sale', 'BOX-123456', 'North', 'East'], array_column($pages[1], 'text'));
        self::assertSame([12, 12, 24, 36], array_column($pages[1], 'leftPx'));
        self::assertSame('book', $pages[0][0]->original);
        self::assertSame('shop sale', $pages[1][0]->original);
        $pdf = Pdf::html($html)->output();
        self::assertSame(1, substr_count($pdf, '/S /H2 '));
        self::assertSame(1, substr_count($pdf, '/Title <'.bin2hex('bookshop sale').'>'));
    }

    #[TestWith([Font::Courier, 16.0])]
    #[TestWith([Font::TimesRoman, 33.44])]
    public function testJustificationExpandsOnlyRealSpaces(Font $font, float $spacing): void
    {
        $html = '<html style="font-size:20px"><p style="width:64px;text-align:justify">A ii<wbr>WW<wbr>ii WW</p>';
        $lines = $this->lines($html, $font);
        self::assertSame(['A ii', 'WWii', 'WW'], array_column($lines, 'text'));
        self::assertSame([false, true, false], array_column($lines, 'spaceAfter'));
        self::assertEqualsWithDelta([$spacing, 0, 0], array_column($lines, 'wordSpacingPx'), 0.000001);
        preg_match_all('/<([0-9a-f]+)> Tj/', Pdf::html($html, font: $font)->output(), $text);
        self::assertSame('A iiWWii WW', hex2bin(implode('', $text[1])));
    }

    #[TestWith(['<wbr>AB<wbr>CD<wbr>', 'ABCD'])]
    #[TestWith([" \t<wbr>AB  <wbr><wbr> \nCD<wbr> ", 'AB CD'])]
    #[TestWith(['<wbr><br><wbr><br><wbr>End<wbr>', '<br><br>End'])]
    #[TestWith(['<h1><wbr></h1><wbr><p><wbr></p>', ''])]
    #[TestWith(['<p lang="nl" style="text-transform:capitalize">i<wbr>js</p>', '<p lang="nl" style="text-transform:capitalize">ijs</p>'])]
    public function testUnusedMarkersLeaveThePdfUnchanged(string $input, string $plain): void
    {
        foreach (Font::cases() as $font) {
            self::assertSame(Pdf::html($plain, font: $font)->output(), Pdf::html($input, font: $font)->output());
        }
    }

    #[TestWith(['BOX-<WBR/>123456', ['BOX-', '123456']])]
    #[TestWith(['BOX-<wbr hidden>123456', ['BOX-12', '3456']])]
    #[TestWith(['BOX-<wbr style="display:none">123456', ['BOX-12', '3456']])]
    #[TestWith(['BOX-<span hidden><wbr></span>123456', ['BOX-12', '3456']])]
    #[TestWith(['BOX-<span><wbr><wbr/></span>123456', ['BOX-', '123456']])]
    #[TestWith(['AB<wbr>CD<wbr>ABCDEFG', ['ABCD', 'ABCDEF', 'G']])]
    #[TestWith(['<wbr>AB CD<wbr>ABCDEFG', ['AB CD', 'ABCDEF', 'G']])]
    #[TestWith(['AB<wbr>CD  ABCDEFG', ['ABCD', 'ABCDEF', 'G']])]
    public function testLastFittingBreakWinsBeforeSplittingLongWords(string $markup, array $expected): void
    {
        $html = '<html style="font-size:20px"><p style="width:6ch">'.$markup.'</p>';
        self::assertSame($expected, array_column($this->lines($html), 'text'));
    }

    public function testSelectorsCountHiddenMarkersAndCanRestoreThem(): void
    {
        $html = '<style>html {font-size:20px} p:has(> wbr) {width:6ch} wbr:first-child {display:inline}'
            .'wbr + span {text-transform:uppercase}</style><p>Box-<wbr hidden><span>book</span>shop</p>';
        self::assertSame(['Box-', 'BOOKsh', 'op'], array_column($this->lines($html), 'text'));
    }

    public function testNarrowerSheetsKeepLaterBreaksAndOnlyForcedBreaksRestartIndentation(): void
    {
        $html = '<style>html {font-size:20px; text-indent:1ch each-line;white-space:pre-line}'
            .'@page {size:72px 100px;margin:0} @page:first {size:108px 25px}</style>'
            ."<p>  1234   AB<wbr>CD<wbr>ABCDEFG<wbr>\n<wbr>Paid<br><wbr>End</p>";
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(3, $pages);
        self::assertSame(['1234 AB'], array_column($pages[0], 'text'));
        self::assertSame(['CD', 'ABCDEF', 'G', 'Paid'], array_column($pages[1], 'text'));
        self::assertSame(['End'], array_column($pages[2], 'text'));
        self::assertSame([12, 0, 0, 0, 12, 12], array_column(array_merge(...$pages), 'leftPx'));
    }

    public function testAContinuationKeepsTheOriginalCaseAndRemainingBreaksAfterSpacesCollapse(): void
    {
        $html = '<style>html {font-size:20px; text-indent:1ch each-line; text-transform:uppercase}'
            .'@page {size:72px 100px;margin:0} @page:first {size:108px 25px}</style>'
            ."<h2>  aBcd \t<wbr>  ef<wbr>Gh<wbr>ijklmn<wbr>opQ  </h2>";
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['ABCD EF'], array_column($pages[0], 'text'));
        self::assertSame(['GH', 'IJKLMN', 'OPQ'], array_column($pages[1], 'text'));
        $lines = array_merge(...$pages);
        self::assertSame(['aBcd ef', 'Gh', 'ijklmn', 'opQ'], array_column($lines, 'original'));
        self::assertSame([12, 0, 0, 0], array_column($lines, 'leftPx'));
        self::assertSame([false, false, false, false], array_column($lines, 'spaceAfter'));
    }

    public function testMarkersAloneDoNotChooseTheFirstNamedPage(): void
    {
        $style = '<style>@page {size:100px 100px;margin:0} @page A {size:140px 100px} p {page:A}</style>';
        $pdf = Pdf::html($style.'<wbr><span><wbr></span><p>Order 17</p>');
        self::assertCount(1, $pdf->papers);
        self::assertSame(140, $pdf->papers[0]->widthPx);
    }

    public function testCoverLineCountsMatchWrappingFromEveryCharacter(): void
    {
        foreach (Font::cases() as $font) {
            $breaker = new LineBreaker($font, 5);
            foreach (['AA BBB CC', 'ii WW iii W', 'A BBBBBBBBBBB c dd', 'ZZZZZZZZZZZZZZZ'] as $text) {
                $breaks = [];
                for ($i = 1; $i < strlen($text); ++$i) {
                    if ($i % 3 === 1 && $text[$i - 1] !== ' ' && $text[$i] !== ' ') {
                        $breaks[$i] = true;
                    }
                }
                foreach ([5, 9, 12, 15, 22, 50] as $width) {
                    $starts = iterator_to_array($breaker->suffixStarts($text, $width, $breaks));
                    for ($offset = 0; $offset < strlen($text); ++$offset) {
                        if ($text[$offset] === ' ') {
                            continue;
                        }
                        $relative = [];
                        foreach ($breaks as $at => $_) {
                            if ($at > $offset) {
                                $relative[$at - $offset] = true;
                            }
                        }
                        $count = iterator_count($breaker->wrap(substr($text, $offset), $width, false, breaks: $relative));
                        $line = array_find_key($starts, static fn (int $start) => $start <= $offset);
                        self::assertNotNull($line);
                        self::assertSame($count, $line + 1);
                    }
                }
            }
        }
    }

    #[TestWith(['</wbr>'])]
    #[TestWith(['<wbr lang="en">'])]
    #[TestWith(['<wbr style="width:20px">'])]
    #[TestWith(['<wbr style="display:block">'])]
    #[TestWith(['<wbr style="text-indent:1px">'])]
    #[TestWith(['<wbr hidden="until-found">'])]
    public function testInvalidMarkupAndUnsupportedStylesFail(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }

    private function lines(string $html, Font $font = Font::Courier): array
    {
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(marginPx: 0), $font)));

        return array_merge(...$pages);
    }
}
