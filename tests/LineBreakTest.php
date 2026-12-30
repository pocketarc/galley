<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\LineBreaker;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class LineBreakTest extends TestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/css-text/';

    public static function upstreamValues(): iterable
    {
        foreach (['valid', 'invalid'] as $kind) {
            $html = file_get_contents(self::WPT.'parsing/line-break-'.$kind.'.html');
            self::assertIsString($html);
            preg_match_all('/test_'.$kind.'_value\("line-break", "([^"]+)"\)/', $html, $cases);
            self::assertCount(5, $cases[1]);
            foreach ($cases[1] as $value) {
                yield $value => [$value, $kind === 'valid' && in_array($value, ['auto', 'anywhere'], true)];
            }
        }
    }

    #[DataProvider('upstreamValues')]
    public function testUpstreamGrammar(string $value, bool $supported): void
    {
        if (!$supported) {
            $this->expectException(InvalidArgumentException::class);
        }
        $html = '<html style="font-size:20px"><p style="line-break:'.$value.';width:6ch">ID ABCDEF</p>';
        self::assertSame($value === 'auto' ? ['ID', 'ABCDEF'] : ['ID ABC', 'DEF'], array_column($this->lines($html), 'text'));
    }

    #[TestWith(['line-break/line-break-anywhere-003.html'])]
    #[TestWith(['word-break/word-break-break-all-001.html'])]
    public function testUpstreamSentenceFivePixelsShortOfFitting(string $file): void
    {
        $html = file_get_contents(self::WPT.$file);
        self::assertIsString($html);
        self::assertSame(1, preg_match('~<span id="testspan">(.*?)</span>~', $html, $input));
        self::assertSame(1, preg_match('~<div class="ref"><span>(.*?)</span>~', $html, $ref));
        self::assertSame(1, preg_match('/font:\s*([^;]+);/', $html, $font));
        self::assertSame(1, preg_match('/sentenceWidth - (\d+)/', $html, $reduction));
        self::assertSame(1, preg_match('/\.test\s*\{\s*((?:word|line)-break:[^;]+);/', $html, $rule));
        $width = 306 - intval($reduction[1]);
        $test = '<div style="font:'.$font[1].';'.$rule[1].'"><div style="width:'.$width.'px">'
            .'<span>'.$input[1].'</span></div></div>';
        $lines = $this->lines($test);
        self::assertSame(explode('<br/>', $ref[1]), array_column($lines, 'text'));
        self::assertSame(Font::Helvetica, $lines[0]->font);
        self::assertSame(36, $lines[0]->fontSizePx);
        self::assertSame(36, $lines[1]->baselinePx - $lines[0]->baselinePx);
    }

    #[TestWith(['007', ['X XX.', '..']])]
    #[TestWith(['011', ['X XX/', '//']])]
    #[TestWith(['012', ['X XX\\', '\\\\']])]
    #[TestWith(['013', ['XXX', '/X']])]
    #[TestWith(['014', ['XXX', '\\X']])]
    #[TestWith(['015', ['XXX\\', 'X']])]
    #[TestWith(['016', ['XXX/', 'X']])]
    #[TestWith(['017', ['XXX', 'X X']])]
    public function testUpstreamPunctuationAndSpacesInCourier(string $number, array $expected): void
    {
        $html = file_get_contents(self::WPT.'line-break/line-break-anywhere-'.$number.'.html');
        self::assertIsString($html);
        self::assertSame(1, preg_match('/\.test\s*\{[^}]*width:\s*(\d+ch);[^}]*line-break:\s*(\w+);/', $html, $rule));
        self::assertSame(1, preg_match('~<div class="test">(.*?)</div>~', $html, $input));
        self::assertSame(1, preg_match('~<div class="red">(.*?)</div>~', $html, $ref));
        $test = '<html style="font-size:20px"><div style="width:'.$rule[1].';line-break:'.$rule[2].'">'.$input[1].'</div>';
        $lines = array_column($this->lines($test), 'text');
        self::assertSame(array_map('strlen', explode('<br>', $ref[1])), array_map('strlen', $lines));
        self::assertSame($expected, $lines);
    }

    public function testTheHeadingKeepsItsTagAndOriginalLabelAcrossDifferentSheetWidths(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/line-break-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertSame([96, 108], array_column($pdf->papers, 'widthPx'));
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame(['ID ABC'], array_column($pages[0], 'text'));
        self::assertSame(['DEF', 'ID', 'ABCDEF'], array_column($pages[1], 'text'));
        self::assertFalse($pages[0][0]->spaceAfter);
        self::assertTrue($pages[1][1]->spaceAfter);
        self::assertSame('id abcdef', $pages[0][0]->original.$pages[1][0]->original);
        self::assertSame(1, substr_count($pdf->output(), '/S /H2 '));
        self::assertSame(1, substr_count($pdf->output(), '/Title <'.bin2hex('id abcdef').'>'));
    }

    public function testCascadeAndNestedBlocksCanRestoreEitherMode(): void
    {
        $html = '<style>html {font-size:20px;line-break:ANYWHERE} section {line-break:auto}'
            .'p {width:6ch} #order {line-break:anywhere!important}</style>'
            .'<p>ID ABCDEF</p><section><div><p>ID ABCDEF</p></div>'
            .'<p id="order" style="line-break:auto">ID A<wbr>BCDEF</p></section>';
        self::assertSame(['ID ABC', 'DEF', 'ID', 'ABCDEF', 'ID ABC', 'DEF'], array_column($this->lines($html), 'text'));
    }

    #[TestWith(['auto', 'anywhere', [['AB CDE', 'F GH', 'IJ KLM'], ['N OP', 'Q RS'], ['TU V', 'WXYZ']]])]
    #[TestWith(['anywhere', 'auto', [['AB CD', 'EF GH', 'IJ'], ['KLMN', 'OPQ'], ['RSTU', 'VWXY'], ['Z']]])]
    public function testChildWrappingSurvivesTheChangeToNarrowerSheets(string $root, string $child, array $expected): void
    {
        $html = '<style>@page {size:53px 50px; margin:0} @page:first {size:80px 75px}'
            .'html {font-size:20px;letter-spacing:1px;word-spacing:2px;line-break:'.$root.'}'
            .'p {line-break:'.$child.'}</style><p>AB CD<wbr>EF GH IJ KLMN OPQ RS<wbr>TU VWXYZ</p>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame($expected, array_map(static fn (array $page) => array_column($page, 'text'), $pages));

        $text = '';
        foreach (array_merge(...$pages) as $line) {
            $text .= $line->text.($line->spaceAfter ? ' ' : '');
        }
        self::assertSame('AB CDEF GH IJ KLMN OPQ RSTU VWXYZ', $text);
    }

    public function testForcedBreaksRestartIndentationButInternalWrapsDoNot(): void
    {
        $html = '<html style="font-size:20px"><p style="line-break:anywhere;white-space:pre-line;'
            .'text-indent:1ch each-line;width:5ch">'."AB CDEFGH\nAB CDEFGH<br>AB CDEFGH</p>";
        $lines = $this->lines($html);
        self::assertSame(['AB C', 'DEFGH', 'AB C', 'DEFGH', 'AB C', 'DEFGH'], array_column($lines, 'text'));
        self::assertSame([12, 0, 12, 0, 12, 0], array_column($lines, 'leftPx'));
    }

    #[TestWith([24])]
    #[TestWith([36])]
    public function testCollapsedSpaceNeverEndsALine(int $width): void
    {
        $html = '<html style="font-size:20px"><p style="line-break:anywhere;width:'.$width.'px;text-align:end">'
            .'AB <wbr> <span> </span> CD</p>';
        $lines = $this->lines($html);
        self::assertSame(['AB', 'CD'], array_column($lines, 'text'));
        self::assertSame([true, false], array_column($lines, 'spaceAfter'));
        self::assertEquals([$width - 24, $width - 24], array_column($lines, 'leftPx'));
        preg_match_all('/<([0-9a-f]+)> Tj/', Pdf::html($html)->output(), $text);
        self::assertSame('AB CD', hex2bin(implode('', $text[1])));
    }

    public function testProportionalLettersAndSpacingFitExactly(): void
    {
        $html = '<html style="font-size:20px"><p style="line-break:anywhere;word-spacing:2px;letter-spacing:1px;'
            .'width:40px;text-align:end">W i<wbr>ii</p>';
        $lines = $this->lines($html, Font::TimesRoman);
        self::assertSame(['W ii', 'i'], array_column($lines, 'text'));
        self::assertEqualsWithDelta([0, 34.44], array_column($lines, 'leftPx'), 0.000001);
        self::assertEquals([2, 0], array_column($lines, 'wordSpacingPx'));
        self::assertEquals([1, 0], array_column($lines, 'letterSpacingPx'));
    }

    public function testCoverLineCountsMatchForwardWrappingWithSpacing(): void
    {
        foreach (Font::cases() as $font) {
            $breaker = new LineBreaker($font, 20, wordSpacingPx: -3, letterSpacingPx: 1, anywhere: true);
            foreach (['AA BBB CC', 'ii WW iii W', 'A BBBBBBBBBBB c dd', 'AB CD EF'] as $text) {
                foreach ([20, 24, 38, 50, 60, 90] as $width) {
                    $starts = iterator_to_array($breaker->suffixStarts($text, $width));
                    for ($offset = 0; $offset < strlen($text); ++$offset) {
                        if ($text[$offset] === ' ') {
                            continue;
                        }
                        $count = iterator_count($breaker->wrap(substr($text, $offset), $width, false));
                        $line = array_find_key($starts, static fn (int $start) => $start <= $offset);
                        self::assertNotNull($line);
                        self::assertSame($count, $line + 1);
                    }
                }
            }
        }
    }

    #[TestWith(['<span style="line-break:anywhere">X</span>'])]
    #[TestWith(['<wbr style="line-break:auto">'])]
    #[TestWith(['<br style="line-break:anywhere">'])]
    #[TestWith(['<style>@page {line-break:anywhere}</style>'])]
    #[TestWith(['<style>@page {@top-left {line-break:auto}}</style>'])]
    #[TestWith(['<style>@media screen {p {line-break:any/**/where}}</style>'])]
    #[TestWith(['<p style="line-break:anywhere;width:1px">X</p>'])]
    public function testUnsupportedDeclarationsAndOversizedGlyphsFail(string $html): void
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
