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

final class TextSpacingTest extends TestCase
{
    #[TestWith(['letter-spacing', 4, ['normal' => 0, '0' => 0, '-10px' => -10, '20px' => 20]])]
    #[TestWith(['word-spacing', 3, ['normal' => 0, '0' => 0, '-20px' => -20, '10px' => 10]])]
    public function testUpstreamParsingExamples(string $property, int $invalid, array $supported): void
    {
        foreach (['valid' => 9, 'invalid' => $invalid] as $kind => $count) {
            $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-text/parsing/'.$property.'-'.$kind.'.html');
            self::assertIsString($html);
            preg_match_all('/test_'.$kind.'_value\("'.$property.'", "([^"]+)"/', $html, $values);
            self::assertCount($count, $values[1]);
            foreach ($values[1] as $value) {
                $css = $property.':'.$value;
                if ($kind === 'valid' && isset($supported[$value])) {
                    $input = '<html style="font-size:40px"><p style="width:160px;text-align:end;'.$css.'">A B</p>';
                    [$line] = $this->lines($input);
                    $extra = $supported[$value] * ($property === 'letter-spacing' ? 2 : 1);
                    self::assertSame(88 - $extra, $line->leftPx, $css);
                    unset($supported[$value]);
                    continue;
                }
                try {
                    Pdf::html('<style media="screen">p {'.$css.'}</style>A B');
                    self::fail($css);
                } catch (InvalidArgumentException $error) {
                    self::assertStringContainsString($css, $error->getMessage());
                }
            }
        }
        self::assertSame([], $supported);
    }

    public function testTheReferencePositionsAndPdfSpacingOperatorsAgree(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/text-spacing-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(1, $pages);
        self::assertSame(['A B C', 'A B', 'Order 17'], array_column($pages[0], 'text'));
        self::assertEquals([12, 58, 12], array_column($pages[0], 'leftPx'));
        self::assertEquals([20, 0, 24], array_column($pages[0], 'wordSpacingPx'));
        self::assertEquals([5, -4, 0], array_column($pages[0], 'letterSpacingPx'));
        self::assertSame('a b c', $pages[0][0]->original);
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString('15.000000 Tw 3.750000 Tc /F2', $pdf);
        self::assertStringContainsString("0 Tw\n0 Tc\n/F2 15.00 Tf <43> Tj", $pdf);
        self::assertStringContainsString("-3.000000 Tc <4120> Tj\n0 Tc\n<42> Tj", $pdf);
        self::assertStringContainsString('18.000000 Tw <'.bin2hex('Order 17').'> Tj', $pdf);
        self::assertStringContainsString('/Title <'.bin2hex('a b c').'>', $pdf);
    }

    public function testBothPropertiesCascadeAndResetIndependently(): void
    {
        $html = '<style>html {font-size:20px; letter-spacing: 2PX; word-spacing: +4px}'
            .'section {word-spacing:-1px} #order {letter-spacing:NORMAL !important}</style>'
            .'<body style="text-align:end;width:100px">A <span> B</span><section>A B'
            .'<p id="order" style="letter-spacing:3px">A B</p></section>'
            .'<p style="word-spacing:normal">A B</p><p style="letter-spacing:0;word-spacing:-0">A B</p></body>';
        $lines = $this->lines($html);
        self::assertSame(array_fill(0, 5, 'A B'), array_column($lines, 'text'));
        self::assertEquals([56, 61, 65, 60, 64], array_column($lines, 'leftPx'));
        self::assertEquals([4, -1, -1, 0, 0], array_column($lines, 'wordSpacingPx'));
        self::assertEquals([2, 2, 0, 2, 0], array_column($lines, 'letterSpacingPx'));
    }

    #[TestWith([Font::Courier, 70, 0.0])]
    #[TestWith([Font::TimesRoman, 54, 3.44])]
    public function testFractionalGlyphWidthsStayExactAcrossInlineBoundaries(Font $font, int $width, float $left): void
    {
        $input = '<html style="font-size:20px"><p style="text-align:end;width:'.$width.'px;'
            .'letter-spacing:2px; word-spacing:2px">W<span>i</span>   i<wbr>i</p>';
        $lines = $this->lines($input, $font);
        self::assertSame(['Wi ii'], array_column($lines, 'text'));
        self::assertEqualsWithDelta($left, $lines[0]->leftPx, 0.000001);
    }

    #[TestWith(['inter-word', 26, 2])]
    #[TestWith(['inter-character', 4, 13])]
    #[TestWith(['none', 4, 2])]
    public function testJustificationUsesTheRemainingSpace(string $method, int $word, int $letter): void
    {
        $html = '<html style="font-size:20px"><p style="width:66px;text-align:justify-all;text-justify:'.$method
            .';letter-spacing:2px;word-spacing:4px">A B</p>';
        [$line] = $this->lines($html);
        self::assertEquals([$word, $letter], [$line->wordSpacingPx, $line->letterSpacingPx]);
        self::assertEquals($method === 'none' ? 11 : 0, $line->leftPx);
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString(sprintf('%.6F Tw %.6F Tc ', 0.75 * $word, 0.75 * $letter), $pdf);
    }

    public function testTrailingSpaceAndSingleCharactersUseNoExtraSpacing(): void
    {
        $html = '<html style="font-size:20px"><p style="width:44px;word-spacing:4px;letter-spacing:2px">'
            .'A B C<br><br>X</p>';
        $lines = $this->lines($html);
        self::assertSame(['A B', 'C', '', 'X'], array_column($lines, 'text'));
        self::assertSame([true, true, false, false], array_column($lines, 'spaceAfter'));
        self::assertEquals([4, 0, 0, 0], array_column($lines, 'wordSpacingPx'));
        self::assertEquals([2, 0, 0, 0], array_column($lines, 'letterSpacingPx'));
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString("<4120> Tj\n0 Tw\n0 Tc\n<4220> Tj", $pdf);
        self::assertSame(2, substr_count($pdf, ' Tc'));
        self::assertSame(2, substr_count($pdf, ' Tw'));
    }

    public function testTheLastGapNeverPushesAnExactFitOntoAnotherLine(): void
    {
        $style = '<html style="font-size:20px"><p style="letter-spacing:3px; width:42px">';
        self::assertSame(['ABC'], array_column($this->lines($style.'ABC</p>'), 'text'));
        self::assertSame(['AB', 'C'], array_column($this->lines(str_replace('42px', '41px', $style).'ABC</p>'), 'text'));
        self::assertSame(['A', 'BC'], array_column($this->lines(str_replace('42px', '41px', $style).'A<wbr>BC</p>'), 'text'));
    }

    public function testViewportSpacingUsesTheFirstSheetWhileTheContinuationUsesTheNewWidth(): void
    {
        $input = '<style>@page {size:100px 100px; margin:0} @page:first {size:50px 25px}'
            .'html {font-size:20px; letter-spacing:4vw;word-spacing:8vw}</style>'
            .'<p>A B C D AB<wbr>CD<br>Order 17</p>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($input, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['A B'], array_column($pages[0], 'text'));
        self::assertSame(['C D AB', 'CD', 'Order', '17'], array_column($pages[1], 'text'));
        self::assertEquals([2, 2, 2, 2], array_column($pages[1], 'letterSpacingPx'));
        self::assertEquals([4, 0, 0, 0], array_column($pages[1], 'wordSpacingPx'));
    }

    #[TestWith([
        'ABC<p style="break-inside:avoid">DEFGHIJK</p>',
        [['AB', 'C'], ['DEFG', 'HIJK']],
    ])]
    #[TestWith([
        '<p>ABCDEFGHIJKLMNOPQRSTUVW</p><div style="page:end;height:75px">X</div>',
        [['ABCDEFG', 'HIJKLMN'], ['OPQR', 'STUV'], ['W'], ['X']],
    ])]
    public function testCoverBreaksUseTheChildsSpacingOnNarrowerPages(string $body, array $expected): void
    {
        $html = '<style>@page {size:24px 50px; margin:0} @page:first {size:36px 75px}'
            .'@page end:left {height:75px} html {font-size:20px; letter-spacing:4px}'
            .'p {letter-spacing:-8px}</style>'.$body;
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        $lines = array_map(static fn (array $items) => array_column($items, 'text'), $pages);

        self::assertSame($expected, $lines);
        self::assertSame(strip_tags($body), implode('', array_merge(...$lines)));
    }

    public function testNegativeSpacingCanRemoveTheEntireSpaceWithoutDroppingItsByte(): void
    {
        $html = '<html style="font-size:20px"><p style="width:24px; word-spacing:-1ch">A B C</p>';
        $lines = $this->lines($html);
        self::assertSame(['A B', 'C'], array_column($lines, 'text'));
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString("-9.000000 Tw <412042> Tj\n0 Tw\n<20> Tj", $pdf);
        preg_match_all('/<([0-9a-f]+)> Tj/', $pdf, $text);
        self::assertSame('A B C', hex2bin(implode('', $text[1])));
    }

    #[TestWith([Font::Courier, -10, -2])]
    #[TestWith([Font::Courier, 0, -11])]
    #[TestWith([Font::TimesRoman, -2, -3])]
    #[TestWith([Font::TimesRoman, 5, 3])]
    public function testCoverEstimatesAllowForSpacing(Font $font, int $word, int $letter): void
    {
        $breaker = new LineBreaker($font, 20, wordSpacingPx: $word, letterSpacingPx: $letter);
        foreach (['A B C', 'ii WW iii W', 'A BBBBBBBBBBB c dd', 'ZZZZZZZZZZZZZZZ'] as $text) {
            foreach ([20, 25, 36, 50, 80] as $width) {
                $starts = iterator_to_array($breaker->suffixStarts($text, $width));
                for ($offset = 0; $offset < strlen($text); ++$offset) {
                    if ($text[$offset] === ' ') {
                        continue;
                    }
                    $lines = iterator_to_array($breaker->wrap(substr($text, $offset), $width, false));
                    $first = array_find_key($starts, static fn (int $at) => $at <= $offset);
                    self::assertNotNull($first);
                    self::assertCount($first + 1, $lines);
                    self::assertLessThanOrEqual($breaker->maxCharactersPerLine($width), strlen($lines[0][0]));
                }
            }
        }
    }

    #[TestWith(['<p style="letter-spacing:2000em"></p>'])]
    #[TestWith(['<div style="word-spacing:0.01em"><p style="word-spacing:normal">X</p></div>'])]
    #[TestWith(['<html style="letter-spacing:0.01em"><body style="letter-spacing:normal">X</body>'])]
    #[TestWith(['<div style="word-spacing:-11px"><p style="letter-spacing:-2px"></p></div>'])]
    #[TestWith(['<p style="letter-spacing:-12px"> </p>'])]
    public function testVisibleBlocksWithoutDirectTextStillRequireValidSpacing(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>html {font-size:20px}</style>'.$html);
    }

    public function testOnlyWinningSpacingOnVisibleBlocksNeedsToResolve(): void
    {
        $html = '<style>div {letter-spacing:2000em} p {word-spacing:0.01em}</style>'
            .'<div hidden><p>X</p></div><div style="letter-spacing:normal"><p style="word-spacing:0">Y</p></div>';
        self::assertSame(['Y'], array_column($this->lines($html), 'text'));
        self::assertCount(1, Pdf::html('<html hidden style="letter-spacing:2000em">X')->papers);
    }

    #[TestWith(['letter-spacing:-12px'])]
    #[TestWith(['word-spacing:-13px'])]
    #[TestWith(['letter-spacing:-2px; word-spacing:-11px'])]
    #[TestWith(['letter-spacing:1.5px'])]
    #[TestWith(['word-spacing:1.5em; letter-spacing:0.01em'])]
    #[TestWith(['letter-spacing:1/**/px'])]
    #[TestWith(['word-spacing:+ 2px'])]
    #[TestWith(['word-spacing:19201px'])]
    public function testInvalidLengthsAndReversedAdvancesFail(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<html style="font-size:20px"><p style="'.$css.'">A B</p>');
    }

    #[TestWith(['<span style="word-spacing:1px">A B</span>'])]
    #[TestWith(['<br style="letter-spacing:1px">'])]
    #[TestWith(['<wbr style="letter-spacing:1px">'])]
    #[TestWith(['<style>@page {word-spacing:1px}</style>'])]
    #[TestWith(['<style>@page {@top-left {letter-spacing:1px}}</style>'])]
    public function testSpacingRequiresABlock(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }

    public function testTheNarrowestCharacterSetsTheLimitForNegativeLetterSpacing(): void
    {
        $input = '<html style="font-size:20px"><p style="letter-spacing:-4px">Wii</p>';
        self::assertEquals(-4, $this->lines($input)[0]->letterSpacingPx);
        self::assertEquals(-3, $this->lines(str_replace('-4px', '-3px', $input), Font::TimesRoman)[0]->letterSpacingPx);
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($input, font: Font::TimesRoman);
    }

    private function lines(string $html, Font $font = Font::Courier): array
    {
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(marginPx: 0), $font)));

        return array_merge(...$pages);
    }
}
